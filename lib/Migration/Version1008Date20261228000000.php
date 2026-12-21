<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * 0.9.0: RFC-3161-Zeitstempel je Tagessiegel (Plus „zeitstempel“).
 * - token: vollständige Antwort der Stelle (.tsr, DER) als base64
 * - wurzel: Wurzelzertifikat (PEM), gegen das beim Abruf geprüft wurde (für Nachprüfung und Export)
 * - zeit, serien, aussteller: aus dem geprüften Stempel (genTime, Seriennummer, Name der Stelle)
 *
 * @psalm-api
 */
class Version1008Date20261228000000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		if ($schema->hasTable('ma_zeitstempel')) {
			return null;
		}
		$t = $schema->createTable('ma_zeitstempel');
		$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
		$t->addColumn('tag', Types::STRING, ['notnull' => true, 'length' => 10]);
		$t->addColumn('seq_bis', Types::BIGINT, ['notnull' => true]);
		$t->addColumn('kopf_hash', Types::STRING, ['notnull' => true, 'length' => 64]);
		$t->addColumn('stelle', Types::STRING, ['notnull' => true, 'length' => 255]);
		$t->addColumn('token', Types::TEXT, ['notnull' => true]);
		$t->addColumn('wurzel', Types::TEXT, ['notnull' => true]);
		$t->addColumn('zeit', Types::BIGINT, ['notnull' => true]);
		$t->addColumn('serien', Types::STRING, ['notnull' => true, 'length' => 64]);
		$t->addColumn('aussteller', Types::STRING, ['notnull' => true, 'length' => 128, 'default' => '']);
		$t->addColumn('abgerufen', Types::BIGINT, ['notnull' => true]);
		$t->setPrimaryKey(['id']);
		$t->addUniqueIndex(['tag'], 'ma_zs_tag');
		return $schema;
	}
}
