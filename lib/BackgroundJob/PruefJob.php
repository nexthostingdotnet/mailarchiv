<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\BackgroundJob;

use OCA\MailArchiv\Abholung\Zeitbudget;
use OCA\MailArchiv\Service\Konfig;
use OCA\MailArchiv\Service\PruefService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;

/**
 * Täglich: rollierende Integritätsprüfung (Dateien, Kette, Siegel).
 *
 * @psalm-api
 */
class PruefJob extends TimedJob {
	public function __construct(
		ITimeFactory $zeit,
		private PruefService $pruefung,
		private Konfig $konfig,
	) {
		parent::__construct($zeit);
		$this->setInterval(86400);
		$this->setTimeSensitivity(IJob::TIME_INSENSITIVE);
		$this->setAllowParallelRuns(false);
	}

	#[\Override]
	protected function run(mixed $argument): void {
		$this->pruefung->pruefen(false, Zeitbudget::fuerJob($this->konfig->cronAktiv()), 'system');
	}
}
