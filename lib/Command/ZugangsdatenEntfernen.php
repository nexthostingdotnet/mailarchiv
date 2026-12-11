<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Command;

use OCA\MailArchiv\Service\ProtokollService;
use OCP\IDBConnection;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * occ mailarchiv:zugangsdaten-entfernen --ja-wirklich – entfernt alle gespeicherten Zugangsdaten (IMAP-Passwörter,
 * Tokens aus der Anmeldung beim Anbieter, Client-Geheimnisse, Dienstkonto-Schlüssel). Archivierte Mails, Protokoll und
 * Einstellungen bleiben.
 *
 * Sicherheit-6 Nr. 126: Früher geschah das als Deinstallationsschritt. Nextcloud führt diese Schritte aber schon beim
 * Deaktivieren aus, auch wenn es die App bei einem Upgrade selbst abschaltet; danach holte das Archiv nichts mehr ab.
 * Jetzt bleiben die Zugangsdaten (mit ICrypto verschlüsselt) beim Deaktivieren erhalten und werden nur mit diesem
 * Befehl entfernt. Danach zeigt die Verwaltung die betroffenen Postfächer als „Zugangsdaten fehlen“.
 *
 * @psalm-api
 */
class ZugangsdatenEntfernen extends Command {
	public function __construct(
		private IDBConnection $db,
		private ProtokollService $protokoll,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this->setName('mailarchiv:zugangsdaten-entfernen')
			->setDescription('Remove all stored access data (mailbox passwords, sign-in tokens, client secrets, service account keys); archived mails are kept')
			->addOption('ja-wirklich', null, InputOption::VALUE_NONE, 'Required confirmation');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		if ($input->getOption('ja-wirklich') !== true) {
			$output->writeln('<error>Nur mit --ja-wirklich. Danach holt das Archiv nichts mehr ab, bis Passwörter und Anmeldungen neu eingegeben sind.</error>');
			return 1;
		}
		$postfaecher = 0;
		$verbindungen = 0;
		if ($this->db->tableExists('ma_postfach')) {
			$qb = $this->db->getQueryBuilder();
			$postfaecher = $qb->update('ma_postfach')->set('geheimnis', $qb->createNamedParameter(null))
				->where($qb->expr()->isNotNull('geheimnis'))->executeStatement();
		}
		if ($this->db->tableExists('ma_oauth')) {
			$qb = $this->db->getQueryBuilder();
			$verbindungen = $qb->update('ma_oauth')
				->set('client_geheimnis', $qb->createNamedParameter(null))
				->set('dienstkonto', $qb->createNamedParameter(null))
				->set('token', $qb->createNamedParameter(null))
				->set('token_ablauf', $qb->createNamedParameter(null))
				->executeStatement();
		}
		$this->protokoll->schreiben('zugangsdaten_entfernt', 'occ', null, ['postfaecher' => $postfaecher, 'verbindungen' => $verbindungen]);
		$output->writeln(sprintf('Zugangsdaten entfernt: %d Postfächer, %d Verbindungen. Archivierte Mails bleiben.', $postfaecher, $verbindungen));
		return 0;
	}
}
