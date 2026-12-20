<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\BackgroundJob;

use OCA\MailArchiv\Abholung\Abholer;
use OCA\MailArchiv\Abholung\Zeitbudget;
use OCA\MailArchiv\Db\Zeile;
use OCA\MailArchiv\Notification\Melder;
use OCA\MailArchiv\Service\Konfig;
use OCA\MailArchiv\Service\PostfachService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;

/**
 * Alle 5 Minuten: Paketgrenze durchsetzen, dann fällige Postfächer abholen (Zeitbudget 240 s mit Cron, 20 s mit
 * Webcron/AJAX). Ein Postfach läuft nie doppelt (Leihsperre in ma_postfach), der Job selbst auch nicht.
 * Tokens der Google- und Microsoft-Anmeldung erneuert OAuthService::token() bei jedem Lauf, wenn sie in weniger als
 * 2 Minuten ablaufen; ein vom Anbieter abgelehntes Refresh-Token meldet die Verwaltung als „neu anmelden“.
 *
 * @psalm-api
 */
class AbholJob extends TimedJob {
	public function __construct(
		ITimeFactory $zeit,
		private Abholer $abholer,
		private PostfachService $postfaecher,
		private Konfig $konfig,
		private Melder $melder,
	) {
		parent::__construct($zeit);
		$this->setInterval(300);
		$this->setTimeSensitivity(IJob::TIME_SENSITIVE);
		$this->setAllowParallelRuns(false);
	}

	#[\Override]
	protected function run(mixed $argument): void {
		$pausiert = $this->postfaecher->kontingentDurchsetzen();
		if ($pausiert['neu_pausiert'] > 0) {
			$this->melder->kontingent($pausiert['pausiert']);
		}
		if ($pausiert['neu_pausiert_anmeldung'] > 0) {
			$this->melder->kontoAnmeldungPausiert($pausiert['neu_pausiert_anmeldung']);
		} elseif ($pausiert['pausiert_anmeldung'] === 0) {
			// Plus wieder da (oder Postfach umgestellt): der Hinweis auf pausierte Postfächer stimmt nicht mehr
			$this->melder->zurueckziehen('konto_anmeldung', 'stand');
		}
		$budget = Zeitbudget::fuerJob($this->konfig->cronAktiv());
		foreach ($this->postfaecher->faellige($this->time->getTime()) as $id) {
			if ($budget->abgelaufen()) {
				break;
			}
			$vorher = $this->postfaecher->roh($id);
			$this->abholer->lauf($id, $budget, true, 'system');
			$nachher = $this->postfaecher->roh($id);
			if ($vorher === null || $nachher === null) {
				continue;
			}
			// Anmeldung abgelaufen oder widerrufen: eigene Meldung „neu anmelden“ (auch wenn das Postfach schon aus
			// einem anderen Grund im Fehler stand), sonst die allgemeine Fehlermeldung beim Wechsel in „fehler“
			$neuAnmelden = !PostfachService::neuAnmeldenIn($vorher) && PostfachService::neuAnmeldenIn($nachher);
			if ($neuAnmelden) {
				$this->melder->neuAnmelden($id, Zeile::str($nachher, 'name'));
			} elseif (Zeile::str($vorher, 'zustand') !== 'fehler' && Zeile::str($nachher, 'zustand') === 'fehler') {
				$this->melder->abholFehler($id, Zeile::str($nachher, 'name'));
			}
			if (Zeile::str($vorher, 'zustand') === 'fehler' && Zeile::str($nachher, 'zustand') === 'aktiv') {
				$this->melder->zurueckziehen('abholfehler', (string)$id);
				$this->melder->zurueckziehen('neu_anmelden', (string)$id);
			}
		}
	}
}
