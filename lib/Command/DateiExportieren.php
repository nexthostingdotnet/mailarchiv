<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Command;

use OCA\MailArchiv\Datei\DateiArt;
use OCA\MailArchiv\Datei\DateiExport;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * occ mailarchiv:datei-export <ziel.zip> [--art=…] [--von=JJJJ-MM-TT] [--bis=…] – Dateiarchiv mit Prüfsummen,
 * Protokollauszug und Zeitanker-Belegen. Nie an Plus gebunden (Daten bleiben immer exportierbar).
 *
 * @psalm-api
 */
class DateiExportieren extends Command {
	public function __construct(
		private DateiExport $export,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this->setName('mailarchiv:datei-export')
			->setDescription('Export the file archive with checksums, log excerpt and anchor receipts into a ZIP file')
			->addArgument('ziel', InputArgument::REQUIRED, 'Target .zip path (must not exist)')
			->addOption('art', null, InputOption::VALUE_REQUIRED, 'Only this type: ' . implode(', ', DateiArt::ARTEN))
			->addOption('von', null, InputOption::VALUE_REQUIRED, 'Archived from (YYYY-MM-DD)')
			->addOption('bis', null, InputOption::VALUE_REQUIRED, 'Archived until (YYYY-MM-DD)');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$ziel = (string)$input->getArgument('ziel');
		if (file_exists($ziel)) {
			$output->writeln('<error>Ziel existiert schon</error>');
			return 1;
		}
		$filter = [];
		$art = $input->getOption('art');
		if (is_string($art)) {
			if (!in_array($art, DateiArt::ARTEN, true)) {
				$output->writeln('<error>Unbekannte Art</error>');
				return 1;
			}
			$filter['art'] = $art;
		}
		foreach (['von', 'bis'] as $k) {
			$w = $input->getOption($k);
			if (is_string($w)) {
				if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $w) !== 1) {
					$output->writeln('<error>Datum als JJJJ-MM-TT</error>');
					return 1;
				}
				$filter[$k] = $w;
			}
		}
		$h = fopen($ziel, 'xb');
		if ($h === false) {
			$output->writeln('<error>Ziel nicht beschreibbar</error>');
			return 1;
		}
		try {
			$r = $this->export->export($filter, 'occ', function (string $d) use ($h): void {
				if (fwrite($h, $d) !== strlen($d)) {
					throw new \RuntimeException('schreiben');
				}
			});
		} finally {
			fclose($h);
		}
		$output->writeln(sprintf('%d Dateien, %d Bytes nach %s', $r['dateien'], $r['bytes'], $ziel));
		return 0;
	}
}
