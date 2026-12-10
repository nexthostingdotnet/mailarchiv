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
 * Phase 2: Journal-Zuordnung, Aufbewahrungsklassen und Regeln, Legal Hold, Prüferzugang, Einsicht, gespeicherte Suchen.
 *
 * @psalm-api
 */
class Version1001Date20261216000000 extends SimpleMigrationStep {
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();

		if (!$schema->hasTable('ma_kennung')) {
			$t = $schema->createTable('ma_kennung');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('nutzer', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('adresse', Types::STRING, ['notnull' => true, 'length' => 255]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['adresse'], 'ma_ke_adresse');
			$t->addIndex(['nutzer'], 'ma_ke_nutzer');
		}

		if (!$schema->hasTable('ma_klasse')) {
			$t = $schema->createTable('ma_klasse');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 128]);
			$t->addColumn('monate', Types::INTEGER, ['notnull' => true]);
			$t->addColumn('beginn', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'jahresende']);
			$t->addColumn('system', Types::STRING, ['notnull' => false, 'length' => 32]);
			$t->addColumn('aktiv', Types::SMALLINT, ['notnull' => true, 'default' => 1]);
			$t->setPrimaryKey(['id']);
		}

		if (!$schema->hasTable('ma_regel')) {
			$t = $schema->createTable('ma_regel');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('rang', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$t->addColumn('feld', Types::STRING, ['notnull' => true, 'length' => 32]);
			$t->addColumn('wert', Types::STRING, ['notnull' => true, 'length' => 255]);
			$t->addColumn('aktion', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('klasse_id', Types::BIGINT, ['notnull' => false]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['rang'], 'ma_rg_rang');
		}

		if (!$schema->hasTable('ma_halt')) {
			$t = $schema->createTable('ma_halt');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 128]);
			$t->addColumn('grund', Types::TEXT, ['notnull' => false]);
			$t->addColumn('filter', Types::TEXT, ['notnull' => false]);
			$t->addColumn('angelegt_von', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('angelegt_am', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('aufgehoben_von', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('aufgehoben_am', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('aufhebung_grund', Types::TEXT, ['notnull' => false]);
			$t->setPrimaryKey(['id']);
		}

		if (!$schema->hasTable('ma_halt_mail')) {
			$t = $schema->createTable('ma_halt_mail');
			$t->addColumn('halt_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('mail_id', Types::BIGINT, ['notnull' => true]);
			$t->setPrimaryKey(['halt_id', 'mail_id']);
			$t->addIndex(['mail_id'], 'ma_hm_mail');
		}

		if (!$schema->hasTable('ma_pruefer')) {
			$t = $schema->createTable('ma_pruefer');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 128]);
			$t->addColumn('token_hash', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('passwort_hash', Types::STRING, ['notnull' => true, 'length' => 255]);
			$t->addColumn('gueltig_von', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('gueltig_bis', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('filter', Types::TEXT, ['notnull' => false]);
			$t->addColumn('darf_export', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('gesperrt', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('fehlversuche', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$t->addColumn('letzter_zugriff', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('angelegt_von', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['token_hash'], 'ma_pp_token');
		}

		if (!$schema->hasTable('ma_pruefer_aus')) {
			$t = $schema->createTable('ma_pruefer_aus');
			$t->addColumn('pruefer_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('mail_id', Types::BIGINT, ['notnull' => true]);
			$t->setPrimaryKey(['pruefer_id', 'mail_id']);
		}

		if (!$schema->hasTable('ma_einsicht')) {
			$t = $schema->createTable('ma_einsicht');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('antragsteller', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('grund', Types::TEXT, ['notnull' => true]);
			$t->addColumn('filter', Types::TEXT, ['notnull' => false]);
			$t->addColumn('tage', Types::INTEGER, ['notnull' => true, 'default' => 7]);
			$t->addColumn('zustand', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('freigabe_von', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('erstellt', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('gueltig_bis', Types::BIGINT, ['notnull' => false]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['antragsteller', 'zustand'], 'ma_es_antrag');
		}

		if (!$schema->hasTable('ma_suche')) {
			$t = $schema->createTable('ma_suche');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('nutzer', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 128]);
			$t->addColumn('abfrage', Types::TEXT, ['notnull' => true]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['nutzer'], 'ma_su_nutzer');
		}

		return $schema;
	}
}
