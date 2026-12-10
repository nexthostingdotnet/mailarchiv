<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Repair;

use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Beim Deinstallieren: Zugangsdaten (Passwörter, OAuth-Geheimnisse, Tokens, Dienstkonto-Schlüssel) entfernen.
 * Der Archivbestand (Mails, Protokoll) bleibt absichtlich erhalten – er unterliegt Aufbewahrungspflichten.
 * Endgültig löschen nur mit occ mailarchiv:alles-loeschen --ja-wirklich.
 *
 * @psalm-api
 */
class ZugangsdatenEntfernen implements IRepairStep {
	public function __construct(
		private IDBConnection $db,
	) {
	}

	#[\Override]
	public function getName(): string {
		return 'Remove mail archive access data (archived mails are kept)';
	}

	#[\Override]
	public function run(IOutput $output): void {
		if ($this->db->tableExists('ma_postfach')) {
			$qb = $this->db->getQueryBuilder();
			$qb->update('ma_postfach')->set('geheimnis', $qb->createNamedParameter(null))->executeStatement();
		}
		if ($this->db->tableExists('ma_oauth')) {
			$qb = $this->db->getQueryBuilder();
			$qb->update('ma_oauth')->set('client_geheimnis', $qb->createNamedParameter(null))
				->set('dienstkonto', $qb->createNamedParameter(null))->set('token', $qb->createNamedParameter(null))->executeStatement();
		}
		$output->info('Mail archive: access data removed, archived mails kept');
	}
}
