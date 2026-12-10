<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Command;

use OCA\MailArchiv\Service\Bestandsuebernahme;
use OCA\MailArchiv\Service\ProtokollService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * occ mailarchiv:signieren [--alles-neu] (Sicherheit-5 Nr. 117 b, 123)
 * - ohne Option: eine abgebrochene oder wegen gebrochener Kette ausgesetzte Erst-Signatur der Migration beenden. Ist
 *   sie fertig, tut der Befehl nichts (wie die Migration).
 * - --alles-neu: alle Einträge neu signieren, nach einem geänderten `secret` oder dem Zurückspielen einer Sicherung.
 *   Nur wenn die Kette ohne Signatur in Ordnung ist und nach dem Hochwasser nichts Unsigniertes steht.
 * Beides geht nur auf dem Server (occ), nicht über die Oberfläche und nicht über die Datenbank.
 *
 * @psalm-api
 */
class Signieren extends Command {
	public function __construct(
		private Bestandsuebernahme $bestand,
		private ProtokollService $protokoll,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this->setName('mailarchiv:signieren')
			->setDescription('Finish the one-time signing of the log, or re-sign it after the instance secret changed')
			->addOption('alles-neu', null, InputOption::VALUE_NONE, 'Re-sign every log entry (after a changed secret or a restored backup)');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		if ($input->getOption('alles-neu') === true) {
			$r = $this->protokoll->allesNeuSignieren('occ');
			if (!$r['ok']) {
				$output->writeln('Nicht signiert: ' . $r['grund']);
				return 2;
			}
			$output->writeln(sprintf('%d Einträge neu signiert (protokolliert).', $r['signiert']));
			return 0;
		}
		$n = $this->bestand->migrieren();
		$output->writeln(sprintf('Zustand: %s, %d Einträge signiert, %d Mails übernommen', $n['zustand'], $n['signiert'], $n['mails']));
		return in_array($n['zustand'], ['neu', 'fortgesetzt', 'vorhanden', 'schon'], true) ? 0 : 2;
	}
}
