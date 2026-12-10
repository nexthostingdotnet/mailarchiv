<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Service;

use OCA\MailArchiv\Db\Zeile;
use OCA\MailArchiv\Notification\Melder;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Legal Hold: Mails, die einem Filter entsprechen, werden vom Löschen ausgenommen (ma_mail.halt zählt die Holds).
 * Gilt für den Bestand beim Anlegen und für neu archivierte Mails (beim Ablegen und nach dem Indexieren), bis der Hold
 * aufgehoben wird. Anlegen ist Plus („halt“); bestehende Holds wirken immer weiter. Aufheben geht auch ohne Plus, aber
 * nur zu zweit: eine Person beantragt (mit Grund), eine zweite bestätigt (Vier-Augen-Regel wie bei der Einsicht).
 * Der Verwalter sieht nur die Trefferzahl, keine Inhalte.
 */
class HaltService {
	public const ANTRAG = 'halt_aufheben';

	public function __construct(
		private IDBConnection $db,
		private SucheService $suche,
		private ProtokollService $protokoll,
		private ITimeFactory $zeit,
		private ZugriffService $zugriff,
		private Melder $melder,
	) {
	}

	/** @return list<array<string, mixed>> */
	public function liste(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('h.*')->selectAlias($qb->createFunction('(SELECT COUNT(*) FROM *PREFIX*ma_halt_mail hm WHERE hm.halt_id = h.id)'), 'mails')
			->from('ma_halt', 'h')->orderBy('h.id', 'DESC');
		$antraege = $this->offeneAntraege();
		return array_map(fn (array $z): array => [
			'id' => Zeile::int($z, 'id'),
			'name' => Zeile::str($z, 'name'),
			'grund' => Zeile::str($z, 'grund'),
			'filter' => Zeile::json($z, 'filter'),
			'angelegt_von' => Zeile::str($z, 'angelegt_von'),
			'angelegt_am' => Zeile::int($z, 'angelegt_am'),
			'aufgehoben_von' => Zeile::strOderNull($z, 'aufgehoben_von'),
			'aufgehoben_am' => Zeile::intOderNull($z, 'aufgehoben_am'),
			'aufhebung_grund' => Zeile::strOderNull($z, 'aufhebung_grund'),
			'mails' => Zeile::int($z, 'mails'),
			'aufhebung' => $antraege[Zeile::int($z, 'id')] ?? null,
		], Zeile::alle($qb->executeQuery()));
	}

	/** @return array<int, array{antrag: int, von: string, grund: string, am: int}> Halt-ID → offener Antrag auf Aufhebung */
	private function offeneAntraege(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ma_auftrag')->where($qb->expr()->eq('art', $qb->createNamedParameter(self::ANTRAG)))
			->andWhere($qb->expr()->eq('zustand', $qb->createNamedParameter('beantragt')));
		$aus = [];
		foreach (Zeile::alle($qb->executeQuery()) as $a) {
			$p = Zeile::json($a, 'parameter');
			$h = $p['halt'] ?? null;
			if (is_int($h)) {
				$aus[$h] = ['antrag' => Zeile::int($a, 'id'), 'von' => Zeile::str($a, 'von'), 'grund' => is_string($p['grund'] ?? null) ? $p['grund'] : '', 'am' => Zeile::int($a, 'erstellt')];
			}
		}
		return $aus;
	}

	/** @param array<array-key, mixed> $filter */
	public static function umfang(array $filter): Umfang {
		return new Umfang(
			'system',
			ZugriffService::intListe($filter['postfaecher'] ?? null),
			[],
			isset($filter['von']) && is_numeric($filter['von']) ? (int)$filter['von'] : null,
			isset($filter['bis']) && is_numeric($filter['bis']) ? (int)$filter['bis'] : null,
			ZugriffService::strListe($filter['adressen'] ?? null),
			null,
			isset($filter['suche']) && is_string($filter['suche']) && trim($filter['suche']) !== '' ? mb_substr(trim($filter['suche']), 0, 200) : null,
			zeitWeit: true,
		);
	}

	/** @param array<array-key, mixed> $filter */
	public static function filterSauber(array $filter): array {
		$u = self::umfang($filter);
		return array_filter([
			'postfaecher' => $u->postfaecher,
			'von' => $u->von,
			'bis' => $u->bis,
			'adressen' => $u->adressen === [] ? null : $u->adressen,
			'suche' => $u->suche,
		], fn ($v): bool => $v !== null);
	}

	/**
	 * @param array<array-key, mixed> $filter
	 * @return array{id: int, mails: int}
	 */
	public function anlegen(string $name, string $grund, array $filter, string $akteur): array {
		$name = mb_substr(trim($name), 0, 128);
		if ($name === '' || trim($grund) === '') {
			throw new \InvalidArgumentException('name_grund');
		}
		$sauber = self::filterSauber($filter);
		if ($sauber === []) {
			throw new \InvalidArgumentException('filter_leer');
		}
		$qb = $this->db->getQueryBuilder();
		$qb->insert('ma_halt')->values([
			'name' => $qb->createNamedParameter($name),
			'grund' => $qb->createNamedParameter(mb_substr(trim($grund), 0, 2000)),
			'filter' => $qb->createNamedParameter(json_encode($sauber, JSON_UNESCAPED_UNICODE)),
			'angelegt_von' => $qb->createNamedParameter($akteur),
			'angelegt_am' => $qb->createNamedParameter($this->zeit->getTime(), IQueryBuilder::PARAM_INT),
		])->executeStatement();
		$id = $qb->getLastInsertId();
		$u = self::umfang($sauber);
		$mails = 0;
		$ab = 0;
		while (($ids = $this->suche->ids($u, [], $ab, 500)) !== []) {
			foreach ($ids as $m) {
				$mails += $this->zuordnen($id, $m);
				$ab = $m;
			}
		}
		// Fingerabdruck des Filters im signierten Eintrag: das Löschen prüft die Tabelle dagegen (Sicherheit-5 Nr. 110)
		$this->protokoll->schreiben('halt_angelegt', $akteur, null, ['halt' => $id, 'mails' => $mails, 'filter_sha' => self::filterSha($sauber)]);
		return ['id' => $id, 'mails' => $mails];
	}

	/**
	 * Trefferzahl vor dem Anlegen. Verrät, wie viele Mails ein Suchwort enthalten: deshalb protokolliert (mit Filter)
	 * und in der Route gedrosselt.
	 *
	 * @param array<array-key, mixed> $filter
	 */
	public function vorschau(array $filter, string $akteur): int {
		$sauber = self::filterSauber($filter);
		$n = $sauber === [] ? 0 : $this->suche->anzahl(self::umfang($sauber), []);
		$this->protokoll->schreiben('halt_vorschau', $akteur, null, ['filter' => $sauber, 'mails' => $n]);
		return $n;
	}

	/**
	 * Aufhebung beantragen (erste Person). Die Mails bleiben geschützt, bis eine zweite Person bestätigt.
	 *
	 * @return int ID des Antrags
	 */
	public function aufhebungBeantragen(int $id, string $grund, string $akteur): int {
		if (trim($grund) === '') {
			throw new \InvalidArgumentException('grund');
		}
		$h = $this->zeile($id);
		if ($h === null || Zeile::intOderNull($h, 'aufgehoben_am') !== null) {
			throw new \InvalidArgumentException('unbekannt');
		}
		if (isset($this->offeneAntraege()[$id])) {
			throw new \InvalidArgumentException('schon_beantragt');
		}
		$qb = $this->db->getQueryBuilder();
		$qb->insert('ma_auftrag')->values([
			'art' => $qb->createNamedParameter(self::ANTRAG),
			'zustand' => $qb->createNamedParameter('beantragt'),
			'parameter' => $qb->createNamedParameter(json_encode(['halt' => $id, 'grund' => mb_substr(trim($grund), 0, 2000)], JSON_UNESCAPED_UNICODE)),
			'von' => $qb->createNamedParameter($akteur),
			'erstellt' => $qb->createNamedParameter($this->zeit->getTime(), IQueryBuilder::PARAM_INT),
		])->executeStatement();
		$antrag = $qb->getLastInsertId();
		$this->protokoll->schreiben('halt_aufhebung_beantragt', $akteur, null, ['halt' => $id, 'antrag' => $antrag]);
		// Nur die Nummer: Meldungen gehen auch an delegierte Verwalter (Sicherheit-5 Nr. 123)
		$this->melder->haltAufhebung($antrag, '#' . $id, $akteur);
		return $antrag;
	}

	/**
	 * Über einen Antrag auf Aufhebung entscheiden. Bestätigen nur eine zweite Person (mindestens eine der beiden echter
	 * Admin); ablehnen bzw. zurückziehen darf auch die antragstellende Person.
	 */
	public function aufhebungEntscheiden(int $id, bool $freigeben, string $akteur): void {
		$antrag = $this->offeneAntraege()[$id] ?? throw new \InvalidArgumentException('unbekannt');
		if ($freigeben) {
			$this->zugriff->zweitePerson($antrag['von'], $akteur);
		}
		$qb = $this->db->getQueryBuilder();
		$qb->update('ma_auftrag')->set('zustand', $qb->createNamedParameter($freigeben ? 'frei' : 'abgelehnt'))
			->set('freigabe_von', $qb->createNamedParameter($akteur))
			->set('fertig', $qb->createNamedParameter($this->zeit->getTime(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($antrag['antrag'], IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('zustand', $qb->createNamedParameter('beantragt')));
		if ($qb->executeStatement() !== 1) {
			throw new \InvalidArgumentException('unbekannt');
		}
		$this->melder->zurueckziehen('halt_aufhebung', (string)$antrag['antrag']);
		if (!$freigeben) {
			$this->protokoll->schreiben('halt_aufhebung_abgelehnt', $akteur, null, ['halt' => $id, 'antrag' => $antrag['antrag']]);
			return;
		}
		$this->aufheben($id, $antrag['grund'], $akteur, $antrag['von']);
	}

	/** @return array<string, mixed>|null */
	private function zeile(int $id): ?array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ma_halt')->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		return Zeile::eine($qb->executeQuery());
	}

	private function aufheben(int $id, string $grund, string $akteur, string $beantragtVon): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update('ma_halt')
			->set('aufgehoben_von', $qb->createNamedParameter($akteur))
			->set('aufgehoben_am', $qb->createNamedParameter($this->zeit->getTime(), IQueryBuilder::PARAM_INT))
			->set('aufhebung_grund', $qb->createNamedParameter(mb_substr(trim($grund), 0, 2000)))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNull('aufgehoben_am'));
		if ($qb->executeStatement() !== 1) {
			throw new \InvalidArgumentException('unbekannt');
		}
		$n = 0;
		while (true) {
			$sel = $this->db->getQueryBuilder();
			$sel->select('mail_id')->from('ma_halt_mail')->where($sel->expr()->eq('halt_id', $sel->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->setMaxResults(500);
			$ids = array_map(fn (array $z): int => Zeile::int($z, 'mail_id'), Zeile::alle($sel->executeQuery()));
			if ($ids === []) {
				break;
			}
			$up = $this->db->getQueryBuilder();
			$up->update('ma_mail')->set('halt', $up->func()->subtract('halt', $up->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
				->where($up->expr()->in('id', $up->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))
				->andWhere($up->expr()->gt('halt', $up->createNamedParameter(0, IQueryBuilder::PARAM_INT)))->executeStatement();
			$del = $this->db->getQueryBuilder();
			$del->delete('ma_halt_mail')->where($del->expr()->eq('halt_id', $del->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
				->andWhere($del->expr()->in('mail_id', $del->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))->executeStatement();
			$n += count($ids);
		}
		$this->protokoll->schreiben('halt_aufgehoben', $akteur, null, ['halt' => $id, 'mails' => $n, 'beantragt_von' => $beantragtVon]);
	}

	/**
	 * Steht die Mail (jetzt) unter einem laufenden Hold? Prüft Zuordnung und Filter live, damit ein verpasster oder
	 * in der Datenbank entfernter Zähler das Löschen nicht freigibt.
	 */
	public function geschuetzt(int $mailId): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('h.id', 'h.filter')->from('ma_halt', 'h')->where($qb->expr()->isNull('h.aufgehoben_am'));
		$halte = Zeile::alle($qb->executeQuery());
		if ($halte === []) {
			return false;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('halt_id')->from('ma_halt_mail')->where($qb->expr()->eq('mail_id', $qb->createNamedParameter($mailId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->in('halt_id', $qb->createNamedParameter(array_map(fn (array $h): int => Zeile::int($h, 'id'), $halte), IQueryBuilder::PARAM_INT_ARRAY)));
		if (Zeile::eine($qb->executeQuery()) !== null) {
			return true;
		}
		foreach ($halte as $h) {
			if ($this->suche->darfMail(self::umfang(Zeile::json($h, 'filter')), $mailId)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Holds aus den signierten Einträgen gegen die Tabelle prüfen (Sicherheit-5 Nr. 110 b). Wer in der Datenbank einen
	 * Hold als aufgehoben markiert, die Zeile löscht oder ihren Filter ändert, fällt hier auf; das Löschen wird dann
	 * gesperrt. Ein Hold, den nur die Tabelle kennt, schützt zusätzlich und stört nicht.
	 *
	 * @return list<int> IDs der Holds, deren Tabellenzeile nicht zu den signierten Einträgen passt
	 */
	public function protokollAbweichungen(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'filter', 'aufgehoben_am')->from('ma_halt');
		return self::abweichungen($this->protokoll->echteNachArten(['halt_angelegt', 'halt_bestaetigt', 'halt_aufgehoben']), Zeile::alle($qb->executeQuery()));
	}

	/**
	 * Rein (für den Test des Angriffs): laufende Holds laut signierten Einträgen gegen die Tabellenzeilen.
	 *
	 * @param list<array{seq: int, art: string, daten: array<array-key, mixed>}> $eintraege echte Einträge, älteste zuerst
	 * @param list<array<string, mixed>> $zeilen ma_halt (id, filter, aufgehoben_am)
	 * @return list<int>
	 */
	public static function abweichungen(array $eintraege, array $zeilen): array {
		/** @var array<int, ?string> $laufend Halt-ID → Fingerabdruck des Filters (null: Eintrag aus älterer Version) */
		$laufend = [];
		foreach ($eintraege as $e) {
			$h = $e['daten']['halt'] ?? null;
			if (!is_int($h)) {
				continue;
			}
			if ($e['art'] === 'halt_aufgehoben') {
				unset($laufend[$h]);
			} else {
				$f = $e['daten']['filter_sha'] ?? null;
				$laufend[$h] = is_string($f) ? $f : ($laufend[$h] ?? null);
			}
		}
		$tabelle = [];
		foreach ($zeilen as $z) {
			$tabelle[Zeile::int($z, 'id')] = $z;
		}
		$aus = [];
		foreach ($laufend as $id => $sha) {
			$z = $tabelle[$id] ?? null;
			if ($z === null || Zeile::intOderNull($z, 'aufgehoben_am') !== null
				|| ($sha !== null && !hash_equals($sha, self::filterSha(Zeile::json($z, 'filter'))))) {
				$aus[] = $id;
			}
		}
		return $aus;
	}

	/**
	 * Einmalig bei der Migration: laufende Holds ohne Fingerabdruck im Protokoll bekommen einen Eintrag
	 * „halt_bestaetigt“ mit dem jetzigen Filter.
	 */
	public function bestandBestaetigen(): int {
		$mitSha = [];
		foreach ($this->protokoll->echteNachArten(['halt_angelegt', 'halt_bestaetigt']) as $e) {
			$h = $e['daten']['halt'] ?? null;
			if (is_int($h) && is_string($e['daten']['filter_sha'] ?? null)) {
				$mitSha[$h] = true;
			}
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'filter')->from('ma_halt')->where($qb->expr()->isNull('aufgehoben_am'));
		$n = 0;
		foreach (Zeile::alle($qb->executeQuery()) as $z) {
			$id = Zeile::int($z, 'id');
			if (!isset($mitSha[$id])) {
				$this->protokoll->schreiben('halt_bestaetigt', 'system', null, ['halt' => $id, 'filter_sha' => self::filterSha(Zeile::json($z, 'filter'))]);
				$n++;
			}
		}
		return $n;
	}

	/** @param array<array-key, mixed> $filter */
	public static function filterSha(array $filter): string {
		return hash('sha256', Kette::json($filter));
	}

	/** Läuft ein Hold, dessen Treffer vom Index abhängen (Suchwort, Adressen, Zeitraum)? */
	public function indexHoldAktiv(): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('filter')->from('ma_halt')->where($qb->expr()->isNull('aufgehoben_am'));
		foreach (Zeile::alle($qb->executeQuery()) as $h) {
			$u = self::umfang(Zeile::json($h, 'filter'));
			if ($u->suche !== null || $u->adressen !== [] || $u->von !== null || $u->bis !== null) {
				return true;
			}
		}
		return false;
	}

	/** Läuft ein Hold mit Volltext-Filter? Dessen Treffer stehen erst nach dem Indexieren fest. */
	public function volltextHoldAktiv(): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('filter')->from('ma_halt')->where($qb->expr()->isNull('aufgehoben_am'));
		foreach (Zeile::alle($qb->executeQuery()) as $h) {
			if (self::umfang(Zeile::json($h, 'filter'))->suche !== null) {
				return true;
			}
		}
		return false;
	}

	/** Neu indexierte Mail gegen alle laufenden Holds prüfen. */
	public function neueMail(int $mailId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'filter')->from('ma_halt')->where($qb->expr()->isNull('aufgehoben_am'));
		foreach (Zeile::alle($qb->executeQuery()) as $h) {
			if ($this->suche->darfMail(self::umfang(Zeile::json($h, 'filter')), $mailId)) {
				$this->zuordnen(Zeile::int($h, 'id'), $mailId);
			}
		}
	}

	private function zuordnen(int $haltId, int $mailId): int {
		$neu = $this->db->insertIgnoreConflict('ma_halt_mail', ['halt_id' => $haltId, 'mail_id' => $mailId]);
		if ($neu > 0) {
			$qb = $this->db->getQueryBuilder();
			$qb->update('ma_mail')->set('halt', $qb->func()->add('halt', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
				->where($qb->expr()->eq('id', $qb->createNamedParameter($mailId, IQueryBuilder::PARAM_INT)))->executeStatement();
			return 1;
		}
		return 0;
	}
}
