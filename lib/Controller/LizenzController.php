<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.5.1 – erzeugt aus pakete/lizenz/php/Controller/LizenzController.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Controller;

use OCA\MailArchiv\Lizenz\Antwort;
use OCA\MailArchiv\Lizenz\Gratis;
use OCA\MailArchiv\Lizenz\Inhalte;
use OCA\MailArchiv\Lizenz\LizenzDienst;
use OCA\MailArchiv\Lizenz\LizenzFehler;
use OCA\MailArchiv\Lizenz\Meldungen;
use OCA\MailArchiv\Lizenz\Paket;
use OCA\MailArchiv\Lizenz\Uebersicht;
use OCA\MailArchiv\Settings\AdminSettings;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/**
 * Routen der Plus-Seite. Liegt in lib/Controller, weil Nextcloud Attribut-Routen nur dort sucht (Router::getAttributeRoutes).
 * ALLE nur für Admins und für delegierte Admins genau der Einstellungsseite der App (Nextcloud „Verwaltungsrechte
 * delegieren“, #[AuthorizedAdminSetting] mit lib/Settings/AdminSettings.php): Wer die App-Einstellungen verwalten darf,
 * darf auch den Schlüssel setzen und entfernen – sonst niemand. Delegieren lässt sich das nur, wenn AdminSettings
 * IDelegatedSettings umsetzt; sonst bleiben die Routen reinen Admins vorbehalten.
 * Bewusst ohne #[NoAdminRequired], #[SubAdminRequired], #[NoCSRFRequired], #[PublicPage].
 * Schreibende Routen verlangen zusätzlich die Passwortbestätigung (Nextcloud-Standard, 30 Minuten gültig).
 * Antworten enthalten nie den Schlüssel im Klartext.
 *
 * @psalm-api
 */
class LizenzController extends Controller {
	public function __construct(
		IRequest $request,
		private LizenzDienst $dienst,
		private Uebersicht $uebersicht,
		private Meldungen $meldungen,
		private ?Inhalte $inhalte = null,
	) {
		parent::__construct(Paket::APP_ID, $request);
	}

	/** @psalm-suppress InvalidArgument AdminSettings darf auch nur ISettings sein (dann ohne Delegation, siehe oben) */
	#[Gratis]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[FrontpageRoute(verb: 'GET', url: '/lizenz')]
	public function stand(): JSONResponse {
		return new JSONResponse($this->uebersicht->fuerAdmin());
	}

	/** @psalm-suppress InvalidArgument AdminSettings darf auch nur ISettings sein (dann ohne Delegation, siehe oben) */
	#[Gratis]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[FrontpageRoute(verb: 'POST', url: '/lizenz/schluessel')]
	#[PasswordConfirmationRequired]
	#[UserRateLimit(limit: 10, period: 600)]
	public function schluesselSetzen(#[\SensitiveParameter] string $schluessel = ''): JSONResponse {
		return $this->ausfuehren(fn () => $this->mitInhalten($this->dienst->schluesselSetzen($schluessel)));
	}

	/** @psalm-suppress InvalidArgument AdminSettings darf auch nur ISettings sein (dann ohne Delegation, siehe oben) */
	#[Gratis]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[FrontpageRoute(verb: 'POST', url: '/lizenz/test')]
	#[PasswordConfirmationRequired]
	#[UserRateLimit(limit: 5, period: 3600)]
	public function testStarten(): JSONResponse {
		return $this->ausfuehren(fn () => $this->mitInhalten($this->dienst->testStarten()));
	}

	/** @psalm-suppress InvalidArgument AdminSettings darf auch nur ISettings sein (dann ohne Delegation, siehe oben) */
	#[Gratis]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[FrontpageRoute(verb: 'POST', url: '/lizenz/pruefen')]
	#[UserRateLimit(limit: 1, period: 60)]
	public function pruefen(): JSONResponse {
		return $this->ausfuehren(fn () => $this->dienst->pruefen(true));
	}

	/**
	 * Gepflegte Inhaltspakete jetzt beim Lizenzserver holen („Jetzt aktualisieren“, höchstens 1 je Minute).
	 *
	 * @psalm-suppress InvalidArgument AdminSettings darf auch nur ISettings sein (dann ohne Delegation, siehe oben)
	 */
	#[Gratis]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[FrontpageRoute(verb: 'POST', url: '/lizenz/inhalte')]
	#[UserRateLimit(limit: 2, period: 60)]
	public function inhalteHolen(): JSONResponse {
		return $this->ausfuehren(function (): void {
			$fehler = null;
			foreach (array_keys($this->inhalte?->pakete() ?? []) as $paket) {
				try {
					$this->inhalte?->holen($paket, true);
				} catch (LizenzFehler $e) {
					$fehler ??= $e;
				}
			}
			if ($fehler !== null) {
				throw $fehler;
			}
		});
	}

	/** @psalm-suppress InvalidArgument AdminSettings darf auch nur ISettings sein (dann ohne Delegation, siehe oben) */
	#[Gratis]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[FrontpageRoute(verb: 'POST', url: '/lizenz/umzug')]
	#[PasswordConfirmationRequired]
	#[UserRateLimit(limit: 5, period: 3600)]
	public function umziehen(): JSONResponse {
		return $this->ausfuehren(fn () => $this->dienst->umziehen());
	}

	/** @psalm-suppress InvalidArgument AdminSettings darf auch nur ISettings sein (dann ohne Delegation, siehe oben) */
	#[Gratis]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[FrontpageRoute(verb: 'DELETE', url: '/lizenz/schluessel')]
	#[PasswordConfirmationRequired]
	public function entfernen(): JSONResponse {
		return $this->ausfuehren(function (): void {
			$this->dienst->entfernen();
			$this->meldungen->alleZurueckziehen();
		});
	}

	/**
	 * Nach Teststart oder neuem Schlüssel die Inhaltspakete gleich holen, statt auf den nächsten Hintergrundjob zu warten.
	 * Ein Fehler dabei ändert nichts am Ergebnis: Der Hintergrundjob versucht es wieder.
	 */
	private function mitInhalten(Antwort $antwort): Antwort {
		if ($antwort->gueltig) {
			try {
				$this->inhalte?->imHintergrund();
			} catch (\Throwable) {
				// der Hintergrundjob holt sie nach
			}
		}
		return $antwort;
	}

	/** @param \Closure(): (Antwort|null|void) $aktion */
	private function ausfuehren(\Closure $aktion): JSONResponse {
		try {
			$antwort = $aktion();
		} catch (LizenzFehler $e) {
			$this->meldungen->aktualisieren();
			return new JSONResponse(['fehler' => $e->grund, 'stand' => $this->uebersicht->fuerAdmin()], self::status($e->grund));
		}
		$this->meldungen->aktualisieren();
		return new JSONResponse([
			'fehler' => null,
			// Ablehnung durch den Server (test_verbraucht …), ohne dass sich der Stand ändert
			'abgelehnt' => $antwort instanceof Antwort && !$antwort->gueltig ? self::ablehnung($antwort) : null,
			'stand' => $this->uebersicht->fuerAdmin(),
		]);
	}

	/** Grund fürs UI; „test_verbraucht“ mit Hinweis „fortsetzen_max“ heißt: nur die Grenze fürs Fortsetzen ist erreicht. */
	public static function ablehnung(Antwort $antwort): ?string {
		if ($antwort->grund === 'test_verbraucht' && $antwort->hinweis === 'fortsetzen_max') {
			return 'test_fortsetzen_max';
		}
		return $antwort->grund;
	}

	/** @psalm-return 400|409|429|502|503 */
	public static function status(string $grund): int {
		return match ($grund) {
			'format', 'pruefzeichen', 'falsche_app' => Http::STATUS_BAD_REQUEST,
			'kein_schluessel', 'schluessel_vorhanden', 'ohne_plus', 'paket_unbekannt' => Http::STATUS_CONFLICT,
			'gedrosselt', 'server_429' => Http::STATUS_TOO_MANY_REQUESTS,
			'sodium_fehlt' => Http::STATUS_SERVICE_UNAVAILABLE,
			default => Http::STATUS_BAD_GATEWAY,
		};
	}
}
