<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.1.0 – erzeugt aus pakete/lizenz/php/LizenzPruefJob.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Lizenz;

use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;

/**
 * Läuft jede Stunde, fragt aber wie bisher höchstens alle 6 Stunden (LizenzDienst::stuendlich). Prüft nur, wenn ein
 * Schlüssel da ist und die letzte erfolgreiche Prüfung mindestens 24 h plus der feste Versatz dieser Instanz (0–6 h) her
 * ist – oder einmal eine Stunde nach „instanz_belegt“ (Sicherheit-5, Befund 119). Danach Meldungen aktualisieren.
 *
 * Danach, getrennt davon: die anonyme Nutzungsstatistik, NUR wenn ein Admin sie eingeschaltet hat (Statistik::faellig,
 * höchstens einmal je Woche). Ein Fehler dort berührt die Lizenzprüfung nicht.
 *
 * @psalm-api
 */
class LizenzPruefJob extends TimedJob {
	public function __construct(
		ITimeFactory $zeit,
		private LizenzDienst $dienst,
		private Meldungen $meldungen,
		private ?Statistik $statistik = null,
		private ?LoggerInterface $logger = null,
		private ?Inhalte $inhalte = null,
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
		// Gepflegte Inhaltspakete (SCHNITTSTELLE 3.15): nach der Lizenzprüfung, höchstens einmal am Tag je Paket
		try {
			$this->inhalte?->imHintergrund();
		} catch (\Throwable $e) {
			$this->logger?->info('Inhaltspakete: {klasse}', ['app' => Paket::APP_ID, 'klasse' => $e::class]);
		}
		try {
			$this->statistik?->imHintergrund();
		} catch (\Throwable $e) {
			$this->logger?->info('Nutzungsstatistik: {klasse}', ['app' => Paket::APP_ID, 'klasse' => $e::class]);
		}
	}
}
