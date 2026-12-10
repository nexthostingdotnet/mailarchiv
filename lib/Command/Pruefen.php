<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Command;

use OCA\MailArchiv\Abholung\Zeitbudget;
use OCA\MailArchiv\Service\PruefService;
use OCA\MailArchiv\Service\SiegelService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * occ mailarchiv:pruefen [--voll] – Integritätsprüfung (Dateien, Kette, Siegel).
 *
 * @psalm-api
 */
class Pruefen extends Command {
	public function __construct(
		private PruefService $pruefung,
		private SiegelService $siegel,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this->setName('mailarchiv:pruefen')
			->setDescription('Verify checksums, log chain and daily seals')
			->addOption('voll', null, InputOption::VALUE_NONE, 'Check all files and the whole chain')
			->addOption('hochwasser-neu', null, InputOption::VALUE_NONE, 'Accept the current chain head as new high-water mark (after restoring an older backup)');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		if ($input->getOption('hochwasser-neu') === true) {
			$this->siegel->hochwasserNeu('occ');
			$output->writeln('Hochwasser auf den jetzigen Kopf der Kette gesetzt (protokolliert).');
		}
		$r = $this->pruefung->pruefen($input->getOption('voll') === true, new Zeitbudget(null), 'occ');
		$output->writeln(sprintf('Dateien geprüft: %d, Abweichungen: %d', $r['dateien'], $r['abweichungen']));
		$output->writeln(sprintf('Protokollkette: %s (%d Einträge geprüft)', $r['kette_ok'] ? 'ok' : 'ABWEICHUNG', $r['kette_geprueft']));
		$output->writeln('Siegel: ' . ($r['siegel_abweichungen'] === [] ? 'ok' : 'ABWEICHUNG an ' . implode(', ', $r['siegel_abweichungen'])));
		$a = $r['abgleich'];
		$output->writeln(sprintf('Abgleich Protokoll/Bestand: %s (%d angelegt, %d gelöscht, %d aktiv)', $a['ok'] ? 'ok' : 'ABWEICHUNG bei ' . $a['fehler_zahl'] . ' Mails', $a['angelegt'], $a['geloescht'], $a['aktiv']));
		foreach ($a['fehler'] as $f) {
			$output->writeln(sprintf('  Mail %d: %s', $f['mail'], $f['art']));
		}
		return $r['abweichungen'] === 0 && $r['kette_ok'] && $r['siegel_abweichungen'] === [] && $a['ok'] ? 0 : 2;
	}
}
