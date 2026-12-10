<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\BackgroundJob;

use OCA\MailArchiv\Abholung\Zeitbudget;
use OCA\MailArchiv\Service\AuftragService;
use OCA\MailArchiv\Service\Konfig;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

/**
 * Alle 5 Minuten: Import-Aufträge weiterführen.
 *
 * @psalm-api
 */
class AuftragJob extends TimedJob {
	public function __construct(
		ITimeFactory $zeit,
		private AuftragService $auftraege,
		private Konfig $konfig,
	) {
		parent::__construct($zeit);
		$this->setInterval(300);
		$this->setAllowParallelRuns(false);
	}

	#[\Override]
	protected function run(mixed $argument): void {
		$this->auftraege->abarbeiten(Zeitbudget::fuerJob($this->konfig->cronAktiv()));
	}
}
