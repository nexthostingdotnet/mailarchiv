<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.0.0 – erzeugt aus pakete/lizenz/php/Command/Pruefen.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Lizenz\Command;

use OCA\MailArchiv\Lizenz\LizenzDienst;
use OCA\MailArchiv\Lizenz\LizenzFehler;
use OCA\MailArchiv\Lizenz\Meldungen;
use OCA\MailArchiv\Lizenz\Paket;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * occ <app>:lizenz:pruefen [--umzug] – prüft sofort beim Lizenzserver (mit dem gespeicherten Schlüssel).
 * --umzug: Lizenz von Hand auf diese Nextcloud umziehen. Ohne Schlüssel kein Netzaufruf.
 *
 * @psalm-api
 */
class Pruefen extends Command {
	public function __construct(
		private LizenzDienst $dienst,
		private Meldungen $meldungen,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this->setName(Paket::APP_ID . ':lizenz:pruefen')
			->setDescription('Check the Plus license now')
			->addOption('umzug', null, InputOption::VALUE_NONE, 'Move the license to this Nextcloud');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		try {
			$a = $input->getOption('umzug') === true ? $this->dienst->umziehen() : $this->dienst->pruefen(false);
		} catch (LizenzFehler $e) {
			$this->meldungen->aktualisieren();
			$output->writeln('<error>Fehler: ' . $e->grund . '</error>');
			return 1;
		}
		$this->meldungen->aktualisieren();
		return Setzen::ergebnis($a, $output);
	}
}
