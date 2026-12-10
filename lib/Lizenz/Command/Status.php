<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.0.0 – erzeugt aus pakete/lizenz/php/Command/Status.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Lizenz\Command;

use OCA\MailArchiv\Lizenz\Paket;
use OCA\MailArchiv\Lizenz\Uebersicht;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * occ <app>:lizenz:status [--json] – zeigt den Stand ohne Netzaufruf und ohne Klartext-Schlüssel.
 *
 * @psalm-api
 */
class Status extends Command {
	public function __construct(
		private Uebersicht $uebersicht,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this->setName(Paket::APP_ID . ':lizenz:status')
			->setDescription('Show the Plus license state (no network request, key only masked)')
			->addOption('json', null, InputOption::VALUE_NONE, 'Output as JSON');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$s = $this->uebersicht->fuerAdmin();
		if ($input->getOption('json') === true) {
			$output->writeln(json_encode($s, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
			return 0;
		}
		$zeilen = [
			'zustand' => $s['zustand'],
			'plus' => $s['plus_an'] === true ? 'an' : 'aus',
			'art' => $s['art'],
			'stufe' => $s['stufe'],
			'plaetze' => $s['plaetze'],
			'funktionen' => implode(', ', array_map(
				static fn (array $f): string => (string)$f['name'] . ($f['an'] === true ? '' : ' (aus)'),
				is_array($s['funktionen']) ? array_filter($s['funktionen'], 'is_array') : [],
			)),
			'gueltig_bis' => $s['gueltig_bis'],
			'frist_bis' => $s['frist_bis'],
			'endet_am' => $s['endet_am'],
			'grund' => $s['grund'],
			'hinweis' => $s['hinweis'],
			'schluessel' => $s['schluessel_verdeckt'],
			'fingerabdruck' => $s['fingerabdruck'],
			'letzter_erfolg' => $s['letzter_erfolg'],
			'letzter_versuch' => $s['letzter_versuch'],
			'letzter_fehler' => $s['letzter_fehler'],
			'testmodus' => $s['testmodus'] === true ? 'JA (config.php nh_lizenz)' : 'nein',
			'sodium' => $s['sodium'] === true ? 'ja' : 'FEHLT',
		];
		foreach (array_keys($zeilen) as $k) {
			$output->writeln(sprintf('%-16s %s', $k . ':', self::text($zeilen[$k])));
		}
		return 0;
	}

	private static function text(mixed $wert): string {
		return is_scalar($wert) ? (string)$wert : '-';
	}
}
