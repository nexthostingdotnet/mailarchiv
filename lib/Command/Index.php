<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Command;

use OCA\MailArchiv\Abholung\Zeitbudget;
use OCA\MailArchiv\Index\Indexer;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * occ mailarchiv:index [--neu] – Suchindex aufbauen (der Index ist jederzeit aus den Originalen neu baubar).
 *
 * @psalm-api
 */
class Index extends Command {
	public function __construct(
		private Indexer $indexer,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this->setName('mailarchiv:index')
			->setDescription('Build the search index from the archived originals')
			->addOption('neu', null, InputOption::VALUE_NONE, 'Drop the index and rebuild it completely');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		if ($input->getOption('neu') === true) {
			$this->indexer->neu();
		}
		$summe = 0;
		while (($n = $this->indexer->lauf(new Zeitbudget(null), 1000)) > 0) {
			$summe += $n;
			$output->writeln('… ' . $summe);
		}
		$output->writeln($summe . ' Mails indexiert');
		return 0;
	}
}
