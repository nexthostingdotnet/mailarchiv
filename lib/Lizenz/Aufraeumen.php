<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.3.0 – erzeugt aus pakete/lizenz/php/Aufraeumen.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Lizenz;

use OCP\BackgroundJob\IJobList;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Reparaturschritt <uninstall>: löscht alle lizenz_*-Werte, den Prüfjob und die Benachrichtigungen, schaltet die
 * anonyme Nutzungsstatistik aus (Kennung weg) und löscht die gepflegten Inhaltspakete. Kein Netzaufruf.
 *
 * Achtung: Nextcloud führt Uninstall-Schritte schon beim DEAKTIVIEREN aus (AppManager::disableApp). Deaktiviert
 * Nextcloud die App selbst während eines Upgrades (Wartungsmodus), wird nichts gelöscht – sonst wäre der Schlüssel
 * nach jedem Nextcloud-Upgrade mit einer noch nicht freigegebenen App-Version weg.
 *
 * @psalm-api
 */
class Aufraeumen implements IRepairStep {
	public function __construct(
		private Speicher $speicher,
		private IJobList $jobList,
		private Meldungen $meldungen,
		private IConfig $config,
		private ?IAppConfig $appConfig = null,
		private ?Inhalte $inhalte = null,
	) {
	}

	#[\Override]
	public function getName(): string {
		return 'Remove license data of ' . Paket::APP_ID;
	}

	#[\Override]
	public function run(IOutput $output): void {
		if ($this->config->getSystemValueBool('maintenance', false)) {
			$output->info('Maintenance mode: license data of ' . Paket::APP_ID . ' is kept.');
			return;
		}
		$this->speicher->allesLoeschen();
		$this->speicher->testMerkerLoeschen();
		$this->jobList->remove(LizenzPruefJob::class);
		$this->meldungen->alleZurueckziehen();
		// gepflegte Inhaltspakete (SCHNITTSTELLE 3.15): Dateien in nh-inhalte und inhalt_*-Werte; kommen nach dem
		// Einschalten mit dem nächsten Abruf wieder
		$this->inhalte?->allesLoeschen();
		foreach (Statistik::ALLE as $k) {
			$this->appConfig?->deleteKey(Paket::APP_ID, $k);
		}
		$output->info('Licence data of ' . Paket::APP_ID . ' removed.');
	}
}
