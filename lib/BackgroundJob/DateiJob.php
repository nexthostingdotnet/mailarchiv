<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\BackgroundJob;

use OCA\MailArchiv\Abholung\Zeitbudget;
use OCA\MailArchiv\AppInfo\Application;
use OCA\MailArchiv\Datei\DateiAnker;
use OCA\MailArchiv\Datei\DateiAuftrag;
use OCA\MailArchiv\Notification\Melder;
use OCA\MailArchiv\Service\Konfig;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;
use OCP\IAppConfig;

/**
 * Alle 5 Minuten: vorgemerkte Dateien ablegen (Eingangsordner, Ablaufregeln). Höchstens stündlich, wenn neue Dateien
 * dazukamen: Datei-Anker beim Lizenzserver holen.
 *
 * @psalm-api
 */
class DateiJob extends TimedJob {
	public const ANKER_ABSTAND = 3600;

	public function __construct(
		ITimeFactory $zeit,
		private DateiAuftrag $auftrag,
		private DateiAnker $anker,
		private Konfig $konfig,
		private Melder $melder,
		private IAppConfig $appConfig,
	) {
		parent::__construct($zeit);
		$this->setInterval(300);
		$this->setTimeSensitivity(IJob::TIME_SENSITIVE);
		$this->setAllowParallelRuns(false);
	}

	#[\Override]
	protected function run(mixed $argument): void {
		$erg = $this->auftrag->abarbeiten(Zeitbudget::fuerJob($this->konfig->cronAktiv()));
		if ($erg['wartet'] === 'kontingent') {
			$this->melder->dateiKontingent($this->auftrag->offen());
		}
		$jetzt = $this->time->getTime();
		$zuletzt = $this->appConfig->getValueInt(Application::APP_ID, 'datei_anker_versuch', 0);
		if ($jetzt - $zuletzt >= self::ANKER_ABSTAND) {
			$this->appConfig->setValueInt(Application::APP_ID, 'datei_anker_versuch', $jetzt);
			$this->anker->verankern();
		}
	}
}
