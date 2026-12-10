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
 * Sicherheitsprüfung 2: Herkunft je Mail (Abruf oder Import), Versuchszähler für Index und Aufträge (eine präparierte
 * Mail oder Datei blockiert die Warteschlange nicht mehr), Zeitpunkt des Stilllegens (Platz wird erst nach 30 Tagen frei).
 *
 * @psalm-api
 */
class Version1002Date20261220000000 extends SimpleMigrationStep {
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		$geaendert = false;
		if ($schema->hasTable('ma_mail')) {
			$t = $schema->getTable('ma_mail');
			if (!$t->hasColumn('quelle')) {
				$t->addColumn('quelle', Types::STRING, ['notnull' => false, 'length' => 16]);
				$geaendert = true;
			}
			if (!$t->hasColumn('index_versuche')) {
				$t->addColumn('index_versuche', Types::INTEGER, ['notnull' => true, 'default' => 0]);
				$geaendert = true;
			}
		}
		if ($schema->hasTable('ma_postfach')) {
			$t = $schema->getTable('ma_postfach');
			if (!$t->hasColumn('stillgelegt_am')) {
				$t->addColumn('stillgelegt_am', Types::BIGINT, ['notnull' => false]);
				$geaendert = true;
			}
		}
		if ($schema->hasTable('ma_auftrag')) {
			$t = $schema->getTable('ma_auftrag');
			if (!$t->hasColumn('versuche')) {
				$t->addColumn('versuche', Types::INTEGER, ['notnull' => true, 'default' => 0]);
				$geaendert = true;
			}
		}
		return $geaendert ? $schema : null;
	}
}
