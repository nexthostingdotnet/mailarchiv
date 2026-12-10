<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Migration;

use Closure;
use OCA\MailArchiv\Service\Bestandsuebernahme;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Sicherheitsprüfung 5 Nr. 109: einmalige Erst-Signatur samt Übernahme des Altbestands, festgehalten in einem signierten
 * Merker außerhalb der Datenbank (Bestandsuebernahme::migrieren). Wird die Migration erneut ausgelöst, tut sie nichts.
 *
 * @psalm-api
 */
class Version1005Date20261224000000 extends SimpleMigrationStep {
	public function __construct(
		private Bestandsuebernahme $bestand,
	) {
	}

	#[\Override]
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$n = $this->bestand->migrieren();
		switch ($n['zustand']) {
			case 'schon':
				$output->info('Mail-Archiv: Protokoll ist schon signiert, nichts zu tun.');
				return;
			case 'neu':
			case 'fortgesetzt':
			case 'vorhanden':
				$output->info(sprintf('Mail-Archiv: %d Protokolleinträge signiert, %d Mails übernommen, %d Fristen verlängert, %d Herkunft nachgetragen, %d Passwörter gebunden, %d Holds bestätigt',
					$n['signiert'], $n['mails'], $n['fristen'], $n['quelle'], $n['passwoerter'], $n['holds']));
				return;
			default:
				$output->warning('Mail-Archiv: Nichts signiert, nichts übernommen (' . $n['zustand'] . '); siehe Protokoll (bestand_migration). Nach Klärung: occ mailarchiv:signieren');
		}
	}
}
