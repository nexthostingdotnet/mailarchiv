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
 * Phase 1: Postfächer, Ablage, Index, Zugriff, Protokollkette, Siegel, Aufträge.
 * Alle Tabellen mit Primärschlüssel, Wahrheitswerte als smallint, Zeiten als Unix-Sekunden (bigint).
 *
 * @psalm-api
 */
class Version1000Date20261215000000 extends SimpleMigrationStep {
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();

		if (!$schema->hasTable('ma_postfach')) {
			$t = $schema->createTable('ma_postfach');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 128]);
			$t->addColumn('adresse', Types::STRING, ['notnull' => false, 'length' => 255]);
			$t->addColumn('art', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'imap']);
			$t->addColumn('host', Types::STRING, ['notnull' => false, 'length' => 255]);
			$t->addColumn('port', Types::INTEGER, ['notnull' => false]);
			$t->addColumn('sicherheit', Types::STRING, ['notnull' => false, 'length' => 16]);
			$t->addColumn('benutzer', Types::STRING, ['notnull' => false, 'length' => 255]);
			$t->addColumn('auth_art', Types::STRING, ['notnull' => true, 'length' => 32, 'default' => 'passwort']);
			$t->addColumn('geheimnis', Types::TEXT, ['notnull' => false]);
			$t->addColumn('oauth_id', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('zustand', Types::STRING, ['notnull' => true, 'length' => 32, 'default' => 'aktiv']);
			$t->addColumn('fehler_text', Types::STRING, ['notnull' => false, 'length' => 255]);
			$t->addColumn('fehler_seit', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('fehler_zahl', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$t->addColumn('takt_min', Types::INTEGER, ['notnull' => true, 'default' => 15]);
			$t->addColumn('letzter_lauf', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('naechster_lauf', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('sperre_bis', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('sperre_von', Types::STRING, ['notnull' => false, 'length' => 32]);
			$t->addColumn('ordner_aus', Types::TEXT, ['notnull' => false]);
			$t->addColumn('klasse_id', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('server_loeschen_tage', Types::INTEGER, ['notnull' => false]);
			$t->addColumn('tag', Types::STRING, ['notnull' => false, 'length' => 10]);
			$t->addColumn('tag_zahl', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$t->addColumn('mails', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('bytes', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('uebersprungen', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$t->addColumn('erstellt', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['zustand', 'naechster_lauf'], 'ma_pf_lauf');
		}

		if (!$schema->hasTable('ma_oauth')) {
			$t = $schema->createTable('ma_oauth');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('anbieter', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 128]);
			$t->addColumn('mandant', Types::STRING, ['notnull' => false, 'length' => 128]);
			$t->addColumn('client_id', Types::STRING, ['notnull' => false, 'length' => 255]);
			$t->addColumn('client_geheimnis', Types::TEXT, ['notnull' => false]);
			$t->addColumn('dienstkonto', Types::TEXT, ['notnull' => false]);
			$t->addColumn('token', Types::TEXT, ['notnull' => false]);
			$t->addColumn('token_ablauf', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('erstellt', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
		}

		if (!$schema->hasTable('ma_ordner')) {
			$t = $schema->createTable('ma_ordner');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('postfach_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('pfad', Types::TEXT, ['notnull' => true]);
			$t->addColumn('pfad_hash', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('uidvalidity', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('letzte_uid', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('zustand', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'aktiv']);
			$t->addColumn('zuletzt', Types::BIGINT, ['notnull' => false]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['postfach_id', 'pfad_hash'], 'ma_ord_pfad');
		}

		if (!$schema->hasTable('ma_mail')) {
			$t = $schema->createTable('ma_mail');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('sha256', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('groesse', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('msgid_hash', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('datum', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('eingang', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('archiviert_am', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('absender', Types::STRING, ['notnull' => false, 'length' => 255]);
			$t->addColumn('absender_name', Types::STRING, ['notnull' => false, 'length' => 255]);
			$t->addColumn('betreff', Types::STRING, ['notnull' => false, 'length' => 512]);
			$t->addColumn('empfaenger_kurz', Types::STRING, ['notnull' => false, 'length' => 512]);
			$t->addColumn('anhaenge', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$t->addColumn('speicher', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'appdata']);
			$t->addColumn('speicher_schluessel', Types::STRING, ['notnull' => false, 'length' => 255]);
			$t->addColumn('klasse_id', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('frist_bis', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('halt', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$t->addColumn('index_stand', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('journal', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('geprueft_am', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('geloescht_am', Types::BIGINT, ['notnull' => false]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['sha256'], 'ma_mail_sha');
			$t->addIndex(['datum'], 'ma_mail_datum');
			$t->addIndex(['frist_bis', 'halt'], 'ma_mail_frist');
			$t->addIndex(['index_stand'], 'ma_mail_index');
			$t->addIndex(['msgid_hash'], 'ma_mail_msgid');
			$t->addIndex(['geprueft_am'], 'ma_mail_geprueft');
		}

		if (!$schema->hasTable('ma_vorkommen')) {
			$t = $schema->createTable('ma_vorkommen');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('mail_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('postfach_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('ordner_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('uid', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('vorab_schluessel', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('richtung', Types::STRING, ['notnull' => true, 'length' => 4, 'default' => 'ein']);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['ordner_id', 'uid'], 'ma_vk_uid');
			$t->addIndex(['postfach_id', 'mail_id'], 'ma_vk_pf');
			$t->addIndex(['postfach_id', 'vorab_schluessel'], 'ma_vk_vorab');
			$t->addIndex(['mail_id'], 'ma_vk_mail');
		}

		if (!$schema->hasTable('ma_adresse')) {
			$t = $schema->createTable('ma_adresse');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('mail_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('art', Types::STRING, ['notnull' => true, 'length' => 10]);
			$t->addColumn('adresse', Types::STRING, ['notnull' => true, 'length' => 255]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['adresse', 'mail_id'], 'ma_adr_adresse');
			$t->addIndex(['mail_id'], 'ma_adr_mail');
		}

		if (!$schema->hasTable('ma_wort')) {
			$t = $schema->createTable('ma_wort');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('wort', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['wort'], 'ma_wort_wort');
		}

		if (!$schema->hasTable('ma_treffer')) {
			$t = $schema->createTable('ma_treffer');
			$t->addColumn('wort_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('mail_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('feld', Types::SMALLINT, ['notnull' => true]);
			$t->setPrimaryKey(['wort_id', 'mail_id', 'feld']);
			$t->addIndex(['mail_id'], 'ma_tr_mail');
		}

		if (!$schema->hasTable('ma_zugriff')) {
			$t = $schema->createTable('ma_zugriff');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('postfach_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('art', Types::STRING, ['notnull' => true, 'length' => 8]);
			$t->addColumn('wer', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['art', 'wer'], 'ma_zg_wer');
			$t->addIndex(['postfach_id'], 'ma_zg_pf');
		}

		if (!$schema->hasTable('ma_protokoll')) {
			$t = $schema->createTable('ma_protokoll');
			$t->addColumn('seq', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('zeit', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('art', Types::STRING, ['notnull' => true, 'length' => 32]);
			$t->addColumn('akteur', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('bezug', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('daten', Types::TEXT, ['notnull' => false]);
			$t->addColumn('vorher', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('hash', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->setPrimaryKey(['seq']);
			$t->addIndex(['art', 'zeit'], 'ma_pr_art');
			$t->addIndex(['bezug'], 'ma_pr_bezug');
		}

		if (!$schema->hasTable('ma_siegel')) {
			$t = $schema->createTable('ma_siegel');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('tag', Types::STRING, ['notnull' => true, 'length' => 10]);
			$t->addColumn('seq_bis', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('kopf_hash', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('mails', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('bytes', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('anker_art', Types::STRING, ['notnull' => false, 'length' => 16]);
			$t->addColumn('anker_beleg', Types::TEXT, ['notnull' => false]);
			$t->addColumn('gemailt_an', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$t->setPrimaryKey(['id']);
			$t->addUniqueIndex(['tag'], 'ma_sg_tag');
		}

		if (!$schema->hasTable('ma_auftrag')) {
			$t = $schema->createTable('ma_auftrag');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true]);
			$t->addColumn('art', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('zustand', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('parameter', Types::TEXT, ['notnull' => false]);
			$t->addColumn('stand', Types::TEXT, ['notnull' => false]);
			$t->addColumn('fortschritt', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('gesamt', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('ergebnis', Types::TEXT, ['notnull' => false]);
			$t->addColumn('von', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('freigabe_von', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('erstellt', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('fertig', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('fehler', Types::STRING, ['notnull' => false, 'length' => 255]);
			$t->setPrimaryKey(['id']);
			$t->addIndex(['zustand', 'art'], 'ma_af_zustand');
		}

		return $schema;
	}
}
