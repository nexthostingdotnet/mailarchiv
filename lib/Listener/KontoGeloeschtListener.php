<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Listener;

use OCA\MailArchiv\AppInfo\Application;
use OCA\MailArchiv\Datei\DateiKonfig;
use OCA\MailArchiv\Service\ProtokollService;
use OCA\MailArchiv\Service\ZugriffService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Group\Events\GroupDeletedEvent;
use OCP\IAppConfig;
use OCP\User\Events\UserDeletedEvent;

/**
 * Gelöschte Nutzer und Gruppen verlieren ihre Zuweisungen, Journal-Kennungen und laufenden Einsichten. Ein später
 * angelegtes Konto oder eine Gruppe mit derselben ID erbt so keinen Zugriff auf archivierte Mails oder Dateien
 * (Dateiarchiv-Gruppe, Eingangsordner des Kontos).
 *
 * @template-implements IEventListener<Event>
 */
class KontoGeloeschtListener implements IEventListener {
	public function __construct(
		private ZugriffService $zugriff,
		private ProtokollService $protokoll,
		private IAppConfig $appConfig,
		private DateiKonfig $dateiKonfig,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if ($event instanceof UserDeletedEvent) {
			$uid = $event->getUser()->getUID();
			$n = $this->zugriff->nutzerEntfernt($uid);
			$ordner = $this->dateiKonfig->nutzerEntfernt($uid);
			if ($n > 0 || $ordner > 0) {
				$this->protokoll->schreiben('nutzer_entfernt', 'system', null, ['nutzer' => $uid, 'eintraege' => $n, 'eingangsordner' => $ordner]);
			}
		} elseif ($event instanceof GroupDeletedEvent) {
			$gid = $event->getGroup()->getGID();
			$n = $this->zugriff->gruppeEntfernt($gid);
			// Revisor-Gruppe gelöscht: Einstellung leeren. Sonst bekäme eine neu angelegte Gruppe gleichen Namens
			// (z. B. von einem Gruppen-Admin) die Revisor-Rechte (Sicherheit-3, Rest von Nr. 22).
			$revisor = $this->appConfig->getValueString(Application::APP_ID, 'revisor_gruppe', '');
			$warRevisor = $revisor !== '' && $revisor === $gid;
			if ($warRevisor) {
				$this->appConfig->setValueString(Application::APP_ID, 'revisor_gruppe', '');
			}
			$warDatei = $this->dateiKonfig->gruppeEntfernt($gid);
			if ($n > 0 || $warRevisor || $warDatei) {
				$this->protokoll->schreiben('gruppe_entfernt', 'system', null, ['gruppe' => $gid, 'eintraege' => $n, 'revisor_gruppe' => $warRevisor, 'datei_gruppe' => $warDatei]);
			}
		}
	}
}
