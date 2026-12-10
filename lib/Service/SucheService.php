<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Service;

use OCA\MailArchiv\Db\Zeile;
use OCA\MailArchiv\Index\Wortbildner;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Suche im eigenen Index (ma_wort/ma_treffer) und in den Kopfdaten. JEDE Abfrage – Liste, Zählung, Einzelabruf –
 * wird hier auf den Umfang (ZugriffService) eingeschränkt; Controller bauen keine eigenen Abfragen auf ma_mail.
 */
class SucheService {
	public function __construct(
		private IDBConnection $db,
		private ProtokollService $protokoll,
	) {
	}

	/**
	 * @param array<array-key, mixed> $filter q, postfach, ordner, von, bis, absender, empfaenger, anhang, richtung, klasse, halt
	 * @return array{treffer: list<array<string, mixed>>, gesamt: int, weiter: bool}
	 */
	public function suchen(Umfang $u, array $filter, int $offset = 0, int $limit = 50, bool $zaehlen = true): array {
		$limit = max(1, min(200, $limit));
		// Trefferlisten zeigen Betreff und Absender: unter Einsicht und Prüferzugang wird jede Suche protokolliert
		if ($u->einsichtId !== null || $u->prueferId !== null) {
			$this->protokoll->schreiben($u->prueferId !== null ? 'pruefer_suche' : 'einsicht_suche', $u->akteur(), null,
				['filter' => array_map(fn (mixed $v): mixed => is_scalar($v) ? mb_substr((string)$v, 0, 200) : null, $filter), 'offset' => $offset]
				+ ($u->einsichtId !== null ? ['einsicht' => $u->einsichtId] : ['pruefer' => $u->prueferId]));
		}
		$qb = $this->db->getQueryBuilder();
		if (!$this->bedingungen($qb, $u, $filter)) {
			return ['treffer' => [], 'gesamt' => 0, 'weiter' => false];
		}
		$gesamt = 0;
		if ($zaehlen) {
			$zq = clone $qb;
			$zq->select($zq->func()->count('m.id', 'anzahl'))->from('ma_mail', 'm');
			$z = Zeile::eine($zq->executeQuery());
			$gesamt = $z === null ? 0 : Zeile::int($z, 'anzahl');
		}
		$qb->select('m.id', 'm.datum', 'm.absender', 'm.absender_name', 'm.betreff', 'm.empfaenger_kurz', 'm.anhaenge', 'm.groesse', 'm.halt', 'm.frist_bis', 'm.journal', 'm.archiviert_am')
			->from('ma_mail', 'm')
			->orderBy('m.datum', 'DESC')->addOrderBy('m.id', 'DESC')
			->setFirstResult(max(0, $offset))->setMaxResults($limit + 1);
		$zeilen = Zeile::alle($qb->executeQuery());
		$weiter = count($zeilen) > $limit;
		$treffer = [];
		foreach (array_slice($zeilen, 0, $limit) as $z) {
			$treffer[] = [
				'id' => Zeile::int($z, 'id'),
				'datum' => Zeile::int($z, 'datum'),
				'absender' => Zeile::str($z, 'absender'),
				'absender_name' => Zeile::str($z, 'absender_name'),
				'betreff' => Zeile::str($z, 'betreff'),
				'empfaenger' => Zeile::str($z, 'empfaenger_kurz'),
				'anhaenge' => Zeile::int($z, 'anhaenge'),
				'groesse' => Zeile::int($z, 'groesse'),
				'halt' => Zeile::int($z, 'halt') > 0,
				'frist_bis' => Zeile::intOderNull($z, 'frist_bis'),
				'journal' => Zeile::int($z, 'journal') === 1,
			];
		}
		return ['treffer' => $treffer, 'gesamt' => $zaehlen ? $gesamt : count($treffer), 'weiter' => $weiter];
	}

	/** Darf der Umfang diese Mail sehen? (gelöschte Mails: nie) */
	public function darfMail(Umfang $u, int $mailId): bool {
		$qb = $this->db->getQueryBuilder();
		if (!$this->bedingungen($qb, $u, ['mail' => $mailId])) {
			return false;
		}
		$qb->select('m.id')->from('ma_mail', 'm')->setMaxResults(1);
		return Zeile::eine($qb->executeQuery()) !== null;
	}

	/**
	 * Alle Mail-IDs des Umfangs mit Filter (für Export, Legal Hold, Löschliste). Seitenweise über die ID.
	 *
	 * @param array<array-key, mixed> $filter
	 * @return list<int>
	 */
	public function ids(Umfang $u, array $filter, int $abId = 0, int $limit = 500): array {
		$qb = $this->db->getQueryBuilder();
		if (!$this->bedingungen($qb, $u, $filter)) {
			return [];
		}
		$qb->select('m.id')->from('ma_mail', 'm')
			->andWhere($qb->expr()->gt('m.id', $qb->createNamedParameter($abId, IQueryBuilder::PARAM_INT)))
			->orderBy('m.id', 'ASC')->setMaxResults($limit);
		return array_map(fn (array $z): int => Zeile::int($z, 'id'), Zeile::alle($qb->executeQuery()));
	}

	public function anzahl(Umfang $u, array $filter): int {
		$qb = $this->db->getQueryBuilder();
		if (!$this->bedingungen($qb, $u, $filter)) {
			return 0;
		}
		$qb->select($qb->func()->count('m.id', 'anzahl'))->from('ma_mail', 'm');
		$z = Zeile::eine($qb->executeQuery());
		return $z === null ? 0 : Zeile::int($z, 'anzahl');
	}

	/**
	 * Baut alle WHERE-Bedingungen auf m (ma_mail). false = sicher leer (kein Recht oder ein Suchwort gibt es nicht).
	 *
	 * @param array<array-key, mixed> $f
	 */
	private function bedingungen(IQueryBuilder $qb, Umfang $u, array $f): bool {
		$e = $qb->expr();
		$qb->where($e->isNull('m.geloescht_am'));

		// --- Umfang (Rechte) ---
		$oder = [];
		if ($u->postfaecher === null) {
			$oder[] = $e->eq($qb->createNamedParameter(1, IQueryBuilder::PARAM_INT), $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT));
		} elseif ($u->postfaecher !== []) {
			$oder[] = $e->in('m.id', $qb->createFunction('(SELECT v1.mail_id FROM *PREFIX*ma_vorkommen v1 WHERE v1.postfach_id IN ('
				. $qb->createNamedParameter($u->postfaecher, IQueryBuilder::PARAM_INT_ARRAY) . '))'));
		}
		if ($u->journalAdressen !== []) {
			$oder[] = $e->andX(
				$e->eq('m.journal', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)),
				$e->in('m.id', $qb->createFunction('(SELECT a1.mail_id FROM *PREFIX*ma_adresse a1 WHERE a1.adresse IN ('
					. $qb->createNamedParameter($u->journalAdressen, IQueryBuilder::PARAM_STR_ARRAY) . '))')),
			);
		}
		if ($oder === []) {
			return false;
		}
		$qb->andWhere($e->orX(...$oder));
		if ($u->von !== null || $u->bis !== null) {
			// Legal Hold: Zeitraum weit fassen. Das Date-Feld setzt der Absender; eine Mail mit gefälschtem Datum fiele
			// sonst aus dem Hold. Treffer, wenn Date, Server-Eingang oder Archivierung im Zeitraum liegt (Sicherheit-3 Nr. 10).
			$spalten = $u->zeitWeit ? ['m.datum', 'm.eingang', 'm.archiviert_am'] : ['m.datum'];
			$oderZeit = [];
			foreach ($spalten as $sp) {
				$und = [];
				if ($u->von !== null) {
					$und[] = $e->gte($sp, $qb->createNamedParameter($u->von, IQueryBuilder::PARAM_INT));
				}
				if ($u->bis !== null) {
					$und[] = $e->lte($sp, $qb->createNamedParameter($u->bis, IQueryBuilder::PARAM_INT));
				}
				$oderZeit[] = $e->andX(...$und);
			}
			$qb->andWhere($e->orX(...$oderZeit));
		}
		if ($u->adressen !== []) {
			$qb->andWhere($e->in('m.id', $qb->createFunction('(SELECT a2.mail_id FROM *PREFIX*ma_adresse a2 WHERE a2.adresse IN ('
				. $qb->createNamedParameter($u->adressen, IQueryBuilder::PARAM_STR_ARRAY) . '))')));
		}
		if ($u->klassen !== null) {
			if ($u->klassen === []) {
				return false;
			}
			$qb->andWhere($e->in('m.klasse_id', $qb->createNamedParameter($u->klassen, IQueryBuilder::PARAM_INT_ARRAY)));
		}
		if ($u->ausnahmen !== []) {
			$qb->andWhere($e->notIn('m.id', $qb->createNamedParameter($u->ausnahmen, IQueryBuilder::PARAM_INT_ARRAY)));
		}
		if ($u->suche !== null && trim($u->suche) !== '' && !$this->text($qb, $u->suche, 't')) {
			return false;
		}

		// --- Filter der Anfrage ---
		if (isset($f['mail']) && is_numeric($f['mail'])) {
			$qb->andWhere($e->eq('m.id', $qb->createNamedParameter((int)$f['mail'], IQueryBuilder::PARAM_INT)));
		}
		if (isset($f['postfach']) && is_numeric($f['postfach']) && (int)$f['postfach'] > 0) {
			$qb->andWhere($e->in('m.id', $qb->createFunction('(SELECT v2.mail_id FROM *PREFIX*ma_vorkommen v2 WHERE v2.postfach_id = '
				. $qb->createNamedParameter((int)$f['postfach'], IQueryBuilder::PARAM_INT) . ')')));
		}
		if (isset($f['ordner']) && is_numeric($f['ordner']) && (int)$f['ordner'] > 0) {
			$qb->andWhere($e->in('m.id', $qb->createFunction('(SELECT v3.mail_id FROM *PREFIX*ma_vorkommen v3 WHERE v3.ordner_id = '
				. $qb->createNamedParameter((int)$f['ordner'], IQueryBuilder::PARAM_INT) . ')')));
		}
		if (isset($f['richtung']) && in_array($f['richtung'], ['ein', 'aus'], true)) {
			$qb->andWhere($e->in('m.id', $qb->createFunction('(SELECT v4.mail_id FROM *PREFIX*ma_vorkommen v4 WHERE v4.richtung = '
				. $qb->createNamedParameter($f['richtung']) . ')')));
		}
		if (isset($f['von']) && is_numeric($f['von'])) {
			$qb->andWhere($e->gte('m.datum', $qb->createNamedParameter((int)$f['von'], IQueryBuilder::PARAM_INT)));
		}
		if (isset($f['bis']) && is_numeric($f['bis'])) {
			$qb->andWhere($e->lte('m.datum', $qb->createNamedParameter((int)$f['bis'], IQueryBuilder::PARAM_INT)));
		}
		if (isset($f['anhang']) && ($f['anhang'] === true || $f['anhang'] === '1' || $f['anhang'] === 1)) {
			$qb->andWhere($e->gt('m.anhaenge', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
		}
		if (isset($f['klasse']) && is_numeric($f['klasse']) && (int)$f['klasse'] > 0) {
			$qb->andWhere($e->eq('m.klasse_id', $qb->createNamedParameter((int)$f['klasse'], IQueryBuilder::PARAM_INT)));
		}
		if (isset($f['halt']) && ($f['halt'] === true || $f['halt'] === '1')) {
			$qb->andWhere($e->gt('m.halt', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
		}
		foreach (['absender' => ['von'], 'empfaenger' => ['an', 'cc', 'bcc', 'umschlag']] as $feld => $arten) {
			if (isset($f[$feld]) && is_string($f[$feld]) && trim($f[$feld]) !== '') {
				$muster = '%' . $this->db->escapeLikeParameter(mb_strtolower(trim(mb_substr($f[$feld], 0, 200)))) . '%';
				$alias = 'a' . $feld;
				$qb->andWhere($e->in('m.id', $qb->createFunction('(SELECT ' . $alias . '.mail_id FROM *PREFIX*ma_adresse ' . $alias . ' WHERE '
					. $alias . '.art IN (' . $qb->createNamedParameter($arten, IQueryBuilder::PARAM_STR_ARRAY) . ') AND '
					. $alias . '.adresse LIKE ' . $qb->createNamedParameter($muster) . ')')));
			}
		}
		if (isset($f['frist_faellig']) && is_numeric($f['frist_faellig'])) {
			$qb->andWhere($e->isNotNull('m.frist_bis'));
			$qb->andWhere($e->lt('m.frist_bis', $qb->createNamedParameter((int)$f['frist_faellig'], IQueryBuilder::PARAM_INT)));
			$qb->andWhere($e->eq('m.halt', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
		}
		if (isset($f['q']) && is_string($f['q']) && trim($f['q']) !== '') {
			if (!$this->text($qb, $f['q'], 'q')) {
				return false;
			}
		}
		return true;
	}

	/** Volltext: jedes Wort muss vorkommen (Betreff, Text, Anhang, Anhangname), Wortanfänge mit *. */
	private function text(IQueryBuilder $qb, string $anfrage, string $praefix): bool {
		$e = $qb->expr();
		$a = Wortbildner::anfrage($anfrage);
		if ($a['woerter'] === [] && $a['anfaenge'] === []) {
			// nur Stoppwörter oder Satzzeichen: als Betreff-Teilstring suchen
			$muster = '%' . $this->db->escapeLikeParameter(mb_substr(trim($anfrage), 0, 100)) . '%';
			$qb->andWhere($e->iLike('m.betreff', $qb->createNamedParameter($muster)));
			return true;
		}
		$ids = $this->wortIds($a['woerter']);
		$nr = 0;
		foreach ($a['woerter'] as $w) {
			if (!isset($ids[$w])) {
				return false;
			}
			$nr++;
			$al = $praefix . 'w' . $nr;
			$qb->andWhere($e->in('m.id', $qb->createFunction('(SELECT ' . $al . '.mail_id FROM *PREFIX*ma_treffer ' . $al . ' WHERE ' . $al . '.wort_id = '
				. $qb->createNamedParameter($ids[$w], IQueryBuilder::PARAM_INT) . ')')));
		}
		foreach ($a['anfaenge'] as $w) {
			$nr++;
			$al = $praefix . 'p' . $nr;
			$muster = $this->db->escapeLikeParameter($w) . '%';
			$qb->andWhere($e->in('m.id', $qb->createFunction('(SELECT ' . $al . '.mail_id FROM *PREFIX*ma_treffer ' . $al . ' WHERE ' . $al . '.wort_id IN '
				. '(SELECT ' . $al . 'x.id FROM *PREFIX*ma_wort ' . $al . 'x WHERE ' . $al . 'x.wort LIKE ' . $qb->createNamedParameter($muster) . '))')));
		}
		return true;
	}

	/**
	 * @param list<string> $woerter
	 * @return array<string, int>
	 */
	public function wortIds(array $woerter): array {
		if ($woerter === []) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'wort')->from('ma_wort')->where($qb->expr()->in('wort', $qb->createNamedParameter($woerter, IQueryBuilder::PARAM_STR_ARRAY)));
		$aus = [];
		foreach (Zeile::alle($qb->executeQuery()) as $z) {
			$aus[Zeile::str($z, 'wort')] = Zeile::int($z, 'id');
		}
		return $aus;
	}
}
