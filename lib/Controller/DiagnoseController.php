<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.0.0 – erzeugt aus pakete/lizenz/php/Controller/DiagnoseController.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Controller;

use OCA\MailArchiv\Lizenz\Diagnose;
use OCA\MailArchiv\Lizenz\Gratis;
use OCA\MailArchiv\Lizenz\Paket;
use OCA\MailArchiv\Lizenz\Statistik;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Diagnosebericht und Schalter der anonymen Nutzungsstatistik. NUR für Nextcloud-Admins: bewusst ohne
 * #[AuthorizedAdminSetting] (keine Delegation), ohne #[NoAdminRequired], #[NoCSRFRequired], #[PublicPage] – Nextcloud
 * verlangt damit Admin-Rechte und das CSRF-Token. Der Bericht wird nur angezeigt, nie von hier gesendet.
 * Einschalten der Statistik verlangt die Passwortbestätigung (es geht dann etwas nach außen), Ausschalten nicht.
 *
 * @psalm-api
 */
class DiagnoseController extends Controller {
	public function __construct(
		IRequest $request,
		private Diagnose $diagnose,
		private Statistik $statistik,
	) {
		parent::__construct(Paket::APP_ID, $request);
	}

	#[Gratis]
	#[FrontpageRoute(verb: 'GET', url: '/diagnose/bericht')]
	#[UserRateLimit(limit: 20, period: 600)]
	public function bericht(): JSONResponse {
		return self::ohneCache(new JSONResponse(['bericht' => $this->diagnose->bericht()]));
	}

	#[Gratis]
	#[FrontpageRoute(verb: 'GET', url: '/diagnose/statistik')]
	public function statistik(): JSONResponse {
		return self::ohneCache(new JSONResponse($this->stand()));
	}

	/** Genau die Daten, die gesendet würden (Knopf „Beispiel ansehen“). */
	#[Gratis]
	#[FrontpageRoute(verb: 'GET', url: '/diagnose/statistik/beispiel')]
	#[UserRateLimit(limit: 30, period: 600)]
	public function beispiel(): JSONResponse {
		return self::ohneCache(new JSONResponse(['daten' => $this->statistik->daten()]));
	}

	#[Gratis]
	#[FrontpageRoute(verb: 'POST', url: '/diagnose/statistik/an')]
	#[PasswordConfirmationRequired]
	#[UserRateLimit(limit: 10, period: 3600)]
	public function einschalten(): JSONResponse {
		$this->statistik->einschalten();
		return new JSONResponse($this->stand());
	}

	#[Gratis]
	#[FrontpageRoute(verb: 'POST', url: '/diagnose/statistik/aus')]
	public function ausschalten(): JSONResponse {
		$this->statistik->ausschalten();
		return new JSONResponse($this->stand());
	}

	#[Gratis]
	#[FrontpageRoute(verb: 'POST', url: '/diagnose/statistik/kennung')]
	#[UserRateLimit(limit: 10, period: 3600)]
	public function neueKennung(): JSONResponse {
		$this->statistik->neueKennung();
		return new JSONResponse($this->stand());
	}

	/** @return array{an: bool, ziel: string, gesendet: string|null, fehler: string|null} */
	private function stand(): array {
		return $this->statistik->stand();
	}

	private static function ohneCache(JSONResponse $r): JSONResponse {
		$r->addHeader('Cache-Control', 'no-store');
		return $r;
	}
}
