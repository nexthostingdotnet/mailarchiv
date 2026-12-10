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
 * Einsicht über Postfachgrenzen (Revision, Plus „revision“) mit Vier-Augen-Prinzip: Ein Revisor beantragt mit Grund
 * und Filter, eine zweite Person (Verwalter oder anderer Revisor) gibt frei. Höchstens 14 Tage, jedes Öffnen einer
 * Mail wird protokolliert (MailService). Laufende Freigaben enden bei Plus-Ende nicht vorzeitig (nur Neues gesperrt).
 */
class EinsichtService {
	public const MAX_TAGE = 14;

	public function __construct(
		private IDBConnection $db,
		private ZugriffService $zugriff,
		private ProtokollService $protokoll,
		private Melder $melder,
		private ITimeFactory $zeit,
	) {
	}

	/** @param array<array-key, mixed> $filter postfaecher, adressen, von, bis */
	public function beantragen(string $uid, string $grund, array $filter, int $tage): int {
		if (trim($grund) === '' || $tage < 1 || $tage > self::MAX_TAGE) {
			throw new \InvalidArgumentException('eingabe');
		}
		$sauber = HaltService::filterSauber($filter);
		unset($sauber['suche']);
		if ($sauber === []) {
			throw new \InvalidArgumentException('filter_leer');
		}
		$qb = $this->db->getQueryBuilder();
		$qb->insert('ma_einsicht')->values([
			'antragsteller' => $qb->createNamedParameter($uid),
			'grund' => $qb->createNamedParameter(mb_substr(trim($grund), 0, 2000)),
			'filter' => $qb->createNamedParameter(json_encode($sauber, JSON_UNESCAPED_UNICODE)),
			'tage' => $qb->createNamedParameter($tage, IQueryBuilder::PARAM_INT),
			'zustand' => $qb->createNamedParameter('beantragt'),
			'erstellt' => $qb->createNamedParameter($this->zeit->getTime(), IQueryBuilder::PARAM_INT),
		])->executeStatement();
		$id = $qb->getLastInsertId();
		$this->protokoll->schreiben('einsicht_beantragt', $uid, null, ['einsicht' => $id, 'tage' => $tage, 'filter' => $sauber]);
		$this->melder->einsichtAntrag($id, $uid);
		return $id;
	}

	public function entscheiden(int $id, bool $freigeben, string $akteur): void {
		$z = $this->zeile($id);
		if ($z === null || Zeile::str($z, 'zustand') !== 'beantragt') {
			throw new \InvalidArgumentException('unbekannt');
		}
		if (Zeile::str($z, 'antragsteller') === $akteur) {
			throw new \InvalidArgumentException('selbst');
		}
		// Freigabe: zweite Person, mindestens eine der beiden echter Admin (ein delegierter Verwalter kann sich nicht
		// über ein Zweitkonto in der Revisionsgruppe selbst freigeben)
		if ($freigeben) {
			$this->zugriff->zweitePerson(Zeile::str($z, 'antragsteller'), $akteur);
		}
		$qb = $this->db->getQueryBuilder();
		$qb->update('ma_einsicht')->set('zustand', $qb->createNamedParameter($freigeben ? 'frei' : 'abgelehnt'))
			->set('freigabe_von', $qb->createNamedParameter($akteur));
		if ($freigeben) {
			$qb->set('gueltig_bis', $qb->createNamedParameter($this->zeit->getTime() + Zeile::int($z, 'tage') * 86400, IQueryBuilder::PARAM_INT));
		}
		$qb->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
		$this->protokoll->schreiben($freigeben ? 'einsicht_frei' : 'einsicht_abgelehnt', $akteur, null, ['einsicht' => $id]);
	}

	public function beenden(int $id, string $akteur): void {
		$z = $this->zeile($id);
		if ($z === null || !in_array(Zeile::str($z, 'zustand'), ['beantragt', 'frei'], true)) {
			throw new \InvalidArgumentException('unbekannt');
		}
		if (Zeile::str($z, 'antragsteller') !== $akteur && !$this->zugriff->istVerwalter($akteur)) {
			throw new \InvalidArgumentException('recht');
		}
		$qb = $this->db->getQueryBuilder();
		$qb->update('ma_einsicht')->set('zustand', $qb->createNamedParameter('beendet'))
			->set('gueltig_bis', $qb->createNamedParameter($this->zeit->getTime(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
		$this->protokoll->schreiben('einsicht_beendet', $akteur, null, ['einsicht' => $id]);
	}

	/** @return array<string, mixed>|null */
	private function zeile(int $id): ?array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ma_einsicht')->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		return Zeile::eine($qb->executeQuery());
	}

	/** @return list<array<string, mixed>> eigene (Revisor) oder alle (null) */
	public function liste(?string $uid): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ma_einsicht')->orderBy('id', 'DESC')->setMaxResults(200);
		if ($uid !== null) {
			$qb->where($qb->expr()->eq('antragsteller', $qb->createNamedParameter($uid)));
		}
		$jetzt = $this->zeit->getTime();
		return array_map(function (array $z) use ($jetzt): array {
			$zustand = Zeile::str($z, 'zustand');
			if ($zustand === 'frei' && Zeile::int($z, 'gueltig_bis') <= $jetzt) {
				$zustand = 'abgelaufen';
			}
			return [
				'id' => Zeile::int($z, 'id'),
				'antragsteller' => Zeile::str($z, 'antragsteller'),
				'grund' => Zeile::str($z, 'grund'),
				'filter' => Zeile::json($z, 'filter'),
				'tage' => Zeile::int($z, 'tage'),
				'zustand' => $zustand,
				'freigabe_von' => Zeile::strOderNull($z, 'freigabe_von'),
				'erstellt' => Zeile::int($z, 'erstellt'),
				'gueltig_bis' => Zeile::intOderNull($z, 'gueltig_bis'),
			];
		}, Zeile::alle($qb->executeQuery()));
	}
}
