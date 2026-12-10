<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Command;

use OCA\MailArchiv\Export\ExportService;
use OCA\MailArchiv\Lizenz\Lizenz;
use OCA\MailArchiv\Service\Umfang;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * occ mailarchiv:export <ziel.zip> [--postfach=ID] [--von=JJJJ-MM-TT] [--bis=…] [--pruefung] – Gesamtexport.
 *
 * @psalm-api
 */
class Export extends Command {
	public function __construct(
		private ExportService $export,
		private Lizenz $lizenz,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this->setName('mailarchiv:export')
			->setDescription('Export archived mails with checksums into a ZIP file on this server')
			->addArgument('ziel', InputArgument::REQUIRED, 'Target .zip path (must not exist)')
			->addOption('postfach', null, InputOption::VALUE_REQUIRED, 'Only this mailbox ID')
			->addOption('von', null, InputOption::VALUE_REQUIRED, 'From date (YYYY-MM-DD)')
			->addOption('bis', null, InputOption::VALUE_REQUIRED, 'To date (YYYY-MM-DD)')
			->addOption('pruefung', null, InputOption::VALUE_NONE, 'Add log excerpt and audit report');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$ziel = (string)$input->getArgument('ziel');
		// Der normale Export ist nie an Plus gebunden, der Prüfungsexport (Protokollauszug, Prüfbericht) schon
		if ($input->getOption('pruefung') === true && !$this->lizenz->hat('pruefexport')) {
			$output->writeln('<error>Der Prüfungsexport braucht Plus (pruefexport). Ohne --pruefung geht der Export immer.</error>');
			return 1;
		}
		if (file_exists($ziel)) {
			$output->writeln('<error>Ziel existiert schon</error>');
			return 1;
		}
		$filter = [];
		$pf = $input->getOption('postfach');
		if (is_string($pf) && ctype_digit($pf)) {
			$filter['postfach'] = (int)$pf;
		}
		foreach (['von' => '00:00:00', 'bis' => '23:59:59'] as $k => $uhr) {
			$w = $input->getOption($k);
			if (is_string($w) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $w) === 1) {
				$filter[$k] = (int)strtotime($w . ' ' . $uhr . ' UTC');
			}
		}
		$h = fopen($ziel, 'xb');
		if ($h === false) {
			$output->writeln('<error>Ziel nicht beschreibbar</error>');
			return 1;
		}
		try {
			$r = $this->export->export(new Umfang('occ', null), $filter, $input->getOption('pruefung') === true, function (string $d) use ($h): void {
				if (fwrite($h, $d) !== strlen($d)) {
					throw new \RuntimeException('schreiben');
				}
			});
		} finally {
			fclose($h);
		}
		$output->writeln(sprintf('%d Mails, %d Bytes nach %s', $r['mails'], $r['bytes'], $ziel));
		return 0;
	}
}
