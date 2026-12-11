<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.1.0 – erzeugt aus pakete/lizenz/php/Command/InhalteHolen.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Lizenz\Command;

use OCA\MailArchiv\Lizenz\Inhalte;
use OCA\MailArchiv\Lizenz\LizenzFehler;
use OCA\MailArchiv\Lizenz\Paket;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * occ <app>:lizenz:inhalte [--holen] [--json] – Stand der gepflegten Inhalte (SCHNITTSTELLE 3.15); --holen fragt sofort
 * beim Lizenzserver nach allen Paketen, die die Lizenz umfasst. Gibt nie Inhalte oder Schlüssel aus.
 *
 * @psalm-api
 */
class InhalteHolen extends Command {
	public function __construct(
		private Inhalte $inhalte,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this->setName(Paket::APP_ID . ':lizenz:inhalte')
			->setDescription('Show the maintained content packages (Plus) and optionally fetch them now')
			->addOption('holen', null, InputOption::VALUE_NONE, 'Fetch all packages from the license server now')
			->addOption('json', null, InputOption::VALUE_NONE, 'Output as JSON');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$rc = 0;
		$ergebnis = [];
		if ($input->getOption('holen') === true) {
			foreach (array_keys($this->inhalte->pakete()) as $paket) {
				try {
					$ergebnis[$paket] = $this->inhalte->holen($paket, true);
				} catch (LizenzFehler $e) {
					$ergebnis[$paket] = 'fehler:' . $e->grund;
					$rc = 1;
				}
			}
		}
		$staende = $this->inhalte->alleStaende();
		if ($input->getOption('json') === true) {
			$output->writeln((string)json_encode(['geholt' => $ergebnis, 'pakete' => $staende], JSON_UNESCAPED_SLASHES));
			return $rc;
		}
		foreach ($ergebnis as $paket => $e) {
			$output->writeln($paket . ': ' . $e);
		}
		foreach ($staende as $s) {
			$output->writeln(sprintf('%-20s %-10s version=%s stand=%s nutzbar_bis=%s fehler=%s', $s['paket'], $s['zustand'],
				$s['version'] ?? '-', $s['stand'] ?? '-', $s['nutzbar_bis'] ?? '-', $s['letzter_fehler'] ?? '-'));
		}
		return $rc;
	}
}
