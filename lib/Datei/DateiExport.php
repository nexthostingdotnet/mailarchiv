<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Datei;

use OCA\MailArchiv\Anker\AnkerService;
use OCA\MailArchiv\Db\Zeile;
use OCA\MailArchiv\Export\ExportService;
use OCA\MailArchiv\Export\ZipSchreiber;
use OCA\MailArchiv\Lizenz\AnkerSchluessel;
use OCA\MailArchiv\Service\Kette;
use OCA\MailArchiv\Service\ProtokollService;
use OCA\MailArchiv\Speicher\DateiSpeicher;
use OCA\MailArchiv\Zeitstempel\ZeitstempelService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Export des Dateiarchivs als ZIP (Datenträgerüberlassung, „Z3“), auch für den Prüferzugang:
 * - dateien/JJJJ/<art>/<id>_<name> – unveränderte Originale (gleiche SHA-256 wie im Archiv)
 * - verzeichnis.csv – eine Zeile je Datei (ID, Name, Art, Ablage, Frist, Größe, SHA-256, Pfad im ZIP, Quelle, Eintrag)
 * - pruefsummen.sha256 – prüfbar mit „sha256sum -c pruefsummen.sha256“
 * - protokoll.csv – Einträge „datei_archiviert“ und „datei_verankert“ samt Kettenhashes
 * - anker/ – Datei-Anker (signierte Belege) und die öffentlichen Anker-Schlüssel zum Nachprüfen
 * - zeitstempel/ – RFC-3161-Stempel der Tagessiegel (dieselbe Protokollkette), mit Anleitung für openssl ts -verify
 * - pruefbericht.txt, LIESMICH.txt
 * Erst protokollieren, dann senden. Lesen und Export sind nie an Plus gebunden.
 */
class DateiExport {
	public const MAX_WEB = 20000;

	public function __construct(
		private IDBConnection $db,
		private DateiService $dateien,
		private DateiSpeicher $speicher,
		private DateiAnker $anker,
		private AnkerService $ankerService,
		private ProtokollService $protokoll,
		private ITimeFactory $zeit,
		private ?ZeitstempelService $zeitstempel = null,
	) {
	}

	/**
	 * @param array<array-key, mixed> $filter q, art, von, bis, quelle, ids
	 * @param callable(string): void $senke
	 * @param array<string, int> $zuordnung z. B. ['pruefer' => 3]
	 * @return array{dateien: int, bytes: int}
	 */
	public function export(array $filter, string $akteur, callable $senke, int $max = PHP_INT_MAX, array $zuordnung = []): array {
		$vorab = $this->vorab($filter, $max);
		$this->protokoll->schreiben('datei_export', $akteur, null, ['dateien' => $vorab['dateien'], 'bytes' => $vorab['bytes'], 'pruefsummen_sha256' => $vorab['hash'],
			'filter' => self::filterKurz($filter)] + $zuordnung);
		$jetzt = $this->zeit->getTime();
		// Prüferzugang: ohne Herkunft (Nutzernamen, Pfade) und nur mit den Ankern, die seine Dateien abdecken
		$pruefer = isset($zuordnung['pruefer']);
		$seqs = [];
		$zip = new ZipSchreiber($senke);
		$csv = ExportService::csvZeile(['id', 'name', 'art', 'archiviert_utc', 'frist_bis_utc', 'groesse', 'sha256', 'datei', 'quelle', 'herkunft', 'protokoll_seq']);
		$summen = '';
		$shas = [];
		$n = 0;
		$bytes = 0;
		$ab = 0;
		while ($n < $max && ($ids = $this->dateien->ids($filter, $ab, 200)) !== []) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('*')->from('ma_datei')->where($qb->expr()->in('id', $qb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))->orderBy('id');
			foreach (Zeile::alle($qb->executeQuery()) as $z) {
				if ($n >= $max) {
					break;
				}
				$id = Zeile::int($z, 'id');
				$zeit = Zeile::int($z, 'archiviert_am');
				$pfad = self::pfadImZip($id, Zeile::str($z, 'art'), $zeit, Zeile::str($z, 'name'));
				$schluessel = Zeile::str($z, 'speicher_schluessel');
				$zip->datei($pfad, fn () => $this->speicher->lesen($schluessel), $zeit);
				$sha = Zeile::str($z, 'sha256');
				$frist = Zeile::intOderNull($z, 'frist_bis');
				$csv .= ExportService::csvZeile([(string)$id, Zeile::str($z, 'name'), Zeile::str($z, 'art'), gmdate('Y-m-d\TH:i:s\Z', $zeit),
					$frist === null ? '' : gmdate('Y-m-d', $frist), (string)Zeile::int($z, 'groesse'), $sha, $pfad, Zeile::str($z, 'quelle'),
					$pruefer ? '' : (string)Zeile::strOderNull($z, 'herkunft'), (string)Zeile::int($z, 'seq')]);
				$seqs[] = Zeile::int($z, 'seq');
				$summen .= $sha . '  ' . $pfad . "\n";
				$shas[] = $sha;
				$n++;
				$bytes += Zeile::int($z, 'groesse');
			}
			$ab = max($ids);
		}
		$zip->text('verzeichnis.csv', "\xEF\xBB\xBF" . $csv, $jetzt);
		$zip->text('pruefsummen.sha256', $summen, $jetzt);
		$alle = $this->anker->belege();
		$anker = $pruefer ? self::noetigeBelege($alle, $seqs) : $alle;
		$zip->text('protokoll.csv', "\xEF\xBB\xBF" . $this->protokollCsv($shas, $anker), $jetzt);
		$zip->text('anker/belege.jsonl', implode('', array_map(static fn (array $b): string => $b['beleg'] . "\n", $anker)), $jetzt);
		// Nur die in der App eingebauten Schlüssel; Testschlüssel aus config.php stehen getrennt und gelten nicht als echt
		$eingebaut = AnkerSchluessel::EINGEBAUT;
		$test = array_diff_key($this->ankerService->schluessel(), $eingebaut);
		$zip->text('anker/schluessel.json', (string)json_encode($eingebaut, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), $jetzt);
		if ($test !== []) {
			$zip->text('anker/testschluessel.json', (string)json_encode($test, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), $jetzt);
		}
		$zip->text('pruefbericht.txt', $this->bericht($akteur, $filter, $n, $bytes, $anker, $test !== []), $jetzt);
		// Tagessiegel stempeln dieselbe Protokollkette, in der auch jede abgelegte Datei steht
		foreach ($this->zeitstempel?->exportDateien() ?? [] as $pfad => $inhalt) {
			$zip->text($pfad, $inhalt, $jetzt);
		}
		$zip->text('LIESMICH.txt', self::liesmich(), $jetzt);
		$zip->abschliessen();
		$this->protokoll->schreiben('datei_export_fertig', $akteur, null, ['dateien' => $n, 'bytes' => $bytes, 'pruefsummen_sha256' => hash('sha256', $summen)] + $zuordnung);
		return ['dateien' => $n, 'bytes' => $bytes];
	}

	/**
	 * Je exportierter Stelle der erste Anker, der sie abdeckt. Rein (für Tests).
	 *
	 * @param list<array{id: int, tag: string, seq: int, kopf_hash: string, dateien: int, bytes: int, zeit: int, beleg: string}> $belege
	 * @param list<int> $seqs
	 * @return list<array{id: int, tag: string, seq: int, kopf_hash: string, dateien: int, bytes: int, zeit: int, beleg: string}>
	 */
	public static function noetigeBelege(array $belege, array $seqs): array {
		usort($belege, static fn (array $a, array $b): int => $a['seq'] <=> $b['seq']);
		$aus = [];
		foreach ($seqs as $s) {
			foreach ($belege as $i => $b) {
				if ($b['seq'] >= $s) {
					$aus[$i] = $b;
					break;
				}
			}
		}
		ksort($aus);
		return array_values($aus);
	}

	public static function pfadImZip(int $id, string $art, int $zeit, string $name): string {
		return 'dateien/' . gmdate('Y', $zeit) . '/' . $art . '/' . $id . '_' . ZipSchreiber::name($name);
	}

	/**
	 * @param array<array-key, mixed> $filter
	 * @return array<string, mixed>
	 */
	public static function filterKurz(array $filter): array {
		$aus = [];
		foreach (['q', 'art', 'von', 'bis', 'quelle'] as $k) {
			if (is_scalar($filter[$k] ?? null) && (string)$filter[$k] !== '') {
				$aus[$k] = mb_substr((string)$filter[$k], 0, 200);
			}
		}
		if (is_array($filter['ids'] ?? null)) {
			$aus['ids'] = count($filter['ids']);
		}
		return $aus;
	}

	/**
	 * @param array<array-key, mixed> $filter
	 * @return array{dateien: int, bytes: int, hash: string}
	 */
	private function vorab(array $filter, int $max): array {
		$ctx = hash_init('sha256');
		$n = 0;
		$bytes = 0;
		$ab = 0;
		while ($n < $max && ($ids = $this->dateien->ids($filter, $ab, 500)) !== []) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('sha256', 'groesse')->from('ma_datei')->where($qb->expr()->in('id', $qb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))->orderBy('id');
			foreach (Zeile::alle($qb->executeQuery()) as $z) {
				if ($n >= $max) {
					break;
				}
				hash_update($ctx, Zeile::str($z, 'sha256') . "\n");
				$n++;
				$bytes += Zeile::int($z, 'groesse');
			}
			$ab = max($ids);
		}
		return ['dateien' => $n, 'bytes' => $bytes, 'hash' => hash_final($ctx)];
	}

	/**
	 * @param list<string> $shas
	 * @param list<array{seq: int, ...}> $anker
	 */
	private function protokollCsv(array $shas, array $anker): string {
		$csv = ExportService::csvZeile(['seq', 'zeit_utc', 'art', 'akteur', 'bezug', 'daten', 'vorher', 'hash']);
		$zeilen = [];
		foreach (array_chunk(array_values(array_unique($shas)), 500) as $teil) {
			foreach ($this->protokoll->zuBezuegen($teil) as $e) {
				if (str_starts_with(Zeile::str($e, 'art'), 'datei_')) {
					$zeilen[Zeile::int($e, 'seq')] = $e;
				}
			}
		}
		foreach ($anker as $b) {
			$e = $this->dateien->eintrag($b['seq']);
			if ($e !== null) {
				$zeilen[$b['seq']] = $e;
			}
		}
		ksort($zeilen);
		foreach ($zeilen as $e) {
			$csv .= ExportService::csvZeile([(string)Zeile::int($e, 'seq'), gmdate('Y-m-d\TH:i:s\Z', Zeile::int($e, 'zeit')), Zeile::str($e, 'art'), Zeile::str($e, 'akteur'),
				(string)Zeile::strOderNull($e, 'bezug'), Zeile::str($e, 'daten'), Zeile::str($e, 'vorher'), Zeile::str($e, 'hash')]);
		}
		return $csv;
	}

	/**
	 * @param array<array-key, mixed> $filter
	 * @param list<array{id: int, tag: string, seq: int, kopf_hash: string, dateien: int, bytes: int, zeit: int, beleg: string}> $anker
	 */
	private function bericht(string $akteur, array $filter, int $n, int $bytes, array $anker, bool $testschluessel): string {
		$kette = $this->protokoll->pruefen(1);
		[$seq, $kopf] = $this->protokoll->kopf();
		$ankerFehler = $this->anker->pruefen();
		$z = [];
		$z[] = 'Prüfbericht Dateiarchiv / Audit report file archive';
		$z[] = '===================================================';
		$z[] = 'Erstellt (UTC): ' . gmdate('Y-m-d H:i:s', $this->zeit->getTime());
		$z[] = 'Erstellt von: ' . $akteur;
		$z[] = 'Dateien im Export: ' . $n . ' (' . $bytes . ' Bytes)';
		$z[] = 'Filter: ' . Kette::json(self::filterKurz($filter));
		$z[] = '';
		$z[] = 'Protokollkette (Mails und Dateien gemeinsam)';
		$z[] = '  Einträge geprüft: ' . $kette['geprueft'];
		$z[] = '  Ergebnis: ' . ($kette['ok'] ? 'lückenlos und unverändert' : 'ABWEICHUNG');
		foreach (array_slice($kette['fehler'], 0, 20) as $f) {
			$z[] = '    - seq ' . $f['seq'] . ': ' . $f['art'];
		}
		$z[] = '  Letzter Eintrag: ' . $seq;
		$z[] = '  Kettenkopf (SHA-256): ' . $kopf;
		$z[] = '';
		$z[] = 'Datei-Anker (Zeitstempel vom Lizenzserver, Zeit aus der signierten Quittung, letzte 30)';
		foreach (array_slice(array_reverse($anker), 0, 30) as $b) {
			$a = $this->anker->anzeige($b);
			$z[] = '  ' . ($a['zeit'] === null ? 'ZEIT NICHT PRÜFBAR     ' : gmdate('Y-m-d H:i:s', $a['zeit']) . ' UTC') . '  seq ' . $a['seq'] . '  ' . $a['kopf_hash'] . '  ' . $a['dateien'] . ' Dateien';
		}
		if ($testschluessel) {
			$z[] = '  HINWEIS: Diese Installation kennt Testschlüssel (anker/testschluessel.json). Belege damit gelten nicht als echt.';
		}
		$z[] = '  Ergebnis: ' . ($ankerFehler === [] ? 'alle Belege passen zur Kette' : 'ABWEICHUNG bei ' . count($ankerFehler) . ' Beleg(en)');
		$z[] = '';
		$z[] = 'Prüfung der Dateien: sha256sum -c pruefsummen.sha256';
		$z[] = 'Protokoll nachrechnen: hash = SHA-256(vorher \\n seq \\n zeit \\n art \\n akteur \\n bezug \\n daten), siehe LIESMICH.txt';
		return implode("\n", $z) . "\n";
	}

	private static function liesmich(): string {
		return "Export aus dem Dateiarchiv\n\n"
			. "dateien/            Originaldateien, Byte für Byte wie abgelegt (Jahr der Ablage / Art / ID_Name)\n"
			. "verzeichnis.csv     Übersicht (UTF-8, Semikolon getrennt)\n"
			. "pruefsummen.sha256  SHA-256 je Datei; Prüfung: sha256sum -c pruefsummen.sha256\n"
			. "protokoll.csv       Protokolleinträge zu diesen Dateien und zu den Ankern, mit Kettenhashes\n"
			. "anker/belege.jsonl  Datei-Anker: je Zeile ein signierter Beleg {kid, daten, signatur}\n"
			. "anker/schluessel.json  öffentliche Ed25519-Schlüssel der Anker (kid => base64)\n"
			. "anker/testschluessel.json  nur wenn die Installation Testschlüssel kennt: Belege damit sind KEIN echter Zeitstempel\n"
			. "pruefbericht.txt    Ergebnis der Kettenprüfung und der Anker\n"
			. "zeitstempel/        RFC-3161-Zeitstempel der Tagessiegel (gleiche Kette), prüfbar mit openssl (zeitstempel/LIESMICH.txt)\n\n"
			. "Jeder Protokolleintrag ist mit dem vorherigen verkettet:\n"
			. "hash = SHA-256(vorher + \"\\n\" + seq + \"\\n\" + zeit + \"\\n\" + art + \"\\n\" + akteur + \"\\n\" + bezug + \"\\n\" + daten)\n"
			. "Ein Anker-Beleg ist gültig, wenn die Ed25519-Signatur über \"nh-lizenz-anker-v1\\n\" + kid + \"\\n\" + daten mit dem\n"
			. "Schlüssel zu kid stimmt; daten (base64url, JSON) nennt kette, tag, seq, kopf_hash und zeit. kopf_hash muss dem\n"
			. "hash des Protokolleintrags seq entsprechen.\n\n"
			. "The files are the unchanged originals; verzeichnis.csv lists them, pruefsummen.sha256 holds their SHA-256 checksums,\n"
			. "anker/ holds signed timestamps of the log chain and the public keys to verify them.\n";
	}
}
