<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\BackgroundJob;

use OCA\MailArchiv\Service\SiegelService;
use OCA\MailArchiv\Zeitstempel\ZeitstempelService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;

/**
 * Stündlich nachsehen, einmal je UTC-Tag siegeln (erster Lauf nach 22 Uhr UTC, spätestens am nächsten Tag). Mit
 * eingestelltem Wartungsfenster (maintenance_window_start) führt Nextcloud zeitunkritische Jobs nur dort aus, meist
 * nachts zwischen 1 und 5 Uhr UTC: Der Job ist deshalb zeitkritisch, und SiegelService::taeglich() holt den Vortag nach
 * (bestehende Installationen behalten in der Job-Tabelle die alte Einstufung).
 *
 * @psalm-api
 */
class SiegelJob extends TimedJob {
	public function __construct(
		ITimeFactory $zeit,
		private SiegelService $siegel,
		private ZeitstempelService $zeitstempel,
	) {
		parent::__construct($zeit);
		$this->setInterval(3600);
		$this->setTimeSensitivity(IJob::TIME_SENSITIVE);
		$this->setAllowParallelRuns(false);
	}

	#[\Override]
	protected function run(mixed $argument): void {
		$this->siegel->taeglich();
		// Siegel der letzten 7 Tage ohne Anker nachholen (Server war weg, Plus kam später); intern höchstens alle 6 h
		$this->siegel->nachverankern();
		// fehlende RFC-3161-Stempel der letzten 7 Tage (Stelle war weg, Plus kam später); intern höchstens alle 3 h
		$this->zeitstempel->nachholen();
	}
}
