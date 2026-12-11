<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\BackgroundJob;

use OCA\MailArchiv\Service\SiegelService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;

/**
 * Stündlich nachsehen, einmal je UTC-Tag siegeln (erster Lauf nach 22 Uhr UTC, spätestens am nächsten Tag).
 *
 * @psalm-api
 */
class SiegelJob extends TimedJob {
	public function __construct(
		ITimeFactory $zeit,
		private SiegelService $siegel,
	) {
		parent::__construct($zeit);
		$this->setInterval(3600);
		$this->setTimeSensitivity(IJob::TIME_INSENSITIVE);
		$this->setAllowParallelRuns(false);
	}

	#[\Override]
	protected function run(mixed $argument): void {
		if ((int)gmdate('G', $this->time->getTime()) >= 22) {
			$this->siegel->siegeln();
		}
		// Siegel der letzten 7 Tage ohne Anker nachholen (Server war weg, Plus kam später); intern höchstens alle 6 h
		$this->siegel->nachverankern();
	}
}
