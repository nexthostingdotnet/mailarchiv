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
 * Sicherheitsprüfung 4: Signatur je Protokolleintrag (Nr. 94, Rest von 75). Nur das Schema; signiert wird einmalig in
 * Version1005 (Sicherheit-5 Nr. 109).
 *
 * @psalm-api
 */
class Version1004Date20261223000000 extends SimpleMigrationStep {
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		$schema = $schemaClosure();
		if (!$schema->hasTable('ma_protokoll')) {
			return null;
		}
		$t = $schema->getTable('ma_protokoll');
		if ($t->hasColumn('sig')) {
			return null;
		}
		$t->addColumn('sig', Types::STRING, ['notnull' => false, 'length' => 64]);
		return $schema;
	}
}
