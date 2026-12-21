<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Import;

use OCA\MailArchiv\Abholung\Zeitbudget;
use OCA\MailArchiv\Db\Zeile;
use OCA\MailArchiv\Service\Archivierer;
use OCA\MailArchiv\Service\Konfig;
use OCA\MailArchiv\Service\PostfachService;
use OCA\MailArchiv\Service\ProtokollService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\IDBConnection;
use OCP\ITempManager;

/**
 * Import von Altbeständen in ein Postfach: .eml (eine Mail), .mbox (mboxrd/mboxo, Trennzeilen „From “),
 * .zip (darin .eml und .mbox). Quelle ist eine Datei in den Nextcloud-Dateien des Verwalters (Auftrag im Hintergrund)
 * oder ein Pfad auf dem Server (occ mailarchiv:import). Jede Mail läuft durch denselben Archivierer wie beim Abruf
 * (Prüfsumme, Deduplizierung, Regeln, Protokoll „importiert“). Der Auftrag merkt sich die Position und setzt fort.
 * Hinweis: mbox speichert Zeilenenden meist als LF; archiviert wird die Mail so, wie sie in der Datei steht.
 */
class ImportService {
	public const ARTEN = ['eml', 'mbox', 'zip'];
	/** Längstes Stück einer mbox-Zeile im Speicher; längere Zeilen kommen in mehreren Stücken (ZIP-Bombe ohne Umbruch) */
	public const MAX_STUECK = 1048576;

	public function __construct(
		private IDBConnection $db,
		private Archivierer $archivierer,
		private PostfachService $postfaecher,
		private ProtokollService $protokoll,
		private Konfig $konfig,
		private IRootFolder $root,
		private ITempManager $temp,
		private ITimeFactory $zeit,
	) {
	}

	/** Höchste vergebene UID im Ordner (0 bei leerem Ordner). */
	private function hoechsteUid(int $ordnerId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->selectAlias($qb->func()->max('uid'), 'n')->from('ma_vorkommen')
			->where($qb->expr()->eq('ordner_id', $qb->createNamedParameter($ordnerId, IQueryBuilder::PARAM_INT)));
		return Zeile::int(Zeile::eine($qb->executeQuery()) ?? [], 'n');
	}

	public static function artAus(string $name): ?string {
		$e = strtolower(pathinfo($name, PATHINFO_EXTENSION));
		return match ($e) {
			'eml', 'msg822' => 'eml',
			'mbox', 'mbx', 'mbs' => 'mbox',
			'zip' => 'zip',
			default => null,
		};
	}

	/** Import-Auftrag für eine Datei aus den Nextcloud-Dateien des Nutzers anlegen. */
	public function beantragen(int $postfachId, string $nutzer, string $pfad): int {
		$p = $this->postfaecher->roh($postfachId) ?? throw new \InvalidArgumentException('postfach');
		if (Zeile::str($p, 'zustand') === 'stillgelegt') {
			throw new \InvalidArgumentException('postfach');
		}
		$datei = $this->datei($nutzer, $pfad);
		if (self::artAus($datei->getName()) === null) {
			throw new \InvalidArgumentException('dateityp');
		}
		$qb = $this->db->getQueryBuilder();
		$qb->insert('ma_auftrag')->values([
			'art' => $qb->createNamedParameter('import'),
			'zustand' => $qb->createNamedParameter('wartet'),
			'parameter' => $qb->createNamedParameter(json_encode(['postfach' => $postfachId, 'pfad' => $pfad, 'name' => $datei->getName()], JSON_UNESCAPED_UNICODE)),
			'stand' => $qb->createNamedParameter(json_encode(['position' => 0, 'nr' => 0])),
			'gesamt' => $qb->createNamedParameter((int)$datei->getSize(), IQueryBuilder::PARAM_INT),
			'von' => $qb->createNamedParameter($nutzer),
			'erstellt' => $qb->createNamedParameter($this->zeit->getTime(), IQueryBuilder::PARAM_INT),
		])->executeStatement();
		$id = $qb->getLastInsertId();
		$this->protokoll->schreiben('import_beantragt', $nutzer, null, ['auftrag' => $id, 'postfach' => $postfachId]);
		return $id;
	}

	private function datei(string $nutzer, string $pfad): File {
		$d = $this->root->getUserFolder($nutzer)->get($pfad);
		if (!$d instanceof File || !$d->isReadable()) {
			throw new \InvalidArgumentException('datei');
		}
		return $d;
	}

	/**
	 * Einen Import-Auftrag weiterführen.
	 *
	 * @param array<string, mixed> $auftrag Zeile aus ma_auftrag
	 * @return bool fertig
	 */
	public function weiter(array $auftrag, Zeitbudget $budget): bool {
		$p = Zeile::json($auftrag, 'parameter');
		$s = Zeile::json($auftrag, 'stand');
		$postfachId = is_int($p['postfach'] ?? null) ? $p['postfach'] : 0;
		$pfad = is_string($p['pfad'] ?? null) ? $p['pfad'] : '';
		$nutzer = Zeile::str($auftrag, 'von');
		$this->basis = Zeile::int($auftrag, 'fortschritt');
		$this->zaehler = ['neu' => 0, 'bekannt' => 0, 'uebersprungen' => 0];
		$datei = $this->datei($nutzer, $pfad);
		$art = self::artAus($datei->getName()) ?? throw new \InvalidArgumentException('dateityp');
		$quelle = $datei->getName();
		if ($art === 'zip') {
			$lokal = $this->temp->getTemporaryFile('.zip');
			if ($lokal === false) {
				throw new \RuntimeException('temp');
			}
			try {
				$ein = $datei->fopen('rb');
				$aus = fopen($lokal, 'wb');
				if ($ein === false || $aus === false) {
					throw new \RuntimeException('lesen');
				}
				stream_copy_to_stream($ein, $aus);
				fclose($ein);
				fclose($aus);
				return $this->lokal($lokal, 'zip', $postfachId, $quelle, $s, $budget, $nutzer, Zeile::int($auftrag, 'id'));
			} finally {
				@unlink($lokal);
			}
		}
		$strom = $datei->fopen('rb');
		if ($strom === false) {
			throw new \RuntimeException('lesen');
		}
		try {
			return $this->strom($strom, $art, $postfachId, $quelle, $s, $budget, $nutzer, Zeile::int($auftrag, 'id'));
		} finally {
			fclose($strom);
		}
	}

	/**
	 * Import aus einer Datei auf dem Server (occ). Ohne Zeitgrenze.
	 *
	 * @return array{neu: int, bekannt: int, uebersprungen: int}
	 */
	public function ausPfad(string $pfad, int $postfachId, string $akteur): array {
		$art = self::artAus($pfad) ?? throw new \InvalidArgumentException('dateityp');
		if (!is_file($pfad) || !is_readable($pfad)) {
			throw new \InvalidArgumentException('datei');
		}
		$this->postfaecher->roh($postfachId) ?? throw new \InvalidArgumentException('postfach');
		$this->zaehler = ['neu' => 0, 'bekannt' => 0, 'uebersprungen' => 0];
		$this->lokal($pfad, $art, $postfachId, basename($pfad), [], new Zeitbudget(null), $akteur, null);
		return $this->zaehler;
	}

	/** @var array{neu: int, bekannt: int, uebersprungen: int} */
	private array $zaehler = ['neu' => 0, 'bekannt' => 0, 'uebersprungen' => 0];
	private int $basis = 0;

	/** @param array<array-key, mixed> $stand */
	private function lokal(string $pfad, string $art, int $postfachId, string $quelle, array $stand, Zeitbudget $budget, string $akteur, ?int $auftragId): bool {
		if ($art !== 'zip') {
			$h = fopen($pfad, 'rb');
			if ($h === false) {
				throw new \RuntimeException('lesen');
			}
			try {
				return $this->strom($h, $art, $postfachId, $quelle, $stand, $budget, $akteur, $auftragId);
			} finally {
				fclose($h);
			}
		}
		$zip = new \ZipArchive();
		if ($zip->open($pfad, \ZipArchive::RDONLY) !== true) {
			throw new \InvalidArgumentException('zip');
		}
		try {
			$start = is_int($stand['eintrag'] ?? null) ? $stand['eintrag'] : 0;
			$innen = is_array($stand['innen'] ?? null) ? $stand['innen'] : [];
			for ($i = $start; $i < $zip->numFiles; $i++) {
				$name = (string)$zip->getNameIndex($i);
				$a = self::artAus($name);
				if ($a === null || $a === 'zip' || str_starts_with(basename($name), '._')) {
					continue;
				}
				$info = $zip->statIndex($i);
				if ($info === false || $info['size'] > 20 * 1024 * 1024 * 1024) {
					continue;
				}
				$h = $zip->getStream($name);
				if ($h === false) {
					continue;
				}
				try {
					$fertig = $this->strom($h, $a, $postfachId, $quelle . '/' . $name, $i === $start ? $innen : [], $budget, $akteur, $auftragId,
						fn (array $st): array => ['eintrag' => $i, 'innen' => $st]);
				} finally {
					fclose($h);
				}
				if (!$fertig) {
					return false;
				}
				$this->standSetzen($auftragId, ['eintrag' => $i + 1, 'innen' => []]);
			}
			return true;
		} finally {
			$zip->close();
		}
	}

	/**
	 * @param resource $h
	 * @param array<array-key, mixed> $stand {position, nr}
	 * @param (callable(array): array)|null $huelle verpackt den Stand (für ZIP-Einträge)
	 */
	private function strom($h, string $art, int $postfachId, string $quelle, array $stand, Zeitbudget $budget, string $akteur, ?int $auftragId, ?callable $huelle = null): bool {
		$ordner = $this->postfaecher->ordner($postfachId, 'Import/' . mb_substr($quelle, 0, 400));
		$p = $this->postfaecher->roh($postfachId) ?? throw new \InvalidArgumentException('postfach');
		$postfach = ['id' => $postfachId, 'adresse' => Zeile::strOderNull($p, 'adresse'), 'art' => Zeile::str($p, 'art'), 'klasse_id' => Zeile::intOderNull($p, 'klasse_id')];
		$nr = is_int($stand['nr'] ?? null) ? $stand['nr'] : 0;
		$position = is_int($stand['position'] ?? null) ? $stand['position'] : 0;
		// Eine zweite Datei gleichen Namens landet im selben Ordner: ihre UIDs zählen hinter den vorhandenen weiter, sonst
		// verwürfe der eindeutige Schlüssel (Ordner, UID) ihre Vorkommen und die Mails wären unsichtbar (Gesamtprüfung C).
		// Der Startwert steht im Auftragsstand, damit ein fortgesetzter Import dieselben UIDs vergibt.
		$uidAb = is_int($stand['uid_ab'] ?? null) ? $stand['uid_ab'] : $this->hoechsteUid($ordner['id']);
		$st = fn (int $pos, int $n): array => $huelle === null ? ['position' => $pos, 'nr' => $n, 'uid_ab' => $uidAb] : $huelle(['position' => $pos, 'nr' => $n, 'uid_ab' => $uidAb]);
		if (!isset($stand['uid_ab'])) {
			$this->standSetzen($auftragId, $st($position, $nr));
		}
		if ($art === 'eml') {
			if ($nr > 0) {
				return true;
			}
			$this->eine($h, $postfach, $ordner['id'], $uidAb + 1, $quelle, $akteur, null);
			$this->standSetzen($auftragId, $st(0, 1));
			return true;
		}
		// mbox: bis zur Position vorspulen (Ströme aus Nextcloud-Dateien sind nicht immer suchbar)
		$gelesen = 0;
		while ($gelesen < $position && !feof($h)) {
			$b = fread($h, (int)min(1048576, $position - $gelesen));
			if ($b === false || $b === '') {
				break;
			}
			$gelesen += strlen($b);
		}
		$max = $this->konfig->maxGroesse();
		$tmp = null;
		$aus = null;
		$ctx = null;
		$groesse = 0;
		$zuGross = false;
		$offen = false;
		$beginn = $gelesen;
		$leerVorher = true;
		// Beginnt das nächste Stück eine neue Zeile? Nur dann zählen Trennzeile, Leerzeile und „>From “
		$zeilenanfang = true;
		$fertig = true;
		// Psalm verfolgt die Referenzen in die Schließung nicht und hält $offen/$tmp/$aus für konstant
		/**
		 * @psalm-suppress RedundantCondition
		 * @psalm-suppress TypeDoesNotContainType
		 * @psalm-suppress NoValue
		 */
		$abschliessen = function () use (&$tmp, &$aus, &$ctx, &$groesse, &$zuGross, &$offen, &$nr, $postfach, $ordner, $quelle, $akteur, $uidAb): void {
			if (!$offen) {
				return;
			}
			$offen = false;
			$nr++;
			if ($aus !== null) {
				fclose($aus);
				$aus = null;
			}
			if ($zuGross) {
				$this->protokoll->schreiben('uebersprungen', $akteur, null, ['postfach' => $postfach['id'], 'grund' => 'zu_gross', 'groesse' => $groesse, 'quelle' => 'import']);
				$this->zaehler['uebersprungen']++;
			} elseif ($tmp !== null && $ctx !== null && $groesse > 0) {
				$r = $this->archivierer->ablegen($tmp, hash_final($ctx), $groesse, $postfach, $ordner['id'], $uidAb + $nr, null, null, 'importiert', $akteur, 'Import/' . $quelle);
				$this->zaehler[$r['neu'] ? 'neu' : 'bekannt']++;
			}
			if ($tmp !== null) {
				@unlink($tmp);
				$tmp = null;
			}
		};
		try {
			while (($zeile = fgets($h, self::MAX_STUECK)) !== false) {
				$laenge = strlen($zeile);
				$amAnfang = $zeilenanfang;
				$zeilenanfang = str_ends_with($zeile, "\n");
				if ($amAnfang && $leerVorher && str_starts_with($zeile, 'From ')) {
					$abschliessen();
					$this->standSetzen($auftragId, $st($beginn, $nr));
					if ($budget->abgelaufen()) {
						$fertig = false;
						break;
					}
					$t = $this->temp->getTemporaryFile('.eml');
					$tmp = is_string($t) && $t !== '' ? $t : null;
					$f = $tmp === null ? false : fopen($tmp, 'wb');
					$aus = $f === false ? null : $f;
					if ($aus === null) {
						throw new \RuntimeException('temp');
					}
					$ctx = hash_init('sha256');
					$groesse = 0;
					$zuGross = false;
					$offen = true;
					$gelesen += $laenge;
					$beginn = $gelesen;
					$leerVorher = false;
					continue;
				}
				$beginnZeile = $gelesen;
				$gelesen += $laenge;
				$leerVorher = $amAnfang && rtrim($zeile, "\r\n") === '';
				if (!$offen) {
					// Datei beginnt nicht mit „From “ – als eine einzelne Mail behandeln
					$t = $this->temp->getTemporaryFile('.eml');
					$tmp = is_string($t) && $t !== '' ? $t : null;
					$f = $tmp === null ? false : fopen($tmp, 'wb');
					$aus = $f === false ? null : $f;
					if ($aus === null) {
						throw new \RuntimeException('temp');
					}
					$ctx = hash_init('sha256');
					$groesse = 0;
					$zuGross = false;
					$offen = true;
					$beginn = $beginnZeile;
				}
				if ($amAnfang && preg_match('/^>+From /', $zeile) === 1) {
					$zeile = substr($zeile, 1);
				}
				if ($zuGross) {
					continue;
				}
				$groesse += strlen($zeile);
				if ($groesse > $max) {
					$zuGross = true;
					continue;
				}
				if ($ctx === null || $aus === null) {
					continue;
				}
				hash_update($ctx, $zeile);
				fwrite($aus, $zeile);
			}
			if ($fertig) {
				$abschliessen();
				$this->standSetzen($auftragId, $st($gelesen, $nr));
			}
		} finally {
			if ($aus !== null) {
				fclose($aus);
			}
			if ($tmp !== null) {
				@unlink($tmp);
			}
		}
		return $fertig;
	}

	/**
	 * @param resource $h
	 * @param array{id: int, adresse: ?string, art: string, klasse_id: ?int} $postfach
	 */
	private function eine($h, array $postfach, int $ordnerId, int $nr, string $quelle, string $akteur, ?int $eingang): void {
		$tmp = $this->temp->getTemporaryFile('.eml');
		if ($tmp === false) {
			throw new \RuntimeException('temp');
		}
		try {
			$aus = fopen($tmp, 'wb');
			if ($aus === false) {
				throw new \RuntimeException('temp');
			}
			$ctx = hash_init('sha256');
			$groesse = 0;
			$max = $this->konfig->maxGroesse();
			while (!feof($h)) {
				$b = fread($h, 1048576);
				if ($b === false || $b === '') {
					break;
				}
				$groesse += strlen($b);
				if ($groesse > $max) {
					break;
				}
				hash_update($ctx, $b);
				fwrite($aus, $b);
			}
			fclose($aus);
			if ($groesse > $max) {
				$this->protokoll->schreiben('uebersprungen', $akteur, null, ['postfach' => $postfach['id'], 'grund' => 'zu_gross', 'quelle' => 'import']);
				$this->zaehler['uebersprungen']++;
				return;
			}
			if ($groesse === 0) {
				return;
			}
			$r = $this->archivierer->ablegen($tmp, hash_final($ctx), $groesse, $postfach, $ordnerId, $nr, null, $eingang, 'importiert', $akteur, 'Import/' . $quelle);
			$this->zaehler[$r['neu'] ? 'neu' : 'bekannt']++;
		} finally {
			@unlink($tmp);
		}
	}

	/** @param array<string, mixed> $stand */
	private function standSetzen(?int $auftragId, array $stand): void {
		if ($auftragId === null) {
			return;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->update('ma_auftrag')
			->set('stand', $qb->createNamedParameter(json_encode($stand)))
			->set('fortschritt', $qb->createNamedParameter($this->basis + $this->zaehler['neu'] + $this->zaehler['bekannt'], IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($auftragId, IQueryBuilder::PARAM_INT)))->executeStatement();
	}

	/** @return array{neu: int, bekannt: int, uebersprungen: int} */
	public function zaehler(): array {
		return $this->zaehler;
	}
}
