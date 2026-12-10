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
 * Sicherheitsprüfung 3: Wiederholungen beim Index (Runden und Zeitpunkt des letzten Versuchs). Die Übernahme des
 * Altbestands läuft seit 0.4.1 in Version1004 (nach dem Signieren der Kette).
 *
 * @psalm-api
 */
class Version1003Date20261222000000 extends SimpleMigrationStep {
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		if (!$schema->hasTable('ma_mail')) {
			return null;
		}
		$t = $schema->getTable('ma_mail');
		$geaendert = false;
		if (!$t->hasColumn('index_runden')) {
			$t->addColumn('index_runden', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$geaendert = true;
		}
		if (!$t->hasColumn('index_versuch_am')) {
			$t->addColumn('index_versuch_am', Types::BIGINT, ['notnull' => false]);
			$geaendert = true;
		}
		return $geaendert ? $schema : null;
	}
}
