<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.5.0 – erzeugt aus pakete/lizenz/php/Controller/HinweisController.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Controller;

use OCA\MailArchiv\Lizenz\Gratis;
use OCA\MailArchiv\Lizenz\Hinweise;
use OCA\MailArchiv\Lizenz\Paket;
use OCA\MailArchiv\Settings\AdminSettings;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Knöpfe der Test- und Bewertungskarte und der Schalter „Hinweise in dieser App“ (Beschluss Reichweite 19.12., 1.2).
 * Liegt in lib/Controller, weil Nextcloud Attribut-Routen nur dort sucht.
 *  - POST /hinweis/{art}/{aktion}: nur Nextcloud-Admins (keine Ausnahme-Attribute = Admin und CSRF-Token Pflicht),
 *    zusätzlich prüft Hinweise::istAdmin() selbst.
 *  - POST /lizenz/hinweise: wie die übrigen Plus-Routen für Admins und delegierte Admins der Einstellungsseite.
 *
 * @psalm-api
 */
class HinweisController extends Controller {
	public function __construct(
		IRequest $request,
		private Hinweise $hinweise,
	) {
		parent::__construct(Paket::APP_ID, $request);
	}

	#[Gratis]
	#[FrontpageRoute(verb: 'POST', url: '/hinweis/{art}/{aktion}')]
	#[UserRateLimit(limit: 30, period: 3600)]
	public function melden(string $art, string $aktion): JSONResponse {
		if (!$this->hinweise->istAdmin()) {
			return new JSONResponse(['fehler' => 'nur_admin'], Http::STATUS_FORBIDDEN);
		}
		try {
			$this->hinweise->melden($art, $aktion);
		} catch (\InvalidArgumentException) {
			return new JSONResponse(['fehler' => 'unbekannt'], Http::STATUS_BAD_REQUEST);
		}
		return new JSONResponse(['fehler' => null]);
	}

	/** @psalm-suppress InvalidArgument AdminSettings darf auch nur ISettings sein (dann ohne Delegation) */
	#[Gratis]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[FrontpageRoute(verb: 'POST', url: '/lizenz/hinweise')]
	#[UserRateLimit(limit: 30, period: 3600)]
	public function schalten(bool $an = true): JSONResponse {
		$this->hinweise->schalten($an);
		return new JSONResponse(['fehler' => null, 'an' => $this->hinweise->an()]);
	}
}
