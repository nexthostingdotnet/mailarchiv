<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Controller;

use OCA\MailArchiv\AppInfo\Application;
use OCA\MailArchiv\Lizenz\Gratis;
use OCA\MailArchiv\Lizenz\Hinweise;
use OCA\MailArchiv\Lizenz\Uebersicht;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\ContentSecurityPolicy;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\IRequest;
use OCP\Util;

/**
 * Seite der App für angemeldete Nutzer. Daten lädt die Oberfläche über die Archiv-API.
 * Die CSP erlaubt Rahmen mit srcdoc (HTML-Mails im abgeschotteten iframe ohne Skripte).
 *
 * @psalm-api
 */
class SeiteController extends Controller {
	public function __construct(
		IRequest $request,
		private IInitialState $initialState,
		private Uebersicht $uebersicht,
		private Hinweise $hinweise,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[Gratis]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/')]
	public function index(): TemplateResponse {
		$this->uebersicht->bereitstellen($this->initialState);
		// Test- oder Bewertungskarte (nur Admins, höchstens eine je Aufruf; Beschluss Reichweite 19.12.)
		$this->hinweise->bereitstellen($this->initialState);
		Util::addScript(Application::APP_ID, Application::APP_ID . '-main');
		Util::addStyle(Application::APP_ID, Application::APP_ID . '-main');
		$r = new TemplateResponse(Application::APP_ID, 'main');
		$csp = new ContentSecurityPolicy();
		$csp->addAllowedFrameDomain("'self'");
		$r->setContentSecurityPolicy($csp);
		return $r;
	}
}
