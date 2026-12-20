<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Controller;

use OCA\MailArchiv\AppInfo\Application;
use OCA\MailArchiv\Db\Zeile;
use OCA\MailArchiv\Lizenz\Gratis;
use OCA\MailArchiv\Notification\Melder;
use OCA\MailArchiv\OAuth\OAuthFehler;
use OCA\MailArchiv\OAuth\OAuthService;
use OCA\MailArchiv\Service\PostfachService;
use OCA\MailArchiv\Service\ProtokollService;
use OCA\MailArchiv\Settings\AdminSettings;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\IRequest;
use OCP\ISession;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\Security\ISecureRandom;

/**
 * Einzelanmeldung (Microsoft/Google, Autorisierungscode + PKCE) für ein Postfach. state und Verifier liegen in der
 * Sitzung des Verwalters; die Rückkehr wird nur mit passendem state angenommen. Nur für Archivverwalter.
 * Start nur per POST mit Requesttoken. Die Rückkehr ist ein GET ohne CSRF-Token, weil der Anbieter per Weiterleitung
 * zurückkommt; Schutz über state (zufällig, einmalig).
 * Plus „konto_anmeldung“ (ab 0.8.0): ohne Plus nur für Postfächer mit Bestandsschutz (vor 0.8.0 so angelegt), damit
 * eine abgelaufene Anmeldung erneuert werden kann. Die Prüfung sitzt in beiden Schritten.
 *
 * @psalm-api
 */
class OAuthController extends Controller {
	private const SITZUNG = 'mailarchiv_oauth';

	public function __construct(
		IRequest $request,
		private OAuthService $oauth,
		private PostfachService $postfaecher,
		private ProtokollService $protokoll,
		private ISession $sitzung,
		private IUserSession $nutzer,
		private IURLGenerator $url,
		private ISecureRandom $zufall,
		private Melder $melder,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	private function zurueck(string $ergebnis): RedirectResponse {
		return new RedirectResponse($this->url->linkToRouteAbsolute('settings.AdminSettings.index', ['section' => Application::APP_ID]) . '?oauth=' . $ergebnis);
	}

	/**
	 * Anmeldung beginnen: POST mit Requesttoken (Sicherheit-6 Nr. 153). Ein fremder Link oder ein eingebettetes Bild
	 * kann so den state in der Sitzung nicht überschreiben. Antwort ist die Adresse beim Anbieter; die Seite leitet
	 * selbst dorthin weiter (ein Formular-POST mit Weiterleitung zum Anbieter verbietet die CSP mit form-action).
	 */
	#[Gratis]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[UserRateLimit(limit: 20, period: 600)]
	#[FrontpageRoute(verb: 'POST', url: '/oauth/{id}/start', requirements: ['id' => '\d+'])]
	public function start(int $id): JSONResponse {
		$p = $this->postfaecher->roh($id);
		if ($p === null || !in_array(Zeile::str($p, 'auth_art'), ['ms_nutzer', 'google_nutzer'], true)) {
			return new JSONResponse(['fehler' => 'auth_art'], Http::STATUS_BAD_REQUEST);
		}
		if (!$this->postfaecher->anmeldungErlaubt($p)) {
			return new JSONResponse(['fehler' => 'plus_noetig', 'funktion' => 'konto_anmeldung'], Http::STATUS_FORBIDDEN);
		}
		$state = $this->zufall->generate(32, ISecureRandom::CHAR_ALPHANUMERIC);
		$verifier = $this->zufall->generate(64, ISecureRandom::CHAR_ALPHANUMERIC);
		try {
			$adresse = $this->oauth->anmeldeAdresse($id, $this->rueckleitung(), $state, $verifier);
		} catch (OAuthFehler $e) {
			return new JSONResponse(['fehler' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
		$this->sitzung->set(self::SITZUNG, json_encode(['state' => $state, 'verifier' => $verifier, 'postfach' => $id, 'zeit' => time()]));
		return new JSONResponse(['adresse' => $adresse]);
	}

	private function rueckleitung(): string {
		return $this->url->linkToRouteAbsolute('mailarchiv.oauth.rueckkehr');
	}

	#[Gratis]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[NoCSRFRequired]
	#[UserRateLimit(limit: 20, period: 600)]
	#[FrontpageRoute(verb: 'GET', url: '/oauth/rueckkehr')]
	public function rueckkehr(string $state = '', string $code = '', string $error = ''): RedirectResponse {
		$roh = $this->sitzung->get(self::SITZUNG);
		$this->sitzung->remove(self::SITZUNG);
		$s = is_string($roh) ? json_decode($roh, true) : null;
		if (!is_array($s) || !is_string($s['state'] ?? null) || !hash_equals($s['state'], $state) || (int)($s['zeit'] ?? 0) < time() - 900) {
			return $this->zurueck('fehler');
		}
		if ($error !== '' || $code === '') {
			return $this->zurueck('abgebrochen');
		}
		$id = (int)($s['postfach'] ?? 0);
		$p = $this->postfaecher->roh($id);
		if ($p === null || !in_array(Zeile::str($p, 'auth_art'), ['ms_nutzer', 'google_nutzer'], true)) {
			return $this->zurueck('fehler');
		}
		// Plus kann zwischen Start und Rückkehr geendet haben
		if (!$this->postfaecher->anmeldungErlaubt($p)) {
			return $this->zurueck('plus');
		}
		try {
			$this->oauth->codeEinloesen($id, $code, $this->rueckleitung(), (string)($s['verifier'] ?? ''));
		} catch (OAuthFehler) {
			return $this->zurueck('fehler');
		}
		$this->protokoll->schreiben('oauth_anmeldung', $this->nutzer->getUser()?->getUID() ?? '', null, ['postfach' => $id]);
		$this->postfaecher->aendern($id, [], $this->nutzer->getUser()?->getUID() ?? '');
		// „Neu anmelden“ ist erledigt: Benachrichtigungen dazu zurückziehen
		$this->melder->zurueckziehen('neu_anmelden', (string)$id);
		$this->melder->zurueckziehen('abholfehler', (string)$id);
		return $this->zurueck('ok');
	}
}
