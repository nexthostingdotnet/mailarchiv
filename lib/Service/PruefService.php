<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Service;

use OCA\MailArchiv\Abholung\Zeitbudget;
use OCA\MailArchiv\AppInfo\Application;
use OCA\MailArchiv\Db\Zeile;
use OCA\MailArchiv\Notification\Melder;
use OCA\MailArchiv\Speicher\SpeicherVerwaltung;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IAppConfig;
use OCP\IDBConnection;

/**
 * Integritätsprüfung: Dateien (Prüfsumme neu rechnen, rollierend eine Datenmenge je Tag, älteste Prüfung zuerst),
 * Protokollkette (lückenlos, verkettet, jeder Hash stimmt) und Siegel (Kopf an seq_bis = gesiegelter Kopf).
 * Abweichungen landen im Protokoll und als Meldung an die Verwalter; eine Datei wird NIE automatisch „repariert“.
 */
class PruefService {
	public function __construct(
		private IDBConnection $db,
		private SpeicherVerwaltung $speicher,
		private ProtokollService $protokoll,
		private SiegelService $siegel,
		private Konfig $konfig,
		private Melder $melder,
		private IAppConfig $appConfig,
		private ITimeFactory $zeit,
		private LoeschService $loeschen,
	) {
	}

	/**
	 * @param bool $voll alle Dateien und die ganze Kette (occ mailarchiv:pruefen --voll, Knopf „Jetzt vollständig prüfen“)
	 * @return array{dateien: int, abweichungen: int, kette_ok: bool, kette_geprueft: int, siegel_abweichungen: list<string>, abgleich: array{ok: bool, angelegt: int, geloescht: int, aktiv: int, fehler_zahl: int, fehler: list<array{art: string, mail: int}>, fertig: bool, weiter: int}, fertig: bool}
	 */
	public function pruefen(bool $voll, Zeitbudget $budget, string $akteur): array {
		$abweichungen = 0;
		$dateien = 0;
		$menge = $voll ? PHP_INT_MAX : $this->konfig->pruefMengeTag();
		$bytes = 0;
		$fertig = true;
		$ab = 0;
		$jetzt = $this->zeit->getTime();
		while ($bytes < $menge) {
			if ($budget->abgelaufen()) {
				$fertig = false;
				break;
			}
			$qb = $this->db->getQueryBuilder();
			$qb->select('id', 'sha256', 'speicher', 'speicher_schluessel', 'groesse')->from('ma_mail')->where($qb->expr()->isNull('geloescht_am'));
			if ($voll) {
				$qb->andWhere($qb->expr()->gt('id', $qb->createNamedParameter($ab, IQueryBuilder::PARAM_INT)))->orderBy('id');
			} else {
				// rollierend: nie oder am längsten nicht geprüfte zuerst, heute geprüfte nicht noch einmal
				$qb->andWhere($qb->expr()->orX($qb->expr()->isNull('geprueft_am'), $qb->expr()->lt('geprueft_am', $qb->createNamedParameter($jetzt - 86400, IQueryBuilder::PARAM_INT))))
					->orderBy($qb->createFunction('COALESCE(' . $qb->getColumnName('geprueft_am') . ', 0)'))->addOrderBy('id');
			}
			$qb->setMaxResults(100);
			$zeilen = Zeile::alle($qb->executeQuery());
			if ($zeilen === []) {
				break;
			}
			foreach ($zeilen as $z) {
				$id = Zeile::int($z, 'id');
				$ab = $id;
				$sha = Zeile::str($z, 'sha256');
				$ist = '';
				try {
					$sp = $this->speicher->fuer(Zeile::str($z, 'speicher'));
					$schl = Zeile::str($z, 'speicher_schluessel');
					// schneller Vorcheck: fehlt die Datei oder stimmt die Größe nicht, gar nicht erst lesen
					if (!$sp->vorhanden($schl) || $sp->groesse($schl) !== Zeile::int($z, 'groesse')) {
						throw new \RuntimeException('fehlt');
					}
					$s = $sp->lesen($schl);
					$ctx = hash_init('sha256');
					hash_update_stream($ctx, $s);
					fclose($s);
					$ist = hash_final($ctx);
				} catch (\Throwable) {
					$ist = '';
				}
				if ($ist === '' || !hash_equals($sha, $ist)) {
					$abweichungen++;
					$this->protokoll->schreiben('pruefung_abweichung', $akteur, $sha, ['mail' => $id, 'fehlt' => $ist === '']);
				}
				$up = $this->db->getQueryBuilder();
				$up->update('ma_mail')->set('geprueft_am', $up->createNamedParameter($jetzt, IQueryBuilder::PARAM_INT))
					->where($up->expr()->eq('id', $up->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
				$dateien++;
				$bytes += Zeile::int($z, 'groesse');
				if ($bytes >= $menge || $budget->abgelaufen()) {
					break;
				}
			}
		}
		// Kette: jedes Mal ganz, rollierend mit Zeitbudget (Fortsetzung beim nächsten Lauf). Nur neue Einträge zu prüfen
		// reichte nicht: eine geänderte alte Zeile samt neu gerechnetem Hash fiele sonst nie auf (Sicherheit-3 Nr. 75).
		// Haben die Dateien das Budget aufgebraucht, bekommen Kette und Abgleich trotzdem eine kurze eigene Zeit.
		// Auch „vollständig“ läuft mit Zeitbudget (Nr. 78): vom Web-Knopf aus beginnt es bei 1, der Rest folgt im Job.
		if ($budget->abgelaufen()) {
			$budget = new Zeitbudget(30);
		}
		// Fortsetzungspunkte stehen im letzten signierten Prüf-Eintrag, nicht in der App-Konfiguration: wer dort den
		// Startpunkt vorsetzt, verhinderte sonst die volle Prüfung ohne Meldung (Sicherheit-4 Nr. 106)
		$stand = $this->stand($jetzt);
		$kette = $this->protokoll->pruefen($voll ? 1 : $stand['kette_ab'], null, $budget);
		if (!$kette['fertig']) {
			$fertig = false;
		}
		$siegel = $this->siegel->siegelPruefen();
		$abgleich = $this->abgleichen($voll ? 1 : $stand['abgleich_ab'], $budget);
		if (!$abgleich['fertig']) {
			$fertig = false;
		}
		$this->appConfig->setValueInt(Application::APP_ID, 'letzte_pruefung', $jetzt);
		$ok = $abweichungen === 0 && $kette['ok'] && $siegel === [] && $abgleich['ok'];
		$this->appConfig->setValueString(Application::APP_ID, 'letzte_pruefung_ergebnis', $ok ? 'ok' : 'abweichung');
		if (!$ok) {
			$this->melder->abweichung($abweichungen, !$kette['ok'], count($siegel), $abgleich['fehler_zahl']);
		}
		// Läuft die ganze Prüfung von Kette oder Abgleich länger als RUECKSTAND nicht mehr durch, erfahren es die Admins
		foreach (['kette' => $kette['fertig'], 'abgleich' => $abgleich['fertig']] as $was => $jetztFertig) {
			$am = $jetztFertig ? $jetzt : $stand[$was . '_ganz_am'];
			if ($jetzt - $am > self::RUECKSTAND) {
				$this->melder->rueckstand($was, intdiv($jetzt - $am, 86400));
			}
		}
		$this->protokoll->schreiben('pruefung', $akteur, null, [
			'voll' => $voll, 'dateien' => $dateien, 'abweichungen' => $abweichungen, 'kette_ok' => $kette['ok'],
			'kette_geprueft' => $kette['geprueft'], 'siegel_abweichungen' => count($siegel),
			'kette_fertig' => $kette['fertig'], 'kette_weiter' => $kette['fertig'] ? 1 : $kette['bis'] + 1,
			'abgleich_fertig' => $abgleich['fertig'], 'abgleich_weiter' => $abgleich['weiter'],
			'abgleich_ok' => $abgleich['ok'], 'abgleich_fehler' => $abgleich['fehler_zahl'], 'abgleich_beispiele' => array_slice($abgleich['fehler'], 0, 20),
			'mails_angelegt' => $abgleich['angelegt'], 'mails_geloescht' => $abgleich['geloescht'], 'mails_aktiv' => $abgleich['aktiv'],
		]);
		return ['dateien' => $dateien, 'abweichungen' => $abweichungen, 'kette_ok' => $kette['ok'], 'kette_geprueft' => $kette['geprueft'], 'siegel_abweichungen' => $siegel,
			'abgleich' => $abgleich, 'fertig' => $fertig];
	}

	/**
	 * Fortsetzungspunkte und Zeit des letzten vollständigen Durchlaufs (Kette, Abgleich) aus den jüngsten echten
	 * Prüf-Einträgen. Ohne vollständigen Durchlauf in diesen Einträgen zählt der Rückstand ab dem ältesten von ihnen.
	 *
	 * @return array{kette_ab: int, abgleich_ab: int, kette_ganz_am: int, abgleich_ganz_am: int}
	 */
	private function stand(int $jetzt): array {
		$unecht = null;
		$eintraege = $this->protokoll->letzteEchte('pruefung', 400, $unecht);
		return self::standAus($eintraege, $unecht, $jetzt);
	}

	/**
	 * Rein (für den Test). Stehen nach dem jüngsten echten Prüf-Eintrag unsignierte Prüf-Zeilen (Sicherheit-5 Nr. 123:
	 * gefälschte Zeilen sollen den Fortsetzungspunkt steuern), beginnt die Kettenprüfung nie hinter ihnen (sonst am
	 * echten Fortsetzungspunkt) und der Rückstand wird sofort gemeldet.
	 *
	 * @param list<array{seq: int, zeit: int, daten: array<array-key, mixed>}> $eintraege neueste zuerst
	 * @return array{kette_ab: int, abgleich_ab: int, kette_ganz_am: int, abgleich_ganz_am: int}
	 */
	public static function standAus(array $eintraege, ?int $unechtAb, int $jetzt): array {
		$aeltester = $eintraege === [] ? $jetzt : $eintraege[count($eintraege) - 1]['zeit'];
		$st = ['kette_ab' => 1, 'abgleich_ab' => 1, 'kette_ganz_am' => $aeltester, 'abgleich_ganz_am' => $aeltester];
		$d = $eintraege[0]['daten'] ?? [];
		foreach (['kette', 'abgleich'] as $was) {
			$w = $d[$was . '_weiter'] ?? null;
			$st[$was . '_ab'] = is_int($w) && $w > 0 ? $w : 1;
			foreach ($eintraege as $e) {
				if (($e['daten'][$was . '_fertig'] ?? null) === true) {
					$st[$was . '_ganz_am'] = $e['zeit'];
					break;
				}
			}
		}
		if ($unechtAb !== null) {
			$st['kette_ab'] = min($st['kette_ab'], $unechtAb);
			$st['kette_ganz_am'] = $st['abgleich_ganz_am'] = $jetzt - self::RUECKSTAND - 1;
		}
		return $st;
	}

	/** Größe eines Abgleich-Fensters (Mail-IDs); 41 Byte je ID im Speicher */
	public const FENSTER = 500_000;
	/** Nach so vielen Sekunden ohne vollständigen Durchlauf von Kette oder Abgleich gibt es eine Meldung */
	public const RUECKSTAND = 7 * 86400;

	/**
	 * Protokoll und Mail-Tabelle in beide Richtungen abgleichen (siehe Abgleich). Läuft bei jeder Prüfung ganz.
	 * Abweichungen werden einzeln nachgeprüft, damit eine gerade laufende Ablage oder Löschung nicht als Befund zählt.
	 *
	 * Seitenweise in Fenstern von FENSTER Mail-IDs ab $von; mit $budget wird nach einem Fenster abgebrochen, 'weiter'
	 * ist dann der Start des nächsten Laufs (steht im Prüf-Eintrag).
	 *
	 * @return array{ok: bool, angelegt: int, geloescht: int, aktiv: int, fehler_zahl: int, fehler: list<array{art: string, mail: int}>, fertig: bool, weiter: int}
	 */
	public function abgleichen(int $von = 1, ?Zeitbudget $budget = null): array {
		// Obergrenze: höchste Zeile oder höchste protokollierte Mail, sonst fiele das Löschen der neuesten Mails nicht auf
		$qb = $this->db->getQueryBuilder();
		$qb->selectAlias($qb->func()->max('id'), 'n')->from('ma_mail');
		$bis = max(Zeile::int(Zeile::eine($qb->executeQuery()) ?? [], 'n'), $this->protokoll->letzteMailId(Abgleich::ANLAGE));
		if ($von < 1 || $von > $bis) {
			$von = 1;
		}
		$summe = ['ok' => true, 'angelegt' => 0, 'geloescht' => 0, 'aktiv' => 0, 'fehler_zahl' => 0, 'fehler' => [], 'fertig' => true, 'weiter' => 1];
		while ($von <= $bis) {
			$ende = min($bis, $von + self::FENSTER - 1);
			$a = $this->fensterPruefen($von, $ende);
			$summe['ok'] = $summe['ok'] && $a['ok'];
			foreach (['angelegt', 'geloescht', 'aktiv', 'fehler_zahl'] as $k) {
				$summe[$k] += $a[$k];
			}
			$summe['fehler'] = array_slice(array_merge($summe['fehler'], $a['fehler']), 0, Abgleich::MAX_FEHLER);
			$von = $ende + 1;
			if ($von <= $bis && $budget !== null && $budget->abgelaufen()) {
				$summe['fertig'] = false;
				break;
			}
		}
		if (!$summe['fertig']) {
			$summe['weiter'] = $von;
		}
		return $summe;
	}

	/** @return array{ok: bool, angelegt: int, geloescht: int, aktiv: int, fehler_zahl: int, fehler: list<array{art: string, mail: int}>} */
	private function fensterPruefen(int $von, int $bis): array {
		$a = $this->abgleichLaufen($von, $bis, null);
		if ($a['ok']) {
			return $a;
		}
		// Abgebrochene Löschungen (Eintrag da, Grabstein fehlt) nachholen; die Nachprüfung sieht dann den neuen Stand
		$offen = array_values(array_unique(array_map(fn (array $f): int => $f['mail'],
			array_filter($a['fehler'], fn (array $f): bool => $f['art'] === 'loeschung_nicht_ausgefuehrt'))));
		if ($offen !== []) {
			$this->loeschen->nachholen($offen);
		}
		// Nachprüfen: ein zweiter Lauf; nur was in beiden Läufen abweicht, zählt
		$b = $this->abgleichLaufen($von, $bis, array_values(array_unique(array_map(fn (array $f): int => $f['mail'], $a['fehler']))));
		$bleibt = array_values(array_filter($a['fehler'], fn (array $f): bool => $f['art'] === 'zaehler' || in_array($f, $b['fehler'], true)));
		$zahl = $a['fehler_zahl'] > count($a['fehler']) ? $a['fehler_zahl'] : count($bleibt);
		return ['ok' => $zahl === 0] + ['angelegt' => $a['angelegt'], 'geloescht' => $a['geloescht'], 'aktiv' => $a['aktiv'], 'fehler_zahl' => $zahl, 'fehler' => $bleibt];
	}

	/**
	 * Prüfsummen der Mails, oder null, wenn eine Mail keine Zeile hat (dann ist ihr Bezug unbekannt).
	 *
	 * @param list<int> $ids
	 * @return list<string>|null
	 */
	private function shas(array $ids): ?array {
		if ($ids === [] || count($ids) > 1000) {
			return null;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('sha256')->from('ma_mail')->where($qb->expr()->in('id', $qb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)));
		$shas = array_map(fn (array $z): string => Zeile::str($z, 'sha256'), Zeile::alle($qb->executeQuery()));
		return count($shas) === count($ids) ? $shas : null;
	}

	/**
	 * @param list<int>|null $nur nur diese Mails (Nachprüfung)
	 * @return array{ok: bool, angelegt: int, geloescht: int, aktiv: int, fehler_zahl: int, fehler: list<array{art: string, mail: int}>}
	 */
	private function abgleichLaufen(int $von, int $bis, ?array $nur): array {
		// Erst das Protokoll, dann die Tabelle: jede protokollierte Mail hat ihre Zeile dann schon
		$a = new Abgleich($bis, $von);
		// Nachprüfung weniger Mails: nur deren Einträge über die Prüfsumme lesen statt des ganzen Protokolls
		// (Sicherheit-5, Rest von 78); fehlt einer Mail die Zeile, geht es nur über den ganzen Lauf
		$shas = $nur === null ? null : $this->shas($nur);
		if ($shas !== null) {
			foreach ($this->protokoll->zuBezuegen($shas) as $z) {
				$daten = Zeile::json($z, 'daten');
				if (in_array(Zeile::str($z, 'art'), Abgleich::ARTEN, true) && in_array($daten['mail'] ?? null, $nur ?? [], true)) {
					$a->eintrag(Zeile::str($z, 'art'), Zeile::strOderNull($z, 'bezug'), $daten);
				}
			}
		} else {
			$seq = 1;
			while (($zeilen = $this->protokoll->nachArten(Abgleich::ARTEN, $seq)) !== []) {
				foreach ($zeilen as $z) {
					$seq = Zeile::int($z, 'seq') + 1;
					$daten = Zeile::json($z, 'daten');
					$mail = $daten['mail'] ?? null;
					if ($nur === null || in_array($mail, $nur, true)) {
						$a->eintrag(Zeile::str($z, 'art'), Zeile::strOderNull($z, 'bezug'), $daten);
					}
				}
			}
		}
		$ab = $von - 1;
		while (true) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('id', 'sha256', 'frist_bis', 'geloescht_am')->from('ma_mail')
				->where($qb->expr()->gt('id', $qb->createNamedParameter($ab, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->lte('id', $qb->createNamedParameter($bis, IQueryBuilder::PARAM_INT)));
			if ($nur !== null) {
				$qb->andWhere($qb->expr()->in('id', $qb->createNamedParameter($nur === [] ? [0] : $nur, IQueryBuilder::PARAM_INT_ARRAY)));
			}
			$zeilen = Zeile::alle($qb->orderBy('id')->setMaxResults(2000)->executeQuery());
			if ($zeilen === []) {
				break;
			}
			foreach ($zeilen as $z) {
				$ab = Zeile::int($z, 'id');
				$a->zeile($ab, Zeile::str($z, 'sha256'), Zeile::intOderNull($z, 'frist_bis'), Zeile::intOderNull($z, 'geloescht_am') !== null);
			}
		}
		return $a->ergebnis();
	}
}
