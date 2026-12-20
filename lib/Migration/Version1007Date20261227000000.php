<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 0.8.0: Anmeldung mit Google oder Microsoft wird Plus („konto_anmeldung“).
 * - oauth_bestand: 1 = Postfach war vor dem Update schon mit Google- oder Microsoft-Anmeldung angelegt
 *   (Bestandsschutz, läuft ohne Plus weiter). Gesetzt nur hier beim Update, nie später.
 * - letzter_erfolg: Zeit der letzten erfolgreichen Abholung (letzter_lauf zählt auch Fehlversuche).
 *
 * @psalm-api
 */
class Version1007Date20261227000000 extends SimpleMigrationStep {
	public function __construct(
		private IDBConnection $db,
	) {
	}

	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		if (!$schema->hasTable('ma_postfach')) {
			return null;
		}
		$t = $schema->getTable('ma_postfach');
		$geaendert = false;
		if (!$t->hasColumn('oauth_bestand')) {
			$t->addColumn('oauth_bestand', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$geaendert = true;
		}
		if (!$t->hasColumn('letzter_erfolg')) {
			$t->addColumn('letzter_erfolg', Types::BIGINT, ['notnull' => false]);
			$geaendert = true;
		}
		return $geaendert ? $schema : null;
	}

	#[\Override]
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update('ma_postfach')
			->set('oauth_bestand', $qb->createNamedParameter(1, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT))
			->where($qb->expr()->in('auth_art', $qb->createNamedParameter(['ms_app', 'ms_nutzer', 'google_nutzer'], \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR_ARRAY)));
		$n = $qb->executeStatement();
		if ($n > 0) {
			$output->info('mailarchiv: ' . $n . ' Postfächer mit Google- oder Microsoft-Anmeldung behalten sie ohne Plus (Bestandsschutz).');
		}
		// Bisher bekannte erfolgreiche Läufe übernehmen: ohne Fehler war der letzte Lauf ein Erfolg
		$qb = $this->db->getQueryBuilder();
		$qb->update('ma_postfach')
			->set('letzter_erfolg', 'letzter_lauf')
			->where($qb->expr()->isNull('fehler_text'))
			->andWhere($qb->expr()->isNotNull('letzter_lauf'))
			->andWhere($qb->expr()->isNull('letzter_erfolg'));
		$qb->executeStatement();
	}
}
