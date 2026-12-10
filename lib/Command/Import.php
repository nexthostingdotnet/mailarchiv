<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Command;

use OCA\MailArchiv\Import\ImportService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * occ mailarchiv:import <postfach-id> <datei.eml|.mbox|.zip>
 *
 * @psalm-api
 */
class Import extends Command {
	public function __construct(
		private ImportService $import,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this->setName('mailarchiv:import')
			->setDescription('Import .eml, .mbox or .zip from a path on this server into a mailbox')
			->addArgument('postfach', InputArgument::REQUIRED, 'Mailbox ID')
			->addArgument('datei', InputArgument::REQUIRED, 'Path to .eml, .mbox or .zip');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		try {
			$r = $this->import->ausPfad((string)$input->getArgument('datei'), (int)$input->getArgument('postfach'), 'occ');
		} catch (\InvalidArgumentException $e) {
			$output->writeln('<error>Fehler: ' . $e->getMessage() . '</error>');
			return 1;
		}
		$output->writeln(sprintf('%d neu, %d bekannt, %d übersprungen', $r['neu'], $r['bekannt'], $r['uebersprungen']));
		return 0;
	}
}
