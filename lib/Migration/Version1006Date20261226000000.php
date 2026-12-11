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
 * Dateiarchiv (0.6.0): abgelegte Dateien, Warteschlange der Zufuhr (Ordner, Ablaufregel), Datei-Anker vom Lizenzserver.
 * Jede Datei steht zusätzlich als signierter Eintrag „datei_archiviert“ in ma_protokoll; diese Tabellen sind nur der
 * schnelle Zugriff und werden gegen das Protokoll geprüft (DateiPruefung).
 *
 * @psalm-api
 */
class Version1006Date20261226000000 extends SimpleMigrationStep {
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		$geaendert = false;
		if (!$schema->hasTable('ma_datei')) {
			$t = $schema->createTable('ma_datei');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('sha256', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('groesse', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 255]);
			$t->addColumn('mime', Types::STRING, ['notnull' => true, 'length' => 127, 'default' => 'application/octet-stream']);
			$t->addColumn('art', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('quelle', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('herkunft', Types::STRING, ['notnull' => false, 'length' => 1000]);
			$t->addColumn('nc_datei', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('nutzer', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('archiviert_am', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('frist_bis', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('speicher', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('speicher_schluessel', Types::STRING, ['notnull' => true, 'length' => 128]);
			$t->addColumn('seq', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('suchtext', Types::TEXT, ['notnull' => false]);
			$t->addColumn('geprueft_am', Types::BIGINT, ['notnull' => false]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['sha256'], 'ma_datei_sha');
			$t->addIndex(['archiviert_am'], 'ma_datei_zeit');
			$t->addIndex(['art'], 'ma_datei_art');
			$geaendert = true;
		}
		if (!$schema->hasTable('ma_datei_auftrag')) {
			$t = $schema->createTable('ma_datei_auftrag');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('nc_datei', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('nutzer', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('quelle', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('art', Types::STRING, ['notnull' => false, 'length' => 16]);
			$t->addColumn('zeit', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('versuche', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['nc_datei'], 'ma_datei_auftrag_d');
			$geaendert = true;
		}
		if (!$schema->hasTable('ma_datei_anker')) {
			$t = $schema->createTable('ma_datei_anker');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->addColumn('tag', Types::STRING, ['notnull' => true, 'length' => 10]);
			$t->addColumn('seq', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('kopf_hash', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('dateien', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('bytes', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('zeit', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('beleg', Types::TEXT, ['notnull' => true]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['tag', 'seq'], 'ma_datei_anker_ts');
			$geaendert = true;
		}
		return $geaendert ? $schema : null;
	}
}
