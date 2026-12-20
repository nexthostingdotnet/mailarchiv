<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\OAuth;

use OCA\MailArchiv\Db\Zeile;
use OCA\MailArchiv\Service\GeheimnisService;
use OCA\MailArchiv\Service\Konfig;
use OCA\MailArchiv\Service\PostfachService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Http\Client\IClientService;
use OCP\IDBConnection;

/**
 * OAuth 2.0 für IMAP (SASL XOAUTH2):
 * - Microsoft 365 App-Zugang (Client-Credentials, IMAP.AccessAsApp): ein Zugang für alle Postfächer des Mandanten.
 * - Microsoft 365 Einzelanmeldung (Autorisierungscode + PKCE, IMAP.AccessAsUser.All offline_access).
 * - Google Workspace Dienstkonto mit domainweiter Delegierung (JWT RS256, Plus „google_dienstkonto“).
 * - Google Einzelanmeldung (Autorisierungscode + PKCE, Bereich https://mail.google.com/).
 * Die App-Registrierung legt der Kunde in seinem eigenen Mandanten bzw. Cloud-Projekt an – Tokens laufen nie über uns.
 * Token-Adressen stehen fest im Code; nur config.php „mailarchiv.test_oauth“ kann sie für Attrappen umbiegen.
 */
class OAuthService {
	public const MS_SCOPE_APP = 'https://outlook.office365.com/.default';
	/**
	 * Delegierter Bereich für IMAP, so wie ihn Microsoft dokumentiert (gilt auch für Outlook.com; learn.microsoft.com,
	 * „Authenticate an IMAP, POP or SMTP connection using OAuth“). Bis 0.7.x stand hier outlook.office365.com: Tokens aus
	 * diesen Anmeldungen werden mit ihrem alten Bereich erneuert (MS_SCOPE_NUTZER_BIS_07), damit sie weiterlaufen.
	 */
	public const MS_SCOPE_NUTZER = 'https://outlook.office.com/IMAP.AccessAsUser.All offline_access';
	public const MS_SCOPE_NUTZER_BIS_07 = 'https://outlook.office365.com/IMAP.AccessAsUser.All offline_access';
	public const GOOGLE_SCOPE = 'https://mail.google.com/';
	/**
	 * Fehlercodes des Token-Endpunkts (RFC 6749 5.2, OpenID Connect), bei denen das Refresh-Token nicht mehr gilt und
	 * nur eine neue Anmeldung hilft. Google und Microsoft melden ein abgelaufenes oder widerrufenes Token als invalid_grant.
	 */
	public const NEU_ANMELDEN = ['invalid_grant', 'interaction_required', 'consent_required', 'login_required'];

	public function __construct(
		private IDBConnection $db,
		private GeheimnisService $geheimnis,
		private IClientService $http,
		private Konfig $konfig,
		private PostfachService $postfaecher,
		private ITimeFactory $zeit,
	) {
	}

	// ----- Verbindungen (ma_oauth) -----

	/** @return list<array<string, mixed>> ohne Geheimnisse */
	public function verbindungen(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ma_oauth')->orderBy('id');
		$aus = [];
		foreach (Zeile::alle($qb->executeQuery()) as $z) {
			$dk = $this->geheimnis->entschluesseln(Zeile::strOderNull($z, 'dienstkonto'));
			$aus[] = [
				'id' => Zeile::int($z, 'id'),
				'anbieter' => Zeile::str($z, 'anbieter'),
				'name' => Zeile::str($z, 'name'),
				'mandant' => Zeile::str($z, 'mandant'),
				'client_id' => Zeile::str($z, 'client_id'),
				'geheimnis_gesetzt' => Zeile::str($z, 'client_geheimnis') !== '',
				'dienstkonto' => isset($dk['client_email']) && is_string($dk['client_email']) ? $dk['client_email'] : null,
			];
		}
		return $aus;
	}

	/** @return array<string, mixed>|null */
	private function verbindung(int $id): ?array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ma_oauth')->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		return Zeile::eine($qb->executeQuery());
	}

	/**
	 * @param array<array-key, mixed> $d anbieter (microsoft|google), name, mandant, client_id, client_geheimnis, dienstkonto (JSON-Text)
	 */
	public function verbindungSpeichern(?int $id, array $d): int {
		$anbieter = is_string($d['anbieter'] ?? null) ? $d['anbieter'] : '';
		if (!in_array($anbieter, ['microsoft', 'google'], true)) {
			throw new \InvalidArgumentException('anbieter');
		}
		$name = is_string($d['name'] ?? null) ? mb_substr(trim($d['name']), 0, 128) : '';
		if ($name === '') {
			throw new \InvalidArgumentException('name');
		}
		$mandant = is_string($d['mandant'] ?? null) ? trim($d['mandant']) : '';
		$clientId = is_string($d['client_id'] ?? null) ? trim($d['client_id']) : '';
		if ($anbieter === 'microsoft' && preg_match('/^[A-Za-z0-9.-]{1,128}$/', $mandant) !== 1) {
			throw new \InvalidArgumentException('mandant');
		}
		if ($clientId !== '' && preg_match('/^[A-Za-z0-9._-]{1,255}$/', $clientId) !== 1) {
			throw new \InvalidArgumentException('client_id');
		}
		$werte = ['anbieter' => $anbieter, 'name' => $name, 'mandant' => $mandant === '' ? null : $mandant, 'client_id' => $clientId === '' ? null : $clientId];
		if (is_string($d['client_geheimnis'] ?? null) && $d['client_geheimnis'] !== '') {
			$werte['client_geheimnis'] = $this->geheimnis->verschluesseln(['geheimnis' => $d['client_geheimnis']]);
			$werte['token'] = null;
		}
		if ($anbieter === 'google' && is_string($d['dienstkonto'] ?? null) && trim($d['dienstkonto']) !== '') {
			$j = json_decode($d['dienstkonto'], true);
			if (!is_array($j) || ($j['type'] ?? '') !== 'service_account' || !is_string($j['client_email'] ?? null) || !is_string($j['private_key'] ?? null)
				|| openssl_pkey_get_private($j['private_key']) === false) {
				throw new \InvalidArgumentException('dienstkonto');
			}
			$werte['dienstkonto'] = $this->geheimnis->verschluesseln(['client_email' => $j['client_email'], 'private_key' => $j['private_key']]);
		}
		$qb = $this->db->getQueryBuilder();
		if ($id === null) {
			$qb->insert('ma_oauth');
			foreach ($werte as $k => $v) {
				$qb->setValue($k, $qb->createNamedParameter($v));
			}
			$qb->setValue('erstellt', $qb->createNamedParameter($this->zeit->getTime(), IQueryBuilder::PARAM_INT));
			$qb->executeStatement();
			return $qb->getLastInsertId();
		}
		$qb->update('ma_oauth');
		foreach ($werte as $k => $v) {
			$qb->set($k, $qb->createNamedParameter($v));
		}
		$qb->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
		return $id;
	}

	public function verbindungLoeschen(int $id): bool {
		foreach ($this->postfaecher->alleRoh() as $p) {
			if (Zeile::intOderNull($p, 'oauth_id') === $id) {
				return false;
			}
		}
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ma_oauth')->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
		return true;
	}

	// ----- Token für ein Postfach -----

	/** Gültiges Zugriffstoken für das Postfach (holt oder erneuert bei Bedarf). */
	public function token(int $postfachId): string {
		$p = $this->postfaecher->roh($postfachId) ?? throw new OAuthFehler('postfach');
		$auth = Zeile::str($p, 'auth_art');
		$v = $this->verbindung(Zeile::int($p, 'oauth_id')) ?? throw new OAuthFehler('verbindung_fehlt');
		$jetzt = $this->zeit->getTime();
		// Geheimnis der Verbindung entfernt (occ mailarchiv:zugangsdaten-entfernen): klar melden statt beim Anbieter scheitern
		if (($auth === 'ms_app' && Zeile::str($v, 'client_geheimnis') === '') || ($auth === 'google_dienst' && Zeile::str($v, 'dienstkonto') === '')) {
			throw new OAuthFehler('zugang_fehlt');
		}
		if ($auth === 'ms_app') {
			$cache = $this->geheimnis->entschluesseln(Zeile::strOderNull($v, 'token'));
			$a = $cache['access'] ?? null;
			if (is_string($a) && Zeile::int($v, 'token_ablauf') > $jetzt + 120) {
				return $a;
			}
			$antwort = $this->tokenAnfrage($this->msBasis() . '/' . rawurlencode(Zeile::str($v, 'mandant')) . '/oauth2/v2.0/token', [
				'grant_type' => 'client_credentials',
				'client_id' => Zeile::str($v, 'client_id'),
				'client_secret' => $this->clientGeheimnis($v),
				'scope' => self::MS_SCOPE_APP,
			]);
			$this->tokenCacheSetzen(Zeile::int($v, 'id'), $antwort['access_token'], $jetzt + $antwort['expires_in']);
			return $antwort['access_token'];
		}
		$g = $this->postfaecher->geheimnis($postfachId);
		$a = $g['access'] ?? null;
		$ab = $g['ablauf'] ?? null;
		if (is_string($a) && is_int($ab) && $ab > $jetzt + 120) {
			return $a;
		}
		if ($auth === 'google_dienst') {
			$dk = $this->geheimnis->entschluesseln(Zeile::strOderNull($v, 'dienstkonto'));
			$e = $dk['client_email'] ?? null;
			$k = $dk['private_key'] ?? null;
			$email = is_string($e) ? $e : '';
			$schluessel = is_string($k) ? $k : '';
			$antwort = $this->tokenAnfrage($this->googleToken(), [
				'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
				'assertion' => Jwt::googleDienstkonto($email, $schluessel, Zeile::str($p, 'benutzer'), self::GOOGLE_SCOPE, $this->googleToken(), $jetzt),
			]);
			$this->postfaecher->geheimnisSetzen($postfachId, ['access' => $antwort['access_token'], 'ablauf' => $jetzt + $antwort['expires_in']]);
			return $antwort['access_token'];
		}
		if ($auth === 'ms_nutzer' || $auth === 'google_nutzer') {
			$refresh = $g['refresh'] ?? null;
			$refresh = is_string($refresh) ? $refresh : '';
			if ($refresh === '') {
				throw new OAuthFehler('anmeldung_noetig');
			}
			$ms = $auth === 'ms_nutzer';
			$parameter = [
				'grant_type' => 'refresh_token',
				'client_id' => Zeile::str($v, 'client_id'),
				'client_secret' => $this->clientGeheimnis($v),
				'refresh_token' => $refresh,
			];
			$scope = $g['scope'] ?? null;
			$scope = is_string($scope) && in_array($scope, [self::MS_SCOPE_NUTZER, self::MS_SCOPE_NUTZER_BIS_07], true) ? $scope : self::MS_SCOPE_NUTZER_BIS_07;
			if ($ms) {
				$parameter['scope'] = $scope;
			}
			try {
				$antwort = $this->tokenAnfrage($ms ? $this->msBasis() . '/' . rawurlencode(Zeile::str($v, 'mandant')) . '/oauth2/v2.0/token' : $this->googleToken(), $parameter);
			} catch (OAuthFehler $e) {
				// Abgelaufen, widerrufen, Passwort geändert, neue Zustimmung nötig: heilt nicht von selbst, jemand muss
				// sich neu anmelden (Meldung am Postfach und Benachrichtigung an die Verwalter, AbholJob)
				if ($e->getMessage() === 'token' && in_array($e->anbieterCode, self::NEU_ANMELDEN, true)) {
					throw new OAuthFehler('anmeldung_noetig', $e->anbieterCode);
				}
				throw $e;
			}
			$neu = [
				'access' => $antwort['access_token'],
				'ablauf' => $jetzt + $antwort['expires_in'],
				'refresh' => $antwort['refresh_token'] ?? $refresh,
			];
			if ($ms) {
				$neu['scope'] = $scope;
			}
			$this->postfaecher->geheimnisSetzen($postfachId, $neu);
			return $antwort['access_token'];
		}
		throw new OAuthFehler('auth_art');
	}

	// ----- Einzelanmeldung (Autorisierungscode + PKCE) -----

	/**
	 * Anmeldeadresse beim Anbieter. $state und $verifier hält der Controller in der Sitzung des Verwalters.
	 */
	public function anmeldeAdresse(int $postfachId, string $rueckleitung, string $state, string $verifier): string {
		$p = $this->postfaecher->roh($postfachId) ?? throw new OAuthFehler('postfach');
		$v = $this->verbindung(Zeile::int($p, 'oauth_id')) ?? throw new OAuthFehler('verbindung_fehlt');
		$challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
		$ms = Zeile::str($p, 'auth_art') === 'ms_nutzer';
		$q = [
			'client_id' => Zeile::str($v, 'client_id'),
			'response_type' => 'code',
			'redirect_uri' => $rueckleitung,
			'scope' => $ms ? self::MS_SCOPE_NUTZER : self::GOOGLE_SCOPE,
			'state' => $state,
			'code_challenge' => $challenge,
			'code_challenge_method' => 'S256',
			'login_hint' => Zeile::str($p, 'benutzer'),
		];
		if ($ms) {
			$q['response_mode'] = 'query';
			return $this->msBasis() . '/' . rawurlencode(Zeile::str($v, 'mandant')) . '/oauth2/v2.0/authorize?' . http_build_query($q);
		}
		$q['access_type'] = 'offline';
		$q['prompt'] = 'consent';
		return $this->googleAuth() . '?' . http_build_query($q);
	}

	public function codeEinloesen(int $postfachId, string $code, string $rueckleitung, string $verifier): void {
		$p = $this->postfaecher->roh($postfachId) ?? throw new OAuthFehler('postfach');
		$v = $this->verbindung(Zeile::int($p, 'oauth_id')) ?? throw new OAuthFehler('verbindung_fehlt');
		$ms = Zeile::str($p, 'auth_art') === 'ms_nutzer';
		$parameter = [
			'grant_type' => 'authorization_code',
			'client_id' => Zeile::str($v, 'client_id'),
			'client_secret' => $this->clientGeheimnis($v),
			'code' => $code,
			'redirect_uri' => $rueckleitung,
			'code_verifier' => $verifier,
		];
		if ($ms) {
			$parameter['scope'] = self::MS_SCOPE_NUTZER;
		}
		$a = $this->tokenAnfrage($ms ? $this->msBasis() . '/' . rawurlencode(Zeile::str($v, 'mandant')) . '/oauth2/v2.0/token' : $this->googleToken(), $parameter);
		if (!isset($a['refresh_token'])) {
			throw new OAuthFehler('kein_refresh_token');
		}
		$neu = [
			'access' => $a['access_token'],
			'ablauf' => $this->zeit->getTime() + $a['expires_in'],
			'refresh' => $a['refresh_token'],
		];
		if ($ms) {
			$neu['scope'] = self::MS_SCOPE_NUTZER;
		}
		$this->postfaecher->geheimnisSetzen($postfachId, $neu);
	}

	// ----- Hilfen -----

	/** @param array<string, mixed> $v */
	private function clientGeheimnis(array $v): string {
		$g = $this->geheimnis->entschluesseln(Zeile::strOderNull($v, 'client_geheimnis'));
		$w = $g['geheimnis'] ?? null;
		return is_string($w) ? $w : '';
	}

	private function tokenCacheSetzen(int $verbindungId, #[\SensitiveParameter] string $token, int $ablauf): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update('ma_oauth')
			->set('token', $qb->createNamedParameter($this->geheimnis->verschluesseln(['access' => $token])))
			->set('token_ablauf', $qb->createNamedParameter($ablauf, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($verbindungId, IQueryBuilder::PARAM_INT)))->executeStatement();
	}

	private function msBasis(): string {
		return $this->konfig->testOAuthBasis('microsoft') ?? 'https://login.microsoftonline.com';
	}

	private function googleToken(): string {
		$t = $this->konfig->testOAuthBasis('google');
		return $t === null ? 'https://oauth2.googleapis.com/token' : $t . '/token';
	}

	private function googleAuth(): string {
		$t = $this->konfig->testOAuthBasis('google');
		return $t === null ? 'https://accounts.google.com/o/oauth2/v2/auth' : $t . '/auth';
	}

	/**
	 * @param array<string, string> $parameter
	 * @return array{access_token: string, expires_in: int, refresh_token?: string}
	 */
	private function tokenAnfrage(string $url, #[\SensitiveParameter] array $parameter): array {
		$test = $this->konfig->testOAuthBasis('microsoft') !== null || $this->konfig->testOAuthBasis('google') !== null;
		try {
			$r = $this->http->newClient()->post($url, [
				'form_params' => $parameter,
				'timeout' => 20,
				'allow_redirects' => false,
				'http_errors' => false,
				'nextcloud' => ['allow_local_address' => $test],
			]);
		} catch (\Throwable $e) {
			throw new OAuthFehler('netz');
		}
		$body = $r->getBody();
		$j = json_decode(is_resource($body) ? (string)stream_get_contents($body) : (string)$body, true);
		if (!is_array($j)) {
			throw new OAuthFehler('antwort');
		}
		if ($r->getStatusCode() !== 200 || !is_string($j['access_token'] ?? null)) {
			$fehler = is_string($j['error'] ?? null) ? $j['error'] : 'http_' . $r->getStatusCode();
			throw new OAuthFehler('token', preg_replace('/[^a-z0-9_]/i', '', $fehler) ?? '');
		}
		$aus = ['access_token' => $j['access_token'], 'expires_in' => is_numeric($j['expires_in'] ?? null) ? max(60, (int)$j['expires_in']) : 3600];
		if (is_string($j['refresh_token'] ?? null)) {
			$aus['refresh_token'] = $j['refresh_token'];
		}
		return $aus;
	}
}
