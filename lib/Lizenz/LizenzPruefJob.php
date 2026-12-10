<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.0.0 – erzeugt aus pakete/lizenz/php/LizenzPruefJob.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Lizenz;

use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;

/**
 * Läuft jede Stunde, fragt aber wie bisher höchstens alle 6 Stunden (LizenzDienst::stuendlich). Prüft nur, wenn ein
 * Schlüssel da ist und die letzte erfolgreiche Prüfung mindestens 24 h plus der feste Versatz dieser Instanz (0–6 h) her
 * ist – oder einmal eine Stunde nach „instanz_belegt“ (Sicherheit-5, Befund 119). Danach Meldungen aktualisieren.
 *
 * @psalm-api
 */
class LizenzPruefJob extends TimedJob {
	public function __construct(
		ITimeFactory $zeit,
		private LizenzDienst $dienst,
		private Meldungen $meldungen,
	) {
		parent::__construct($zeit);
		$this->setInterval(3600);
		$this->setTimeSensitivity(IJob::TIME_INSENSITIVE);
	}

	/** @param mixed $argument */
	#[\Override]
	protected function run($argument): void {
		$this->dienst->stuendlich();
		$this->meldungen->aktualisieren();
	}
}
