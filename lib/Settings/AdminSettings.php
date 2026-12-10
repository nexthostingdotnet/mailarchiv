<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Settings;

use OCA\MailArchiv\AppInfo\Application;
use OCA\MailArchiv\Lizenz\Lizenz;
use OCA\MailArchiv\Lizenz\Uebersicht;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\Settings\IDelegatedSettings;
use OCP\Util;

/**
 * Verwaltung des Mail-Archivs im eigenen Abschnitt. Admins und – über „Verwaltungsrechte delegieren“ – eine Gruppe
 * Archivverwalter sehen sie (IDelegatedSettings; die API prüft dasselbe per AuthorizedAdminSetting).
 * Die Plus-Seite (Lizenzschlüssel) sehen beide; die Lizenz-Routen erlauben dieselben Personen (AuthorizedAdminSetting).
 *
 * @psalm-api
 */
class AdminSettings implements IDelegatedSettings {
	public function __construct(
		private IInitialState $initialState,
		private Uebersicht $uebersicht,
		private Lizenz $lizenz,
		private IURLGenerator $url,
		private IUserSession $sitzung,
		private \OCP\IGroupManager $gruppen,
		private IL10N $l,
	) {
	}

	#[\Override]
	public function getForm(): TemplateResponse {
		$uid = $this->sitzung->getUser()?->getUID() ?? '';
		$admin = $uid !== '' && $this->gruppen->isAdmin($uid);
		// Plus-Seite: Stand (ohne Klartext-Schlüssel) für alle, die diese Seite sehen dürfen – Admins und delegierte
		// Archivverwalter –, dazu der Kurzstand „lizenz“
		$this->initialState->provideInitialState('plus', $this->uebersicht->fuerAdmin());
		$this->uebersicht->bereitstellen($this->initialState);
		$plus = [];
		foreach (['postfaecher', 'google_dienstkonto', 'journal', 'anhang_volltext', 'fristen', 'halt', 'pruefer', 'pruefexport', 'revision', 'anker', 'vorlagen'] as $f) {
			$plus[$f] = $this->lizenz->hat($f);
		}
		$this->initialState->provideInitialState('verwaltung', [
			'admin' => $admin,
			'plus' => $plus,
			'app_url' => $this->url->linkToRouteAbsolute('mailarchiv.seite.index'),
		]);
		Util::addScript(Application::APP_ID, Application::APP_ID . '-einstellungen');
		Util::addStyle(Application::APP_ID, Application::APP_ID . '-einstellungen');
		return new TemplateResponse(Application::APP_ID, 'einstellungen', [], TemplateResponse::RENDER_AS_BLANK);
	}

	#[\Override]
	public function getSection(): string {
		return Application::APP_ID;
	}

	#[\Override]
	public function getPriority(): int {
		return 10;
	}

	#[\Override]
	public function getName(): ?string {
		return $this->l->t('Mail archive administration');
	}

	#[\Override]
	public function getAuthorizedAppConfig(): array {
		return [];
	}
}
