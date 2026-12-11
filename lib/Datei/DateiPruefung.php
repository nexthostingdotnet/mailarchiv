<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Datei;

use OCA\MailArchiv\Abholung\Zeitbudget;
use OCA\MailArchiv\AppInfo\Application;
use OCA\MailArchiv\Db\Zeile;
use OCA\MailArchiv\Notification\Melder;
use OCA\MailArchiv\Service\Konfig;
use OCA\MailArchiv\Service\ProtokollService;
use OCA\MailArchiv\Speicher\DateiSpeicher;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IAppConfig;
use OCP\IDBConnection;

/**
 * Integritätsprüfung des Dateiarchivs (täglich nach der Mail-Prüfung, und auf Knopfdruck):
 * 1. Dateien: Prüfsumme neu rechnen, rollierend (nie oder am längsten nicht geprüfte zuerst), Datenmenge wie bei Mails.
 * 2. Abgleich: Jede Zeile in ma_datei braucht ihren echten, signierten Eintrag „datei_archiviert“ (gleiche Prüfsumme,
 *    Größe, Art, Frist, Quelle, Name, MIME-Typ, Herkunft, Ablagezeit und ablegende Person) – und jeder solche Eintrag
 *    seine Zeile, außer die Datei wurde mit Freigabe gelöscht (signierter Eintrag „datei_geloescht“). Gelöschte, ergänzte oder geänderte Zeilen
 *    fallen so auf, auch wenn niemand eine Datei anfasst.
 * 3. Datei-Anker gegen die Kette (DateiAnker::pruefen).
 * Die Kette selbst prüft PruefService (eine Kette für Mails und Dateien). Nichts wird automatisch „repariert“.
 */
class DateiPruefung {
	public const ERGEBNIS = 'datei_pruefung';
	public const MAX_FEHLER = 50;
	/** Längste Dauer einer Runde über alle Dateien (Tage) */
	public const RUNDE_TAGE = 30;

	public function __construct(
		private IDBConnection $db,
		private DateiSpeicher $speicher,
		private DateiService $dateien,
		private DateiAnker $anker,
		private DateiLoeschen $loeschen,
		private ProtokollService $protokoll,
		private Konfig $konfig,
		private Melder $melder,
		private IAppConfig $appConfig,
		private ITimeFactory $zeit,
	) {
	}

	/**
	 * @return array{zeit: int, ok: bool, dateien: int, abweichungen: int, fehler: list<array{art: string, id: int}>, anker_fehler: list<array{art: string, seq: int}>, fertig: bool, voll: bool, bytes?: int, bestand_bytes?: int, runde_tage?: int}
	 */
	public function pruefen(bool $voll, Zeitbudget $budget, string $akteur): array {
		$jetzt = $this->zeit->getTime();
		$fehler = [];
		$abweichungen = 0;
		$dateien = 0;
		$fertig = true;
		$bytes = 0;
		// Tagesmenge: wie eingestellt, mindestens aber so viel, dass eine Runde über den ganzen Bestand höchstens 30 Tage dauert
		$bestand = $this->dateien->bestand()['bytes'];
		$menge = $voll ? PHP_INT_MAX : max($this->konfig->pruefMengeTag(), intdiv($bestand, self::RUNDE_TAGE) + 1);
		$ab = 0;
		while ($bytes < $menge) {
			if ($budget->abgelaufen()) {
				$fertig = false;
				break;
			}
			$qb = $this->db->getQueryBuilder();
			$qb->select('id', 'sha256', 'speicher_schluessel', 'groesse')->from('ma_datei');
			if ($voll) {
				$qb->where($qb->expr()->gt('id', $qb->createNamedParameter($ab, IQueryBuilder::PARAM_INT)))->orderBy('id');
			} else {
				$qb->where($qb->expr()->orX($qb->expr()->isNull('geprueft_am'), $qb->expr()->lt('geprueft_am', $qb->createNamedParameter($jetzt - 86400, IQueryBuilder::PARAM_INT))))
					->orderBy($qb->createFunction('COALESCE(' . $qb->getColumnName('geprueft_am') . ', 0)'))->addOrderBy('id');
			}
			$zeilen = Zeile::alle($qb->setMaxResults(100)->executeQuery());
			if ($zeilen === []) {
				break;
			}
			foreach ($zeilen as $z) {
				$id = Zeile::int($z, 'id');
				$ab = $id;
				$sha = Zeile::str($z, 'sha256');
				$ist = '';
				try {
					$schl = Zeile::str($z, 'speicher_schluessel');
					if ($this->speicher->vorhanden($schl) && $this->speicher->groesse($schl) === Zeile::int($z, 'groesse')) {
						$s = $this->speicher->lesen($schl);
						$ctx = hash_init('sha256');
						hash_update_stream($ctx, $s);
						fclose($s);
						$ist = hash_final($ctx);
					}
				} catch (\Throwable) {
					$ist = '';
				}
				if ($ist === '' || !hash_equals($sha, $ist)) {
					$abweichungen++;
					if (count($fehler) < self::MAX_FEHLER) {
						$fehler[] = ['art' => $ist === '' ? 'datei_fehlt' : 'pruefsumme', 'id' => $id];
					}
					$this->protokoll->schreiben('datei_abweichung', $akteur, $sha, ['datei' => $id, 'fehlt' => $ist === '']);
				}
				// Eine abweichende Datei bekommt geprueft_am = -1: Sie steht in jedem Lauf wieder ganz vorn (auch vor nie
				// geprüften) und hält das Ergebnis rot, bis sie wieder stimmt. Sonst stünde sie nach einem Tag als „keine
				// Abweichungen“ da und käme erst nach einer ganzen Runde wieder an die Reihe.
				$ok = $ist !== '' && hash_equals($sha, $ist);
				$up = $this->db->getQueryBuilder();
				$up->update('ma_datei')->set('geprueft_am', $up->createNamedParameter($ok ? $jetzt : -1, IQueryBuilder::PARAM_INT))
					->where($up->expr()->eq('id', $up->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
				$dateien++;
				$bytes += Zeile::int($z, 'groesse');
				if ($bytes >= $menge || $budget->abgelaufen()) {
					break;
				}
			}
		}
		$offen = $this->offeneAbweichungen();
		if ($offen > 0 && $abweichungen === 0) {
			$abweichungen += $offen;
			$fehler[] = ['art' => 'pruefsumme_offen', 'id' => $offen];
		}
		foreach ($this->abgleichen() as $f) {
			if (count($fehler) < self::MAX_FEHLER) {
				$fehler[] = $f;
			}
			$abweichungen++;
		}
		$ankerFehler = $this->anker->pruefen();
		$ok = $abweichungen === 0 && $ankerFehler === [];
		$erg = ['zeit' => $jetzt, 'ok' => $ok, 'dateien' => $dateien, 'abweichungen' => $abweichungen, 'fehler' => $fehler,
			'anker_fehler' => array_slice($ankerFehler, 0, self::MAX_FEHLER), 'fertig' => $fertig, 'voll' => $voll,
			'bytes' => $bytes, 'bestand_bytes' => $bestand, 'runde_tage' => $voll ? 0 : ($bestand <= 0 ? 0 : (int)ceil($bestand / max(1, $menge)))];
		$this->appConfig->setValueString(Application::APP_ID, self::ERGEBNIS, (string)json_encode($erg));
		$this->protokoll->schreiben('datei_pruefung', $akteur, null, ['voll' => $voll, 'dateien' => $dateien, 'abweichungen' => $abweichungen,
			'anker_fehler' => count($ankerFehler), 'fertig' => $fertig]);
		if (!$ok) {
			$this->melder->dateiAbweichung($abweichungen, count($ankerFehler));
		}
		return $erg;
	}

	/**
	 * Zeilen gegen echte Protokolleinträge, in beide Richtungen.
	 *
	 * @return list<array{art: string, id: int}>
	 */
	public function abgleichen(): array {
		$eintraege = [];
		$seq = 1;
		while (($zeilen = $this->protokoll->nachArten(['datei_archiviert'], $seq)) !== []) {
			foreach ($zeilen as $z) {
				$seq = Zeile::int($z, 'seq') + 1;
				$eintraege[Zeile::int($z, 'seq')] = $z;
			}
		}
		$fehler = [];
		$gedeckt = [];
		$ab = 0;
		while (true) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('id', 'sha256', 'groesse', 'art', 'quelle', 'frist_bis', 'name', 'seq', 'mime', 'herkunft', 'archiviert_am', 'nutzer')->from('ma_datei')
				->where($qb->expr()->gt('id', $qb->createNamedParameter($ab, IQueryBuilder::PARAM_INT)))->orderBy('id')->setMaxResults(2000);
			$zeilen = Zeile::alle($qb->executeQuery());
			if ($zeilen === []) {
				break;
			}
			foreach ($zeilen as $z) {
				$ab = Zeile::int($z, 'id');
				$s = Zeile::int($z, 'seq');
				$e = $eintraege[$s] ?? null;
				$voll = $e === null ? null : $this->dateien->eintrag($s);
				if ($voll === null || !$this->protokoll->echt($voll)) {
					$fehler[] = ['art' => 'ohne_eintrag', 'id' => $ab];
					continue;
				}
				$gedeckt[Zeile::str($z, 'sha256')] = true;
				if (!self::passt($z, (string)Zeile::strOderNull($voll, 'bezug'), Zeile::json($voll, 'daten'), Zeile::int($voll, 'zeit'), Zeile::str($voll, 'akteur'))) {
					$fehler[] = ['art' => 'geaendert', 'id' => $ab];
				}
			}
		}
		// Einträge ohne Zeile: Datei-Zeile gelöscht (zählen nur echte; mehrere Einträge derselben Prüfsumme sind zulässig).
		// Mit Freigabe gelöscht ist erlaubt: echter Eintrag „datei_geloescht“ für diese Prüfsumme nach der Ablage.
		$geloescht = $this->loeschen->geloeschtBis();
		foreach ($eintraege as $s => $z) {
			$bezug = (string)Zeile::strOderNull($z, 'bezug');
			if (!isset($gedeckt[$bezug]) && ($geloescht[$bezug] ?? 0) < $s) {
				$voll = $this->dateien->eintrag($s);
				if ($voll !== null && $this->protokoll->echt($voll)) {
					$fehler[] = ['art' => 'zeile_fehlt', 'id' => -$s];
					$gedeckt[$bezug] = true;
				}
			}
		}
		return $fehler;
	}

	/**
	 * Passt eine Zeile zu ihrem Eintrag? Rein (für Tests).
	 *
	 * Ablagezeit und Person kommen aus dem Eintrag selbst (Zeit höchstens eine Minute auseinander, die Zeile wird direkt
	 * nach dem Eintrag geschrieben). MIME-Typ und Herkunft stehen in Einträgen ab 0.6.0; fehlen sie, gilt nur der Rest.
	 *
	 * @param array<string, mixed> $z
	 * @param array<array-key, mixed> $d
	 */
	public static function passt(array $z, string $bezug, array $d, int $eintragZeit, string $akteur): bool {
		$herkunft = Zeile::strOderNull($z, 'herkunft');
		return hash_equals($bezug, Zeile::str($z, 'sha256'))
			&& abs(Zeile::int($z, 'archiviert_am') - $eintragZeit) <= 60
			&& Zeile::str($z, 'nutzer') === mb_substr($akteur, 0, 64)
			&& (!array_key_exists('mime', $d) || $d['mime'] === Zeile::str($z, 'mime'))
			&& (!array_key_exists('herkunft_sha256', $d) || $d['herkunft_sha256'] === ($herkunft === null ? null : hash('sha256', $herkunft)))
			&& ($d['groesse'] ?? null) === Zeile::int($z, 'groesse')
			&& ($d['art'] ?? null) === Zeile::str($z, 'art')
			&& ($d['quelle'] ?? null) === Zeile::str($z, 'quelle')
			&& ($d['frist_bis'] ?? null) === Zeile::intOderNull($z, 'frist_bis')
			&& ($d['name_sha256'] ?? null) === hash('sha256', Zeile::str($z, 'name'));
	}

	/** Dateien, deren letzte Prüfung abwich (geprueft_am = -1) */
	private function offeneAbweichungen(): int {
		$qb = $this->db->getQueryBuilder();
		$qb->selectAlias($qb->func()->count('id'), 'n')->from('ma_datei')->where($qb->expr()->eq('geprueft_am', $qb->createNamedParameter(-1, IQueryBuilder::PARAM_INT)));
		return Zeile::int(Zeile::eine($qb->executeQuery()) ?? [], 'n');
	}

	/** @return array<string, mixed>|null letztes Ergebnis */
	public function letztes(): ?array {
		$e = json_decode($this->appConfig->getValueString(Application::APP_ID, self::ERGEBNIS, ''), true);
		return is_array($e) ? $e : null;
	}
}
