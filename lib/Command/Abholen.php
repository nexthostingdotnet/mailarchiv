<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Command;

use OCA\MailArchiv\Abholung\Abholer;
use OCA\MailArchiv\Abholung\Zeitbudget;
use OCA\MailArchiv\Service\PostfachService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * occ mailarchiv:abholen [--postfach=ID] – sofort abholen, ohne Zeit- und Tagesgrenze.
 *
 * @psalm-api
 */
class Abholen extends Command {
	public function __construct(
		private Abholer $abholer,
		private PostfachService $postfaecher,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this->setName('mailarchiv:abholen')
			->setDescription('Fetch mailboxes now (no time budget, no daily limit)')
			->addOption('postfach', null, InputOption::VALUE_REQUIRED, 'Only this mailbox ID');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$this->postfaecher->kontingentDurchsetzen();
		$nur = $input->getOption('postfach');
		$ids = is_string($nur) && ctype_digit($nur) ? [(int)$nur] : $this->postfaecher->faellige(PHP_INT_MAX);
		$fehler = 0;
		foreach ($ids as $id) {
			$r = $this->abholer->lauf($id, new Zeitbudget(null), false, 'occ');
			$output->writeln(sprintf('Postfach %d: %d neu, %d bekannt, %d übersprungen%s', $id, $r['neu'], $r['bekannt'], $r['uebersprungen'],
				$r['fehler'] === null ? '' : ', Fehler: ' . $r['fehler']));
			if ($r['fehler'] !== null) {
				$fehler++;
			}
		}
		return $fehler === 0 ? 0 : 1;
	}
}
