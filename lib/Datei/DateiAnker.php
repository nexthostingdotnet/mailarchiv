<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Datei;

use OCA\MailArchiv\Anker\AnkerService;
use OCA\MailArchiv\Anker\Beleg;
use OCA\MailArchiv\AppInfo\Application;
use OCA\MailArchiv\Db\Zeile;
use OCA\MailArchiv\Lizenz\AnkerSchluessel;
use OCA\MailArchiv\Service\ProtokollService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IAppConfig;
use OCP\IDBConnection;

/**
 * Datei-Anker: Sobald neue Dateien abgelegt sind (höchstens stündlich), geht der Kopf der Protokollkette mit Zahl und
 * Bytes des Dateiarchivs an den Lizenzserver und kommt mit Zeit und Ed25519-Signatur (Anker-Schlüssel) zurück. Der Beleg
 * belegt, dass die Kette bis zu diesem Eintrag – und damit jede bis dahin abgelegte Datei – zu dieser Zeit so bestand.
 * Maßgeblich ist immer die Zeit aus der signierten Quittung, nie die Spalte: Anzeige, Prüfung und Prüfbericht lesen sie
 * aus dem geprüften Beleg. Der Server verankert nur den heutigen Tag und jede Stelle (seq) nur einmal, eine
 * umgeschriebene Kette lässt sich also nicht rückdatieren.
 *
 * Diese Leistung erbringt der Server nur mit dem Zusatzbaustein Dateiarchiv und innerhalb des gebuchten Kontingents;
 * das ist der Kern des Plus-Werts (ein entfernter Lizenz-Check im Code ergibt keine Belege).
 *
 * Nach dem Zurückspielen einer Sicherung kann der Server für dieselbe Stelle (Tag, seq) schon einen anderen Stand
 * kennen („anker_vergeben“). Das ist keine kaputte Kette, sondern der Nachweis, dass Einträge nach der Sicherung fehlen:
 * die Seite sagt genau das, der nächste Anker gelingt an einer neuen Stelle.
 */
class DateiAnker {
	public const HINWEIS = 'datei_anker_hinweis';

	public function __construct(
		private IDBConnection $db,
		private AnkerService $anker,
		private ProtokollService $protokoll,
		private DateiService $dateien,
		private DateiKonfig $konfig,
		private IAppConfig $appConfig,
		private ITimeFactory $zeit,
	) {
	}

	/** Höchste seq, die schon verankert ist (0 = keine) */
	public function verankertBis(): int {
		$qb = $this->db->getQueryBuilder();
		$qb->selectAlias($qb->func()->max('seq'), 'm')->from('ma_datei_anker');
		return Zeile::int(Zeile::eine($qb->executeQuery()) ?? [], 'm');
	}

	/** Höchste seq einer abgelegten Datei */
	private function letzteDatei(): int {
		$qb = $this->db->getQueryBuilder();
		$qb->selectAlias($qb->func()->max('seq'), 'm')->from('ma_datei');
		return Zeile::int(Zeile::eine($qb->executeQuery()) ?? [], 'm');
	}

	/**
	 * @param bool $sofort auch ohne neue Dateien (Knopf „Jetzt verankern“)
	 * @return string ok, nichts_neu, aus, plus_noetig oder ein Ablehnungsgrund des Servers (anker_vergeben, kontingent, netz, …)
	 */
	public function verankern(bool $sofort = false, string $akteur = 'system'): string {
		if (!$this->dateien->plus()) {
			return 'plus_noetig';
		}
		if (!$this->konfig->ankerAn()) {
			return 'aus';
		}
		$bis = $this->verankertBis();
		$letzte = $this->letzteDatei();
		if ($letzte === 0 || (!$sofort && $letzte <= $bis)) {
			return 'nichts_neu';
		}
		[$seq, $kopf] = $this->protokoll->kopf();
		$bestand = $this->dateien->bestand();
		$tag = gmdate('Y-m-d', $this->zeit->getTime());
		$r = $this->anker->verankernDateien($tag, $seq, $kopf, $bestand['dateien'], $bestand['bytes']);
		if ($r['beleg'] === null) {
			$grund = $r['grund'] ?? 'netz';
			if (in_array($grund, ['anker_vergeben', 'anker_tag', 'kontingent', 'falsche_app'], true)) {
				$this->hinweisSetzen($grund, $tag, $seq);
				$this->protokoll->schreiben('datei_anker_abgelehnt', $akteur, null, ['tag' => $tag, 'seq' => $seq, 'grund' => $grund]);
			}
			return $grund;
		}
		$z = is_array($r['daten']) ? ($r['daten']['zeit'] ?? null) : null;
		$t = is_string($z) ? strtotime($z) : false;
		$zeit = $t === false ? $this->zeit->getTime() : $t;
		$qt = is_array($r['daten']) ? ($r['daten']['tag'] ?? null) : null;
		$tag = is_string($qt) ? $qt : $tag;
		$qb = $this->db->getQueryBuilder();
		$qb->insert('ma_datei_anker')->values([
			'tag' => $qb->createNamedParameter($tag),
			'seq' => $qb->createNamedParameter($seq, IQueryBuilder::PARAM_INT),
			'kopf_hash' => $qb->createNamedParameter($kopf),
			'dateien' => $qb->createNamedParameter($bestand['dateien'], IQueryBuilder::PARAM_INT),
			'bytes' => $qb->createNamedParameter($bestand['bytes'], IQueryBuilder::PARAM_INT),
			'zeit' => $qb->createNamedParameter($zeit, IQueryBuilder::PARAM_INT),
			'beleg' => $qb->createNamedParameter($r['beleg']),
		]);
		try {
			$qb->executeStatement();
		} catch (DbException $e) {
			if ($e->getReason() !== DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw $e;
			}
			return 'ok';
		}
		$this->protokoll->schreiben('datei_verankert', $akteur, null, ['tag' => $tag, 'seq' => $seq, 'kopf_hash' => $kopf,
			'dateien' => $bestand['dateien'], 'bytes' => $bestand['bytes'], 'beleg_sha256' => hash('sha256', $r['beleg'])]);
		$this->appConfig->deleteKey(Application::APP_ID, self::HINWEIS);
		return 'ok';
	}

	private function hinweisSetzen(string $grund, string $tag, int $seq): void {
		$this->appConfig->setValueString(Application::APP_ID, self::HINWEIS, (string)json_encode(['grund' => $grund, 'tag' => $tag, 'seq' => $seq, 'zeit' => $this->zeit->getTime()]));
	}

	/** @return array{grund: string, tag: string, seq: int, zeit: int}|null */
	public function hinweis(): ?array {
		$h = json_decode($this->appConfig->getValueString(Application::APP_ID, self::HINWEIS, ''), true);
		if (!is_array($h) || !is_string($h['grund'] ?? null)) {
			return null;
		}
		return ['grund' => $h['grund'], 'tag' => is_string($h['tag'] ?? null) ? $h['tag'] : '', 'seq' => is_int($h['seq'] ?? null) ? $h['seq'] : 0,
			'zeit' => is_int($h['zeit'] ?? null) ? $h['zeit'] : 0];
	}

	/**
	 * Letzte Anker für die Anzeige. Zeit und Zahlen kommen aus der geprüften Quittung; passt sie nicht (ungültig,
	 * unbekannter Schlüssel, Testschlüssel), steht gueltig = false und zeit = null.
	 *
	 * @return list<array{id: int, tag: string, seq: int, kopf_hash: string, dateien: int, bytes: int, zeit: ?int, gueltig: bool}>
	 */
	public function liste(int $limit = 50): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'tag', 'seq', 'kopf_hash', 'dateien', 'bytes', 'zeit', 'beleg')->from('ma_datei_anker')->orderBy('seq', 'DESC')->setMaxResults($limit);
		$schluessel = $this->anker->schluessel();
		return array_map(fn (array $z): array => $this->anzeige($z, $schluessel), Zeile::alle($qb->executeQuery()));
	}

	/**
	 * Erster Anker, der die Stelle seq abdeckt (Einzelheiten einer Datei), mit Zeit aus der geprüften Quittung.
	 *
	 * @return array{id: int, tag: string, seq: int, kopf_hash: string, dateien: int, bytes: int, zeit: ?int, gueltig: bool}|null
	 */
	public function fuerSeq(int $seq): ?array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'tag', 'seq', 'kopf_hash', 'dateien', 'bytes', 'zeit', 'beleg')->from('ma_datei_anker')
			->where($qb->expr()->gte('seq', $qb->createNamedParameter($seq, IQueryBuilder::PARAM_INT)))->orderBy('seq')->setMaxResults(1);
		$z = Zeile::eine($qb->executeQuery());
		return $z === null ? null : $this->anzeige($z, $this->anker->schluessel());
	}

	/**
	 * Ein Anker für Anzeige und Prüfbericht: Zeit nur aus der geprüften Quittung.
	 *
	 * @param array<string, mixed> $z Zeile aus ma_datei_anker oder Eintrag aus belege()
	 * @param array<string, string>|null $schluessel
	 * @return array{id: int, tag: string, seq: int, kopf_hash: string, dateien: int, bytes: int, zeit: ?int, gueltig: bool}
	 */
	public function anzeige(array $z, ?array $schluessel = null): array {
		$schluessel ??= $this->anker->schluessel();
		$b = self::zeileLesen($z);
		$fehler = self::belegFehler($b, $schluessel, AnkerSchluessel::EINGEBAUT);
		$d = $fehler === null ? self::daten($b['beleg'], $schluessel) : null;
		return ['id' => $b['id'], 'tag' => $b['tag'], 'seq' => $b['seq'], 'kopf_hash' => $b['kopf_hash'], 'dateien' => $b['dateien'], 'bytes' => $b['bytes'],
			'zeit' => $d === null ? null : (int)strtotime((string)$d['zeit']), 'gueltig' => $d !== null];
	}

	/**
	 * @param array<string, mixed> $z
	 * @return array{id: int, tag: string, seq: int, kopf_hash: string, dateien: int, bytes: int, zeit: int, beleg: string}
	 */
	private static function zeileLesen(array $z): array {
		return ['id' => Zeile::int($z, 'id'), 'tag' => Zeile::str($z, 'tag'), 'seq' => Zeile::int($z, 'seq'), 'kopf_hash' => Zeile::str($z, 'kopf_hash'),
			'dateien' => Zeile::int($z, 'dateien'), 'bytes' => Zeile::int($z, 'bytes'), 'zeit' => Zeile::int($z, 'zeit'), 'beleg' => Zeile::str($z, 'beleg')];
	}

	/**
	 * @param array<string, string> $schluessel
	 * @return array<array-key, mixed>|null
	 */
	private static function daten(string $beleg, array $schluessel): ?array {
		$u = json_decode($beleg, true);
		return is_array($u) ? Beleg::pruefen($u, $schluessel) : null;
	}

	/**
	 * Passt ein Beleg in sich und zu seiner Zeile? Rein, ohne Kette (für Tests). Geprüft: Signatur mit einem Schlüssel
	 * der App (Testschlüssel aus config.php zählen nicht als echt), Kette „dateien“, Tag, seq, Zahl und Bytes wie in der
	 * Zeile, Zeit wie in der Zeile und Tag = UTC-Tag dieser Zeit (ein Tag Spiel).
	 *
	 * @param array{tag: string, seq: int, dateien: int, bytes: int, zeit: int, beleg: string, ...} $b
	 * @param array<string, string> $schluessel alle bekannten (eingebaut und Test)
	 * @param array<string, string> $eingebaut nur die in der App eingebauten
	 * @return string|null Fehlerart oder null
	 */
	public static function belegFehler(array $b, array $schluessel, array $eingebaut): ?string {
		$u = json_decode($b['beleg'], true);
		if (!is_array($u) || !is_string($u['kid'] ?? null)) {
			return 'anker_beleg_kaputt';
		}
		if (!isset($schluessel[$u['kid']])) {
			// Neue Anker-Schlüssel kommen mit einem App-Update vor ihrem ersten Einsatz; im Betrieb gibt es den Fall nicht
			return 'anker_nicht_pruefbar';
		}
		if (!isset($eingebaut[$u['kid']])) {
			return 'anker_testschluessel';
		}
		$d = Beleg::pruefen($u, $schluessel);
		if ($d === null || ($d['kette'] ?? null) !== 'dateien' || ($d['tag'] ?? null) !== $b['tag'] || ($d['seq'] ?? null) !== $b['seq']) {
			return 'anker_beleg_ungueltig';
		}
		if (($d['dateien'] ?? null) !== $b['dateien'] || ($d['bytes'] ?? null) !== $b['bytes']) {
			return 'anker_beleg_ungueltig';
		}
		$t = is_string($d['zeit'] ?? null) ? strtotime($d['zeit']) : false;
		if ($t === false || $t !== $b['zeit'] || !AnkerService::tagNah($b['tag'], gmdate('Y-m-d', $t))) {
			return 'anker_zeit';
		}
		return null;
	}

	/** @return list<array{id: int, tag: string, seq: int, kopf_hash: string, dateien: int, bytes: int, zeit: int, beleg: string}> alle Belege, älteste zuerst */
	public function belege(): array {
		$aus = [];
		$ab = 0;
		while (true) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('id', 'tag', 'seq', 'kopf_hash', 'dateien', 'bytes', 'zeit', 'beleg')->from('ma_datei_anker')
				->where($qb->expr()->gt('id', $qb->createNamedParameter($ab, IQueryBuilder::PARAM_INT)))->orderBy('id')->setMaxResults(1000);
			$zeilen = Zeile::alle($qb->executeQuery());
			if ($zeilen === []) {
				return $aus;
			}
			foreach ($zeilen as $z) {
				$aus[] = self::zeileLesen($z);
				$ab = Zeile::int($z, 'id');
			}
		}
	}

	/**
	 * Belege gegen die Kette prüfen: belegFehler(), dazu muss der signierte Kopf-Hash heute noch der Hash der Kette an
	 * dieser seq sein, und alle signierten Einträge „datei_verankert“ brauchen ihre Zeile (wer Zeilen löscht, fällt auf).
	 * Jede Abweichung zählt, auch ein unbekannter oder ein Test-Schlüssel.
	 *
	 * Instanz-Kennung und Schlüssel-Fingerabdruck der Quittung werden bewusst nicht mit dem heutigen Stand verglichen:
	 * Nach einem Umzug oder einem neuen Lizenzschlüssel bleiben alte Belege gültig. Eine zweite Lizenz verankert nur ihre
	 * eigenen Plätze, und auch dort nur den heutigen Tag.
	 *
	 * @return list<array{art: string, seq: int}>
	 */
	public function pruefen(): array {
		$schluessel = $this->anker->schluessel();
		$eingebaut = AnkerSchluessel::EINGEBAUT;
		$fehler = [];
		$gesehen = [];
		foreach ($this->belege() as $b) {
			$gesehen[$b['tag'] . '/' . $b['seq']] = true;
			$art = self::belegFehler($b, $schluessel, $eingebaut);
			if ($art === null) {
				$d = self::daten($b['beleg'], $schluessel) ?? [];
				$e = $this->dateien->eintrag($b['seq']);
				if ($e === null || !is_string($d['kopf_hash'] ?? null) || !hash_equals($d['kopf_hash'], Zeile::str($e, 'hash'))
					|| !hash_equals($d['kopf_hash'], $b['kopf_hash'])) {
					$art = 'anker_passt_nicht';
				}
			}
			if ($art !== null) {
				$fehler[] = ['art' => $art, 'seq' => $b['seq']];
			}
		}
		foreach ($this->protokoll->echteNachArten(['datei_verankert']) as $e) {
			$k = (is_string($e['daten']['tag'] ?? null) ? $e['daten']['tag'] : '') . '/' . (is_int($e['daten']['seq'] ?? null) ? $e['daten']['seq'] : 0);
			if (!isset($gesehen[$k])) {
				$fehler[] = ['art' => 'anker_fehlt', 'seq' => $e['seq']];
			}
		}
		return $fehler;
	}
}
