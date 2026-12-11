<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Command;

use OCA\MailArchiv\Db\Zeile;
use OCA\MailArchiv\Service\PostfachService;
use OCA\MailArchiv\Service\ProtokollService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * occ mailarchiv:status – Postfächer, Kontingent, Kettenkopf. Keine Zugangsdaten.
 *
 * @psalm-api
 */
class Status extends Command {
	public function __construct(
		private PostfachService $postfaecher,
		private ProtokollService $protokoll,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this->setName('mailarchiv:status')->setDescription('Show mailboxes, package usage and the log chain head');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$k = $this->postfaecher->kontingent();
		$output->writeln(sprintf('Postfächer: %d von %s genutzt (Plus: %s)', $k['genutzt'], $k['erlaubt'] === null ? 'unbegrenzt' : (string)$k['erlaubt'], $k['plus'] ? 'an' : 'aus'));
		foreach ($this->postfaecher->alleRoh() as $p) {
			$output->writeln(sprintf('  #%d %-30s %-8s %-16s %d Mails%s', Zeile::int($p, 'id'), mb_substr(Zeile::str($p, 'name'), 0, 30), Zeile::str($p, 'art'),
				Zeile::str($p, 'zustand'), Zeile::int($p, 'mails'), (Zeile::strOderNull($p, 'fehler_text') === null ? '' : '  Fehler: ' . Zeile::str($p, 'fehler_text'))
				. ($this->postfaecher->zugangFehlt($p) ? '  ZUGANGSDATEN FEHLEN' : '')));
		}
		[$seq, $kopf] = $this->protokoll->kopf();
		$output->writeln('Protokoll: ' . $seq . ' Einträge, Kopf ' . $kopf);
		return 0;
	}
}
