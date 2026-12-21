<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Export;

use OCA\MailArchiv\Db\Zeile;
use OCA\MailArchiv\Service\Kette;
use OCA\MailArchiv\Service\ProtokollService;
use OCA\MailArchiv\Service\SiegelService;
use OCA\MailArchiv\Service\SucheService;
use OCA\MailArchiv\Service\Umfang;
use OCA\MailArchiv\Speicher\SpeicherVerwaltung;
use OCA\MailArchiv\Zeitstempel\ZeitstempelService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Export als ZIP:
 * - mails/JJJJ-MM/JJJJMMTT-hhmmss_<id>.eml – unveränderte Originale (gleiche SHA-256 wie im Archiv)
 * - index.csv – eine Zeile je Mail (ID, Datum, Absender, Empfänger, Betreff, Größe, SHA-256, Datei)
 * - pruefsummen.sha256 – prüfbar mit „sha256sum -c pruefsummen.sha256“
 * - LIESMICH.txt
 * Prüfungsexport (Plus „pruefexport“ bzw. Prüferzugang mit Export) zusätzlich:
 * - protokoll.csv – alle Protokolleinträge zu diesen Mails samt Kettenhashes
 * - pruefbericht.txt – Ergebnis der Kettenprüfung, Siegel, Umfang, Zeitpunkt
 * - zeitstempel/ – RFC-3161-Stempel der Tagessiegel (.tsr), Kopf-Hashes, Wurzeln, Anleitung für openssl ts -verify
 * Exportiert wird nur, was der Umfang des Aufrufers zulässt. Lesen und Export sind nie an Plus gebunden.
 */
class ExportService {
	public const MAX_WEB = 50000;

	public function __construct(
		private IDBConnection $db,
		private SucheService $suche,
		private SpeicherVerwaltung $speicher,
		private ProtokollService $protokoll,
		private SiegelService $siegel,
		private ITimeFactory $zeit,
		private ?ZeitstempelService $zeitstempel = null,
	) {
	}

	/**
	 * @param array<array-key, mixed> $filter
	 * @param callable(string): void $senke
	 * @return array{mails: int, bytes: int}
	 */
	public function export(Umfang $u, array $filter, bool $pruefung, callable $senke, int $max = PHP_INT_MAX): array {
		// Erst protokollieren, dann senden: bricht der Empfänger mitten im Download ab, steht der Export trotzdem im
		// Protokoll, mit Einsicht bzw. Prüferzugang und dem Hash über die Prüfsummen aller Mails im Umfang
		$vorab = $this->vorab($u, $filter, $max);
		$art = $pruefung ? 'pruefexport' : 'export';
		$zuordnung = ($u->einsichtId !== null ? ['einsicht' => $u->einsichtId] : []) + ($u->prueferId !== null ? ['pruefer' => $u->prueferId] : []);
		$this->protokoll->schreiben($art, $u->akteur(), null, ['mails' => $vorab['mails'], 'bytes' => $vorab['bytes'], 'pruefsummen_sha256' => $vorab['hash'],
			'filter' => array_map(fn (mixed $v): mixed => is_scalar($v) ? mb_substr((string)$v, 0, 200) : null, $filter)] + $zuordnung);
		$zip = new ZipSchreiber($senke);
		// herkunft „import“: aus einer Datei eingespielt, Absender und Datum sind nicht vom Mailserver bestätigt
		$csv = self::csvZeile(['id', 'datum_utc', 'absender', 'empfaenger', 'betreff', 'groesse', 'sha256', 'datei', 'herkunft', 'archiviert_utc']);
		$summen = '';
		$shas = [];
		$mails = 0;
		$bytes = 0;
		$ab = 0;
		$jetzt = $this->zeit->getTime();
		while ($mails < $max && ($ids = $this->suche->ids($u, $filter, $ab, 200)) !== []) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('*')->from('ma_mail')->where($qb->expr()->in('id', $qb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))
				->andWhere($qb->expr()->isNull('geloescht_am'))->orderBy('id');
			foreach (Zeile::alle($qb->executeQuery()) as $m) {
				$id = Zeile::int($m, 'id');
				$ab = max($ab, $id);
				if ($mails >= $max) {
					break;
				}
				$datum = Zeile::int($m, 'datum');
				$datei = 'mails/' . gmdate('Y-m', $datum) . '/' . gmdate('Ymd-His', $datum) . '_' . $id . '.eml';
				$sp = $this->speicher->fuer(Zeile::str($m, 'speicher'));
				$schluessel = Zeile::str($m, 'speicher_schluessel');
				$zip->datei($datei, fn () => $sp->lesen($schluessel), $datum);
				$sha = Zeile::str($m, 'sha256');
				$csv .= self::csvZeile([(string)$id, gmdate('Y-m-d\TH:i:s\Z', $datum), Zeile::str($m, 'absender'), Zeile::str($m, 'empfaenger_kurz'),
					Zeile::str($m, 'betreff'), (string)Zeile::int($m, 'groesse'), $sha, $datei,
					Zeile::strOderNull($m, 'quelle') === 'import' ? 'import' : 'abruf', gmdate('Y-m-d\TH:i:s\Z', Zeile::int($m, 'archiviert_am'))]);
				$summen .= $sha . '  ' . $datei . "\n";
				$shas[] = $sha;
				$mails++;
				$bytes += Zeile::int($m, 'groesse');
			}
			$ab = max($ab, max($ids));
		}
		$zip->text('index.csv', "\xEF\xBB\xBF" . $csv, $jetzt);
		$zip->text('pruefsummen.sha256', $summen, $jetzt);
		if ($pruefung) {
			$zip->text('protokoll.csv', "\xEF\xBB\xBF" . $this->protokollCsv($shas), $jetzt);
			$zip->text('pruefbericht.txt', $this->pruefbericht($u, $filter, $mails, $bytes), $jetzt);
			foreach ($this->zeitstempel?->exportDateien() ?? [] as $pfad => $inhalt) {
				$zip->text($pfad, $inhalt, $jetzt);
			}
		}
		$zip->text('LIESMICH.txt', self::liesmich($pruefung), $jetzt);
		$zip->abschliessen();
		$this->protokoll->schreiben($art . '_fertig', $u->akteur(), null, ['mails' => $mails, 'bytes' => $bytes, 'pruefsummen_sha256' => hash('sha256', $summen)] + $zuordnung);
		return ['mails' => $mails, 'bytes' => $bytes];
	}

	/**
	 * Umfang vorab zählen (nur Datenbank, keine Dateien) und die Prüfsummen hashen, in derselben Reihenfolge wie der Export.
	 *
	 * @param array<array-key, mixed> $filter
	 * @return array{mails: int, bytes: int, hash: string}
	 */
	private function vorab(Umfang $u, array $filter, int $max): array {
		$ctx = hash_init('sha256');
		$mails = 0;
		$bytes = 0;
		$ab = 0;
		while ($mails < $max && ($ids = $this->suche->ids($u, $filter, $ab, 500)) !== []) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('id', 'sha256', 'groesse')->from('ma_mail')->where($qb->expr()->in('id', $qb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))
				->andWhere($qb->expr()->isNull('geloescht_am'))->orderBy('id');
			foreach (Zeile::alle($qb->executeQuery()) as $m) {
				if ($mails >= $max) {
					break;
				}
				hash_update($ctx, Zeile::str($m, 'sha256') . "\n");
				$mails++;
				$bytes += Zeile::int($m, 'groesse');
			}
			$ab = max($ids);
		}
		return ['mails' => $mails, 'bytes' => $bytes, 'hash' => hash_final($ctx)];
	}

	/** @param list<string> $shas */
	private function protokollCsv(array $shas): string {
		$csv = self::csvZeile(['seq', 'zeit_utc', 'art', 'akteur', 'bezug', 'daten', 'vorher', 'hash']);
		foreach (array_chunk(array_values(array_unique($shas)), 500) as $teil) {
			foreach ($this->protokoll->zuBezuegen($teil) as $e) {
				$csv .= self::csvZeile([(string)Zeile::int($e, 'seq'), gmdate('Y-m-d\TH:i:s\Z', Zeile::int($e, 'zeit')), Zeile::str($e, 'art'), Zeile::str($e, 'akteur'),
					Zeile::str($e, 'bezug'), Zeile::str($e, 'daten'), Zeile::str($e, 'vorher'), Zeile::str($e, 'hash')]);
			}
		}
		return $csv;
	}

	/** @param array<array-key, mixed> $filter */
	private function pruefbericht(Umfang $u, array $filter, int $mails, int $bytes): string {
		$kette = $this->protokoll->pruefen(1);
		[$seq, $kopf] = $this->protokoll->kopf();
		$z = [];
		$z[] = 'Prüfbericht Mail-Archiv / Audit report mail archive';
		$z[] = '==================================================';
		$z[] = 'Erstellt (UTC): ' . gmdate('Y-m-d H:i:s', $this->zeit->getTime());
		$z[] = 'Erstellt von: ' . $u->akteur();
		$z[] = 'Mails im Export: ' . $mails . ' (' . $bytes . ' Bytes)';
		$z[] = 'Filter: ' . Kette::json($filter);
		$z[] = '';
		$z[] = 'Protokollkette';
		$z[] = '  Einträge geprüft: ' . $kette['geprueft'];
		$z[] = '  Ergebnis: ' . ($kette['ok'] ? 'lückenlos und unverändert' : 'ABWEICHUNG');
		foreach (array_slice($kette['fehler'], 0, 20) as $f) {
			$z[] = '    - seq ' . $f['seq'] . ': ' . $f['art'];
		}
		$z[] = '  Letzter Eintrag: ' . $seq;
		$z[] = '  Kettenkopf (SHA-256): ' . $kopf;
		$z[] = '';
		$z[] = 'Tagessiegel (letzte 30)';
		$abw = $this->siegel->siegelPruefen();
		foreach ($this->siegel->liste(30) as $s) {
			$z[] = '  ' . $s['tag'] . '  seq ' . $s['seq_bis'] . '  ' . $s['kopf_hash'] . (in_array($s['tag'], $abw, true) ? '  ABWEICHUNG' : '  ok')
				. ($s['anker'] !== null ? '  (extern verankert)' : '')
				. (is_array($s['zeitstempel'] ?? null) ? '  RFC 3161: ' . gmdate('Y-m-d H:i:s', (int)$s['zeitstempel']['zeit']) . ' UTC, ' . $s['zeitstempel']['stelle'] . ', Nr. ' . $s['zeitstempel']['serien'] : '');
		}
		$z[] = '';
		$z[] = 'Prüfung der Dateien: sha256sum -c pruefsummen.sha256';
		$z[] = 'Protokoll nachrechnen: hash = SHA-256(vorher \\n seq \\n zeit \\n art \\n akteur \\n bezug \\n daten), siehe LIESMICH.txt';
		return implode("\n", $z) . "\n";
	}

	private static function liesmich(bool $pruefung): string {
		$t = "Export aus dem Mail-Archiv\n\n"
			. "mails/              Originalnachrichten (.eml, RFC 5322), Byte für Byte wie archiviert\n"
			. "index.csv           Übersicht (UTF-8, Semikolon getrennt)\n"
			. "pruefsummen.sha256  SHA-256 je Datei; Prüfung: sha256sum -c pruefsummen.sha256\n";
		if ($pruefung) {
			$t .= "protokoll.csv       Protokolleinträge zu diesen Mails mit Kettenhashes\n"
				. "pruefbericht.txt    Ergebnis der Kettenprüfung und Tagessiegel\n"
				. "zeitstempel/        RFC-3161-Zeitstempel der Tagessiegel, unabhängig prüfbar mit openssl (siehe zeitstempel/LIESMICH.txt)\n\n"
				. "Jeder Protokolleintrag ist mit dem vorherigen verkettet:\n"
				. "hash = SHA-256(vorher + \"\\n\" + seq + \"\\n\" + zeit + \"\\n\" + art + \"\\n\" + akteur + \"\\n\" + bezug + \"\\n\" + daten)\n";
		}
		return $t . "\nThe .eml files are the unchanged originals; index.csv lists them, pruefsummen.sha256 holds their SHA-256 checksums.\n";
	}

	/** @param list<string> $werte */
	public static function csvZeile(array $werte): string {
		return implode(';', array_map(function (string $w): string {
			// Formel-Injektion in Tabellenprogrammen verhindern
			if ($w !== '' && in_array($w[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
				$w = "'" . $w;
			}
			return '"' . str_replace('"', '""', preg_replace('/[\r\n]+/', ' ', $w) ?? '') . '"';
		}, $werte)) . "\r\n";
	}
}
