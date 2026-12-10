<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Service;

use OCA\MailArchiv\Abholung\Zeitbudget;
use OCA\MailArchiv\Db\Zeile;
use OCA\MailArchiv\Import\ImportService;
use OCA\MailArchiv\Notification\Melder;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/** Hintergrund-Aufträge (Import). Einzel-Löschanträge liegen ebenfalls in ma_auftrag, laufen aber über LoeschService. */
class AuftragService {
	/** So oft darf ein Import mitten in einem Abschnitt hart abbrechen, dann gilt er als fehlgeschlagen. */
	public const MAX_ABBRUECHE = 3;

	public function __construct(
		private IDBConnection $db,
		private ImportService $import,
		private ProtokollService $protokoll,
		private Melder $melder,
		private ITimeFactory $zeit,
		private LoggerInterface $log,
	) {
	}

	/** @return list<array<string, mixed>> */
	public function liste(?string $von = null): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ma_auftrag')->where($qb->expr()->eq('art', $qb->createNamedParameter('import')))
			->orderBy('id', 'DESC')->setMaxResults(50);
		if ($von !== null) {
			$qb->andWhere($qb->expr()->eq('von', $qb->createNamedParameter($von)));
		}
		return array_map(function (array $z): array {
			$p = Zeile::json($z, 'parameter');
			return [
				'id' => Zeile::int($z, 'id'),
				'art' => Zeile::str($z, 'art'),
				'zustand' => Zeile::str($z, 'zustand'),
				'name' => is_string($p['name'] ?? null) ? $p['name'] : '',
				'postfach' => is_int($p['postfach'] ?? null) ? $p['postfach'] : 0,
				'fortschritt' => Zeile::int($z, 'fortschritt'),
				'gesamt' => Zeile::int($z, 'gesamt'),
				'ergebnis' => Zeile::json($z, 'ergebnis'),
				'fehler' => Zeile::strOderNull($z, 'fehler'),
				'von' => Zeile::str($z, 'von'),
				'erstellt' => Zeile::int($z, 'erstellt'),
				'fertig' => Zeile::intOderNull($z, 'fertig'),
			];
		}, Zeile::alle($qb->executeQuery()));
	}

	public function abbrechen(int $id, string $akteur): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->update('ma_auftrag')->set('zustand', $qb->createNamedParameter('abgebrochen'))
			->set('fertig', $qb->createNamedParameter($this->zeit->getTime(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('art', $qb->createNamedParameter('import')))
			->andWhere($qb->expr()->in('zustand', $qb->createNamedParameter(['wartet', 'laeuft'], IQueryBuilder::PARAM_STR_ARRAY)));
		$ok = $qb->executeStatement() === 1;
		if ($ok) {
			$this->protokoll->schreiben('import_abgebrochen', $akteur, null, ['auftrag' => $id]);
		}
		return $ok;
	}

	/** Offene Import-Aufträge abarbeiten (AuftragJob). */
	public function abarbeiten(Zeitbudget $budget): void {
		while (!$budget->abgelaufen()) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('*')->from('ma_auftrag')->where($qb->expr()->eq('art', $qb->createNamedParameter('import')))
				->andWhere($qb->expr()->in('zustand', $qb->createNamedParameter(['wartet', 'laeuft'], IQueryBuilder::PARAM_STR_ARRAY)))
				->orderBy('id')->setMaxResults(1);
			$a = Zeile::eine($qb->executeQuery());
			if ($a === null) {
				return;
			}
			$id = Zeile::int($a, 'id');
			// Ein Import, der PHP hart abbrechen lässt (kein Throwable), stünde sonst für immer vorn in der Schlange:
			// Versuch vor der Arbeit zählen, nach einem sauberen Abschnitt zurücksetzen, nach MAX_ABBRUECHE aufgeben
			if (Zeile::int($a, 'versuche') >= self::MAX_ABBRUECHE) {
				$this->zustand($id, 'fehler', 'abgebrochen');
				$this->protokoll->schreiben('import_fehler', 'system', null, ['auftrag' => $id, 'fehler' => 'abgebrochen']);
				continue;
			}
			$this->versuch($id, 1);
			$this->zustand($id, 'laeuft');
			try {
				$fertig = $this->import->weiter($a, $budget);
			} catch (\Throwable $e) {
				$code = $e instanceof \InvalidArgumentException ? $e->getMessage() : 'intern';
				$this->log->warning('mailarchiv: Import fehlgeschlagen', ['app' => 'mailarchiv', 'auftrag' => $id, 'klasse' => get_class($e), 'code' => $code]);
				$this->zustand($id, 'fehler', $code);
				$this->protokoll->schreiben('import_fehler', 'system', null, ['auftrag' => $id, 'fehler' => $code]);
				continue;
			}
			$this->versuch($id, 0);
			if (!$fertig) {
				return;
			}
			$z = $this->import->zaehler();
			$up = $this->db->getQueryBuilder();
			$up->update('ma_auftrag')->set('ergebnis', $up->createNamedParameter(json_encode($z)))
				->where($up->expr()->eq('id', $up->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
			$this->zustand($id, 'fertig');
			$this->protokoll->schreiben('import_fertig', Zeile::str($a, 'von'), null, ['auftrag' => $id] + $z);
			$this->melder->auftragFertig($id, 'import', Zeile::str($a, 'von'));
		}
	}

	/** @param int $wie 1 = hochzählen, 0 = zurücksetzen */
	private function versuch(int $id, int $wie): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update('ma_auftrag')
			->set('versuche', $wie === 0 ? $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT) : $qb->func()->add('versuche', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
	}

	private function zustand(int $id, string $zustand, ?string $fehler = null): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update('ma_auftrag')->set('zustand', $qb->createNamedParameter($zustand))->set('fehler', $qb->createNamedParameter($fehler));
		if (in_array($zustand, ['fertig', 'fehler'], true)) {
			$qb->set('fertig', $qb->createNamedParameter($this->zeit->getTime(), IQueryBuilder::PARAM_INT));
		}
		$qb->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
	}
}
