<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Datei;

use OCA\MailArchiv\Abholung\Zeitbudget;
use OCA\MailArchiv\AppInfo\Application;
use OCA\MailArchiv\Db\Zeile;
use OCA\MailArchiv\Notification\Melder;
use OCA\MailArchiv\Service\ProtokollService;
use OCA\MailArchiv\Speicher\AppDataSpeicher;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * Warteschlange der Zufuhr: Eingangsordner und Ablaufregeln merken nur die Datei-ID vor (schnell, im Ereignis der
 * Nextcloud). Abgelegt wird im Hintergrund (DateiJob) mit dem Inhalt, den die Datei dann hat. Wird sie davor noch
 * einmal geändert, bleibt es bei einem Auftrag; jede spätere Änderung ergibt einen neuen Auftrag und, bei anderem
 * Inhalt, einen neuen Eintrag im Archiv.
 */
class DateiAuftrag {
	public const MAX_VERSUCHE = 5;
	public const MAX_EINLESEN = 20000;
	/** Liste nicht archivierter Dateien (Verwaltung): höchstens so viele, höchstens so lange (Sekunden) */
	public const ABGELEHNT = 'datei_abgelehnt';
	public const ABGELEHNT_MAX = 50;
	public const ABGELEHNT_TAGE = 30;

	public function __construct(
		private IDBConnection $db,
		private DateiService $dateien,
		private DateiKonfig $konfig,
		private ProtokollService $protokoll,
		private IRootFolder $root,
		private ITimeFactory $zeit,
		private LoggerInterface $log,
		private Melder $melder,
		private IAppConfig $appConfig,
	) {
	}

	public function vormerken(int $ncDatei, string $nutzer, string $quelle, ?string $art): bool {
		if ($ncDatei <= 0 || $nutzer === '' || strlen($nutzer) > 64) {
			return false;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->insert('ma_datei_auftrag')->values([
			'nc_datei' => $qb->createNamedParameter($ncDatei, IQueryBuilder::PARAM_INT),
			'nutzer' => $qb->createNamedParameter($nutzer),
			'quelle' => $qb->createNamedParameter($quelle),
			'art' => $qb->createNamedParameter(DateiArt::gueltig($art) ? $art : DateiArt::AUTO),
			'zeit' => $qb->createNamedParameter($this->zeit->getTime(), IQueryBuilder::PARAM_INT),
		]);
		try {
			$qb->executeStatement();
			return true;
		} catch (DbException $e) {
			if ($e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				return false;
			}
			throw $e;
		}
	}

	public function offen(): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id', 'n'))->from('ma_datei_auftrag');
		return Zeile::int(Zeile::eine($qb->executeQuery()) ?? [], 'n');
	}

	/**
	 * Aufträge abarbeiten, älteste zuerst. Ohne Plus oder bei vollem Kontingent bleiben sie liegen (nichts geht
	 * verloren) und der Lauf endet.
	 *
	 * @return array{abgelegt: int, doppelt: int, fehler: int, wartet: ?string}
	 */
	public function abarbeiten(Zeitbudget $budget): array {
		$erg = ['abgelegt' => 0, 'doppelt' => 0, 'fehler' => 0, 'wartet' => null];
		if (!$this->dateien->plus()) {
			$erg['wartet'] = 'plus_noetig';
			return $erg;
		}
		while (!$budget->abgelaufen()) {
			$qb = $this->db->getQueryBuilder();
			// nur fällige: ein wiederholter Auftrag wartet 5 Minuten je Versuch
			$qb->select('*')->from('ma_datei_auftrag')->where($qb->expr()->lte('zeit', $qb->createNamedParameter($this->zeit->getTime(), IQueryBuilder::PARAM_INT)))
				->orderBy('zeit')->addOrderBy('id')->setMaxResults(50);
			$zeilen = Zeile::alle($qb->executeQuery());
			if ($zeilen === []) {
				break;
			}
			foreach ($zeilen as $z) {
				if ($budget->abgelaufen()) {
					break 2;
				}
				$r = $this->einer($z);
				if ($r === 'kontingent' || $r === 'plus_noetig') {
					$erg['wartet'] = $r;
					return $erg;
				}
				if ($r === 'neu') {
					$erg['abgelegt']++;
				} elseif ($r === 'doppelt') {
					$erg['doppelt']++;
				} elseif ($r !== 'weg') {
					$erg['fehler']++;
				}
			}
		}
		return $erg;
	}

	/** @param array<string, mixed> $z */
	private function einer(array $z): string {
		$id = Zeile::int($z, 'id');
		$nutzer = Zeile::str($z, 'nutzer');
		$ncDatei = Zeile::int($z, 'nc_datei');
		try {
			$knoten = $this->root->getUserFolder($nutzer)->getFirstNodeById($ncDatei);
		} catch (\Throwable) {
			$knoten = null;
		}
		if (!$knoten instanceof File) {
			// gelöscht oder nicht mehr erreichbar, bevor abgelegt wurde
			$this->entfernen($id);
			return 'weg';
		}
		$herkunft = $nutzer . ':' . $this->relativ($nutzer, $knoten->getPath());
		// Den Versuch vorher zählen: Bricht PHP beim Ablegen hart ab (Speicher, Laufzeit, z. B. im PDF-Parser), greift kein
		// catch. Ohne Zählung bliebe der Auftrag der älteste und jeder Lauf scheiterte wieder an ihm.
		$v = Zeile::int($z, 'versuche') + 1;
		if ($v > self::MAX_VERSUCHE) {
			$this->ablehnen($z, $herkunft, 'abbruch');
			return 'abbruch';
		}
		$this->planen($id, $v, $this->zeit->getTime() + 300 * $v);
		try {
			$strom = $knoten->fopen('rb');
			if (!is_resource($strom)) {
				throw new DateiFehler('nicht_lesbar');
			}
			try {
				$r = $this->dateien->ablegen($strom, $knoten->getName(), $knoten->getMimetype(), Zeile::strOderNull($z, 'art'), Zeile::str($z, 'quelle'),
					$herkunft, $ncDatei, $nutzer);
			} finally {
				/** @psalm-suppress RedundantConditionGivenDocblockType ablegen() kann den Strom schon geschlossen haben */
				if (is_resource($strom)) {
					fclose($strom);
				}
			}
			$this->entfernen($id);
			return $r['neu'] ? 'neu' : 'doppelt';
		} catch (DateiFehler $e) {
			$code = $e->getMessage();
			if ($code === 'kontingent' || $code === 'plus_noetig') {
				// Warten ist kein Fehlversuch: Stand wie vorher
				$this->planen($id, $v - 1, Zeile::int($z, 'zeit'));
				return $code;
			}
			if ($code === 'belegt') {
				// Ein unvollständiger Rest derselben Prüfsumme darf erst nach REST_NACH überschrieben werden: so lange
				// warten, ohne den Versuch zu zählen (sonst wäre der Auftrag vorher endgültig abgelehnt)
				$this->planen($id, $v - 1, $this->zeit->getTime() + AppDataSpeicher::REST_NACH + 60);
				return $code;
			}
			if (in_array($code, ['zu_gross', 'leer'], true) || $v >= self::MAX_VERSUCHE) {
				$this->ablehnen($z, $herkunft, $code, $knoten->getName());
				return $code;
			}
			return $code;
		} catch (\Throwable $e) {
			$this->log->warning('mailarchiv: Datei konnte nicht abgelegt werden', ['app' => 'mailarchiv', 'klasse' => get_class($e)]);
			if ($v >= self::MAX_VERSUCHE) {
				$this->ablehnen($z, $herkunft, 'fehler', $knoten->getName());
			}
			return 'fehler';
		}
	}

	/** Versuche und nächste Zeit eines Auftrags setzen (ein wiederholter Auftrag geht ans Ende der Schlange) */
	private function planen(int $id, int $versuche, int $zeit): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update('ma_datei_auftrag')->set('versuche', $qb->createNamedParameter($versuche, IQueryBuilder::PARAM_INT))
			->set('zeit', $qb->createNamedParameter($zeit, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
	}

	/**
	 * Endgültig nicht archiviert: Protokoll (ohne Namen), Liste in der Verwaltung (mit Name und Pfad, nur dort sichtbar)
	 * und eine Meldung an die Admins. Wer einen Beleg in einen Eingangsordner legt, soll nicht glauben, er sei archiviert.
	 *
	 * @param array<string, mixed> $z
	 */
	private function ablehnen(array $z, string $herkunft, string $grund, string $name = ''): void {
		$this->protokoll->schreiben('datei_abgelehnt', 'system', null, ['nc_datei' => Zeile::int($z, 'nc_datei'), 'grund' => $grund,
			'versuche' => Zeile::int($z, 'versuche') + 1]);
		$this->entfernen(Zeile::int($z, 'id'));
		$jetzt = $this->zeit->getTime();
		$liste = array_values(array_filter($this->abgelehnt(), fn (array $a): bool => $a['zeit'] > $jetzt - self::ABGELEHNT_TAGE * 86400));
		array_unshift($liste, ['zeit' => $jetzt, 'name' => mb_substr($name, 0, 255), 'herkunft' => mb_substr($herkunft, 0, 500), 'grund' => $grund]);
		$this->appConfig->setValueString(Application::APP_ID, self::ABGELEHNT, (string)json_encode(array_slice($liste, 0, self::ABGELEHNT_MAX), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
		$this->melder->dateiAbgelehnt(count($liste));
	}

	/** @return list<array{zeit: int, name: string, herkunft: string, grund: string}> nicht archivierte Dateien, neueste zuerst */
	public function abgelehnt(): array {
		$roh = json_decode($this->appConfig->getValueString(Application::APP_ID, self::ABGELEHNT, ''), true);
		$aus = [];
		$ab = $this->zeit->getTime() - self::ABGELEHNT_TAGE * 86400;
		foreach (is_array($roh) ? $roh : [] as $a) {
			if (is_array($a) && is_int($a['zeit'] ?? null) && $a['zeit'] > $ab && is_string($a['grund'] ?? null)) {
				$aus[] = ['zeit' => $a['zeit'], 'name' => is_string($a['name'] ?? null) ? $a['name'] : '', 'herkunft' => is_string($a['herkunft'] ?? null) ? $a['herkunft'] : '',
					'grund' => $a['grund']];
			}
		}
		return $aus;
	}

	/** Liste nicht archivierter Dateien leeren (Verwaltung, nach Kenntnisnahme) */
	public function abgelehntLeeren(): void {
		$this->appConfig->deleteKey(Application::APP_ID, self::ABGELEHNT);
	}

	private function entfernen(int $id): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ma_datei_auftrag')->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
	}

	/** Pfad unterhalb der Dateien des Nutzers („/Belege/2026/re.pdf“) */
	private function relativ(string $nutzer, string $pfad): string {
		$vorne = '/' . $nutzer . '/files';
		return str_starts_with($pfad, $vorne . '/') ? substr($pfad, strlen($vorne)) : $pfad;
	}

	/**
	 * Passt eine neue oder geänderte Datei zu einem Eingangsordner? Liefert die Regel (Nutzer, Art) oder null.
	 *
	 * @param list<array{nutzer: string, pfad: string, art: string}> $ordner
	 * @return array{nutzer: string, pfad: string, art: string}|null
	 */
	public static function ordnerFuer(string $pfad, array $ordner): ?array {
		foreach ($ordner as $o) {
			if (str_starts_with($pfad, '/' . $o['nutzer'] . '/files/' . $o['pfad'] . '/')) {
				return $o;
			}
		}
		return null;
	}

	/**
	 * Vorhandene Dateien eines Eingangsordners vormerken (Knopf „Jetzt einlesen“). Höchstens MAX_EINLESEN Dateien je
	 * Aufruf; die übrigen kommen beim nächsten Aufruf, weil schon abgelegte über ihre Prüfsumme übersprungen werden.
	 *
	 * @return int|null vorgemerkte Dateien, null = Ordner gibt es nicht
	 */
	public function ordnerEinlesen(int $index): ?int {
		$o = $this->konfig->ordner()[$index] ?? null;
		if ($o === null) {
			return null;
		}
		try {
			$k = $this->root->getUserFolder($o['nutzer'])->get($o['pfad']);
		} catch (\Throwable) {
			return null;
		}
		if (!$k instanceof Folder) {
			return null;
		}
		$n = 0;
		$stapel = [$k];
		while ($stapel !== [] && $n < self::MAX_EINLESEN) {
			$ordner = array_pop($stapel);
			foreach ($ordner->getDirectoryListing() as $kind) {
				if ($kind instanceof Folder) {
					$stapel[] = $kind;
				} elseif ($kind instanceof File && $this->vormerken($kind->getId(), $o['nutzer'], 'ordner', $o['art'])) {
					$n++;
					if ($n >= self::MAX_EINLESEN) {
						break;
					}
				}
			}
		}
		return $n;
	}

	/**
	 * Leere oder fehlende Nutzer-ID (NC 35 typisiert getUID() als nicht leer, NC 34 nicht – gilt für beide)
	 *
	 * @psalm-assert-if-false string $uid
	 */
	public static function leer(?string $uid): bool {
		return $uid === null || $uid === '';
	}
}
