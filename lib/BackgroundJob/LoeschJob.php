<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\BackgroundJob;

use OCA\MailArchiv\Abholung\Zeitbudget;
use OCA\MailArchiv\Service\Konfig;
use OCA\MailArchiv\Service\LoeschService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;

/**
 * Täglich: Mails nach Fristablauf löschen – nur wenn „automatisch löschen“ eingeschaltet ist (sonst erst nach
 * Bestätigung auf der Seite Aufbewahrung). Läuft auch ohne Plus weiter: laufende Fristen bleiben wirksam.
 *
 * @psalm-api
 */
class LoeschJob extends TimedJob {
	public function __construct(
		ITimeFactory $zeit,
		private LoeschService $loeschen,
		private Konfig $konfig,
	) {
		parent::__construct($zeit);
		$this->setInterval(86400);
		$this->setTimeSensitivity(IJob::TIME_INSENSITIVE);
		$this->setAllowParallelRuns(false);
	}

	#[\Override]
	protected function run(mixed $argument): void {
		if ($this->konfig->autoLoeschen()) {
			$this->loeschen->faelligeLoeschen('automatisch', 'system', Zeitbudget::fuerJob($this->konfig->cronAktiv()));
		}
	}
}
