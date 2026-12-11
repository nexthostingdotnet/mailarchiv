<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Command;

use OCA\MailArchiv\Datei\DateiArt;
use OCA\MailArchiv\Datei\DateiFehler;
use OCA\MailArchiv\Datei\DateiService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * occ mailarchiv:datei-ablegen <pfad>… [--art=beleg] – Dateien vom Server ins Dateiarchiv (z. B. Altbestand).
 * Ordner werden rekursiv gelesen, Verknüpfungen übersprungen. Braucht den Zusatzbaustein Dateiarchiv.
 *
 * @psalm-api
 */
class DateiAblegen extends Command {
	public function __construct(
		private DateiService $dateien,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this->setName('mailarchiv:datei-ablegen')
			->setDescription('Store files or folders from this server in the file archive')
			->addArgument('pfad', InputArgument::REQUIRED | InputArgument::IS_ARRAY, 'Files or folders on this server')
			->addOption('art', null, InputOption::VALUE_REQUIRED, 'Type: ' . implode(', ', [DateiArt::AUTO, ...DateiArt::ARTEN]), DateiArt::AUTO);
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$art = (string)$input->getOption('art');
		if (!DateiArt::gueltig($art)) {
			$output->writeln('<error>Unbekannte Art: ' . $art . '</error>');
			return 1;
		}
		if (!$this->dateien->plus()) {
			$output->writeln('<error>Das Dateiarchiv braucht den Zusatzbaustein (Plus „dateiarchiv“).</error>');
			return 1;
		}
		$neu = 0;
		$doppelt = 0;
		$fehler = 0;
		/** @var list<string> $pfade */
		$pfade = (array)$input->getArgument('pfad');
		foreach ($pfade as $start) {
			foreach (self::dateienUnter($start) as $pfad) {
				$h = @fopen($pfad, 'rb');
				if ($h === false) {
					$output->writeln('<error>nicht lesbar: ' . $pfad . '</error>');
					$fehler++;
					continue;
				}
				try {
					$r = $this->dateien->ablegen($h, basename($pfad), null, $art, 'occ', 'server:' . $pfad, null, 'occ');
					$r['neu'] ? $neu++ : $doppelt++;
					$output->writeln(($r['neu'] ? 'neu     ' : 'doppelt ') . $r['art'] . "\t" . $pfad, OutputInterface::VERBOSITY_VERBOSE);
				} catch (DateiFehler $e) {
					$output->writeln('<error>' . $e->getMessage() . ': ' . $pfad . '</error>');
					$fehler++;
					if (in_array($e->getMessage(), ['kontingent', 'plus_noetig'], true)) {
						break 2;
					}
				} finally {
					fclose($h);
				}
			}
		}
		$output->writeln(sprintf('%d neu, %d schon im Archiv, %d Fehler', $neu, $doppelt, $fehler));
		return $fehler > 0 ? 1 : 0;
	}

	/** @return \Generator<string> reguläre Dateien unter $pfad (ohne Verknüpfungen) */
	public static function dateienUnter(string $pfad): \Generator {
		if (is_link($pfad)) {
			return;
		}
		if (is_file($pfad)) {
			yield $pfad;
			return;
		}
		if (!is_dir($pfad)) {
			return;
		}
		$namen = scandir($pfad);
		if ($namen === false) {
			return;
		}
		foreach ($namen as $n) {
			if ($n === '.' || $n === '..') {
				continue;
			}
			yield from self::dateienUnter(rtrim($pfad, '/') . '/' . $n);
		}
	}
}
