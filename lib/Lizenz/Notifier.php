<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.0.0 – erzeugt aus pakete/lizenz/php/Notifier.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Lizenz;

use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

/**
 * Text der Lizenz-Benachrichtigungen (Meldungen). Daten kommen frisch aus Lizenz, nicht aus der Benachrichtigung.
 *
 * @psalm-api
 */
class Notifier implements INotifier {
	public function __construct(
		private IFactory $l10nFactory,
		private IURLGenerator $url,
		private IAppManager $appManager,
		private Lizenz $lizenz,
		private Speicher $speicher,
		private ITimeFactory $zeit,
	) {
	}

	#[\Override]
	public function getID(): string {
		return Paket::APP_ID . '-lizenz';
	}

	#[\Override]
	public function getName(): string {
		return $this->l10nFactory->get(Paket::APP_ID)->t('%s Plus', [$this->appName()]);
	}

	#[\Override]
	public function prepare(INotification $notification, string $languageCode): INotification {
		if ($notification->getApp() !== Paket::APP_ID || $notification->getObjectType() !== Meldungen::OBJEKT) {
			throw new UnknownNotificationException();
		}
		$l = $this->l10nFactory->get(Paket::APP_ID, $languageCode);
		$app = $this->appName();
		$jetzt = $this->zeit->getTime();
		switch ($notification->getSubject()) {
			case 'test_7':
			case 'test_1':
				$ende = $this->lizenz->gueltigBis() ?? $jetzt;
				$tage = max(1, (int)ceil(($ende - $jetzt) / 86400));
				$notification->setParsedSubject($l->n('%1$s Plus: your trial ends in %n day', '%1$s Plus: your trial ends in %n days', $tage, [$app]));
				$notification->setParsedMessage($l->t('Buy Plus and enter the key on the Plus settings page. Your data and settings stay as they are.'));
				break;
			case 'kulanz':
				$tage = max(3, (int)floor(($jetzt - ($this->speicher->letzterErfolg() ?: $jetzt)) / 86400));
				$frist = $this->lizenz->fristBis();
				$notification->setParsedSubject($l->n('%1$s Plus: our license server has not been reachable for %n day', '%1$s Plus: our license server has not been reachable for %n days', $tage, [$app]));
				$notification->setParsedMessage($l->t('Plus keeps working until %s. Please check that this Nextcloud can reach lizenz.nexthosting.net.', [$frist !== null ? $l->l('date', $frist) : '?']));
				break;
			case 'aus':
				$notification->setParsedSubject($l->t('%s Plus has ended', [$app]));
				$notification->setParsedMessage($l->t('Only the Plus features are switched off. All data stays readable and exportable.'));
				break;
			case 'belegt':
				$notification->setParsedSubject($l->t('%s Plus: this key is already used on another Nextcloud', [$app]));
				$notification->setParsedMessage($l->t('Open the Plus settings to move the license to this Nextcloud.'));
				break;
			default:
				throw new UnknownNotificationException();
		}
		$ziel = $this->url->linkToRouteAbsolute('settings.AdminSettings.index', ['section' => Paket::APP_ID]);
		$notification->setLink($ziel);
		$notification->setIcon($this->url->getAbsoluteURL($this->url->imagePath(Paket::APP_ID, 'app-dark.svg')));
		return $notification;
	}

	private function appName(): string {
		$info = $this->appManager->getAppInfo(Paket::APP_ID);
		$name = is_array($info) && isset($info['name']) && is_string($info['name']) ? $info['name'] : Paket::APP_ID;
		return $name;
	}
}
