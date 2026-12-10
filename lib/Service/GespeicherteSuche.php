<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Service;

use OCA\MailArchiv\Db\Zeile;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** Gespeicherte Suchen je Nutzer (Plus „anhang_volltext“ zum Anlegen; vorhandene bleiben nutzbar). */
class GespeicherteSuche {
	public const MAX = 50;

	public function __construct(
		private IDBConnection $db,
	) {
	}

	/** @return list<array{id: int, name: string, abfrage: array<array-key, mixed>}> */
	public function liste(string $uid): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ma_suche')->where($qb->expr()->eq('nutzer', $qb->createNamedParameter($uid)))->orderBy('name');
		return array_map(fn (array $z): array => ['id' => Zeile::int($z, 'id'), 'name' => Zeile::str($z, 'name'), 'abfrage' => Zeile::json($z, 'abfrage')],
			Zeile::alle($qb->executeQuery()));
	}

	/** @param array<array-key, mixed> $abfrage */
	public function speichern(string $uid, string $name, array $abfrage): int {
		$name = mb_substr(trim($name), 0, 128);
		if ($name === '' || count($this->liste($uid)) >= self::MAX) {
			throw new \InvalidArgumentException('eingabe');
		}
		$erlaubt = array_intersect_key($abfrage, array_flip(['q', 'postfach', 'ordner', 'richtung', 'von', 'bis', 'anhang', 'klasse', 'absender', 'empfaenger']));
		$qb = $this->db->getQueryBuilder();
		$qb->insert('ma_suche')->values([
			'nutzer' => $qb->createNamedParameter($uid),
			'name' => $qb->createNamedParameter($name),
			'abfrage' => $qb->createNamedParameter(json_encode($erlaubt, JSON_UNESCAPED_UNICODE)),
		])->executeStatement();
		return $qb->getLastInsertId();
	}

	public function loeschen(string $uid, int $id): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ma_suche')->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('nutzer', $qb->createNamedParameter($uid)))->executeStatement();
	}
}
