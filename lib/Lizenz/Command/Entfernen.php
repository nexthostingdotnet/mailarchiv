<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.1.0 – erzeugt aus pakete/lizenz/php/Command/Entfernen.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Lizenz\Command;

use OCA\MailArchiv\Lizenz\LizenzDienst;
use OCA\MailArchiv\Lizenz\Meldungen;
use OCA\MailArchiv\Lizenz\Paket;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;

/**
 * occ <app>:lizenz:entfernen [--ja] – gibt die Bindung beim Lizenzserver frei und löscht den Schlüssel lokal.
 *
 * @psalm-api
 */
class Entfernen extends Command {
	public function __construct(
		private LizenzDienst $dienst,
		private Meldungen $meldungen,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this->setName(Paket::APP_ID . ':lizenz:entfernen')
			->setDescription('Remove the Plus key from this Nextcloud (Plus features switch off)')
			->addOption('ja', null, InputOption::VALUE_NONE, 'Do not ask for confirmation');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		if ($input->getOption('ja') !== true) {
			if (!$input->isInteractive()) {
				$output->writeln('<error>Ohne Rückfrage nur mit --ja.</error>');
				return 2;
			}
			$frage = new ConfirmationQuestion('Remove the Plus key? Plus features switch off. [y/N] ', false);
			if ((new QuestionHelper())->ask($input, $output, $frage) !== true) {
				return 1;
			}
		}
		$this->dienst->entfernen();
		$this->meldungen->alleZurueckziehen();
		$output->writeln('entfernt');
		return 0;
	}
}
