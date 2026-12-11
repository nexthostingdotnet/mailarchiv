<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.1.0 – erzeugt aus pakete/lizenz/php/Command/Setzen.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Lizenz\Command;

use OCA\MailArchiv\Lizenz\Antwort;
use OCA\MailArchiv\Lizenz\LizenzDienst;
use OCA\MailArchiv\Lizenz\LizenzFehler;
use OCA\MailArchiv\Lizenz\Paket;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;

/**
 * occ <app>:lizenz:setzen – liest den Schlüssel von der Standardeingabe (nie als Argument, damit er nicht in der
 * Shell-Historie oder in der Prozessliste steht):  echo "NHM1-…" | occ meldestelle:lizenz:setzen
 * Interaktiv wird verdeckt gefragt. Mit --test wird stattdessen der 30-Tage-Test gestartet.
 *
 * @psalm-api
 */
class Setzen extends Command {
	public function __construct(
		private LizenzDienst $dienst,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this->setName(Paket::APP_ID . ':lizenz:setzen')
			->setDescription('Set the Plus key (read from standard input) and check it right away')
			->addOption('test', null, InputOption::VALUE_NONE, 'Start the 30-day trial instead of setting a key');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		try {
			if ($input->getOption('test') === true) {
				return self::ergebnis($this->dienst->testStarten(), $output);
			}
			$schluessel = $this->lesen($input, $output);
			if ($schluessel === '') {
				$output->writeln('<error>Kein Schlüssel auf der Standardeingabe.</error>');
				return 2;
			}
			return self::ergebnis($this->dienst->schluesselSetzen($schluessel), $output);
		} catch (LizenzFehler $e) {
			$output->writeln('<error>Fehler: ' . $e->grund . '</error>');
			return 1;
		}
	}

	private function lesen(InputInterface $input, OutputInterface $output): string {
		$strom = $input instanceof StreamableInputInterface ? $input->getStream() : null;
		if ($strom === null && $input->isInteractive() && function_exists('posix_isatty') && posix_isatty(STDIN)) {
			$frage = new Question('Plus key: ');
			$frage->setHidden(true)->setHiddenFallback(false);
			$helfer = new QuestionHelper();
			return self::text($helfer->ask($input, $output, $frage));
		}
		$zeile = fgets($strom ?? STDIN, 512);
		return is_string($zeile) ? trim($zeile) : '';
	}

	private static function text(mixed $wert): string {
		return is_string($wert) ? trim($wert) : '';
	}

	public static function ergebnis(Antwort $a, OutputInterface $output): int {
		if ($a->gueltig) {
			$output->writeln('gespeichert: ' . (string)$a->art . ', Stufe ' . (string)$a->stufe);
			return 0;
		}
		$output->writeln('<comment>abgelehnt: ' . (string)$a->grund . '</comment>');
		return 3;
	}
}
