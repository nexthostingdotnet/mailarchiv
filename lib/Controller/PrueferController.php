<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Controller;

use OCA\MailArchiv\AppInfo\Application;
use OCA\MailArchiv\Datei\DateiAnker;
use OCA\MailArchiv\Datei\DateiExport;
use OCA\MailArchiv\Datei\DateiService;
use OCA\MailArchiv\Db\Zeile;
use OCA\MailArchiv\Export\ExportService;
use OCA\MailArchiv\Http\StromAntwort;
use OCA\MailArchiv\Lizenz\Gratis;
use OCA\MailArchiv\Service\MailService;
use OCA\MailArchiv\Service\ProtokollService;
use OCA\MailArchiv\Service\PrueferService;
use OCA\MailArchiv\Service\SucheService;
use OCA\MailArchiv\Service\Umfang;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\ContentSecurityPolicy;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Http\Template\PublicTemplateResponse;
use OCP\AppFramework\Services\IInitialState;
use OCP\IRequest;
use OCP\ISession;
use OCP\Util;

/**
 * Prüferzugang ohne Nextcloud-Konto (/apps/mailarchiv/p/{token}): Anmeldung mit Passwort, danach Suche und Lesen im
 * Umfang des Zugangs, nur lesend. Jede Anfrage prüft: Token gültig, nicht gesperrt, nicht abgelaufen, Sitzung gehört
 * genau zu diesem Zugang. Falsche Passwörter: Brute-Force-Bremse von Nextcloud plus Sperre nach 10 Fehlversuchen.
 *
 * @psalm-api
 */
class PrueferController extends Controller {
	private const SITZUNG = 'mailarchiv_pruefer_';

	public function __construct(
		IRequest $request,
		private PrueferService $pruefer,
		private SucheService $suche,
		private MailService $mails,
		private ExportService $export,
		private ISession $sitzung,
		private IInitialState $initialState,
		private DateiService $dateien,
		private DateiExport $dateiExport,
		private DateiAnker $dateiAnker,
		private ProtokollService $protokoll,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	private function schluessel(string $token): string {
		return self::SITZUNG . substr(hash('sha256', $token), 0, 32);
	}

	/** @return array{0: array<string, mixed>, 1: Umfang}|null */
	private function angemeldet(string $token): ?array {
		$z = $this->pruefer->zuToken($token);
		if ($z === null) {
			return null;
		}
		$id = $this->sitzung->get($this->schluessel($token));
		if (!is_int($id) || $id !== Zeile::int($z, 'id')) {
			return null;
		}
		return [$z, $this->pruefer->umfang($z)];
	}

	#[Gratis]
	#[PublicPage]
	#[NoCSRFRequired]
	#[BruteForceProtection(action: 'mailarchiv_pruefer')]
	#[AnonRateLimit(limit: 60, period: 600)]
	#[FrontpageRoute(verb: 'GET', url: '/p/{token}')]
	public function seite(string $token): Response {
		$z = $this->pruefer->zuToken($token);
		if ($z === null) {
			$r = new PublicTemplateResponse(Application::APP_ID, 'pruefer', ['ungueltig' => true]);
			$r->setStatus(Http::STATUS_NOT_FOUND);
			$r->throttle(['token' => 'ungueltig']);
			return $r;
		}
		$this->initialState->provideInitialState('pruefer', [
			'token' => $token,
			'name' => Zeile::str($z, 'name'),
			'gueltig_bis' => Zeile::int($z, 'gueltig_bis'),
			'darf_export' => Zeile::int($z, 'darf_export') === 1,
			'angemeldet' => $this->angemeldet($token) !== null,
			'dateien' => $this->pruefer->dateiUmfang($z) !== null,
		]);
		Util::addScript(Application::APP_ID, Application::APP_ID . '-pruefer');
		Util::addStyle(Application::APP_ID, Application::APP_ID . '-pruefer');
		$r = new PublicTemplateResponse(Application::APP_ID, 'pruefer', ['ungueltig' => false]);
		$r->setHeaderTitle('Mail Archive');
		$r->setFooterVisible(false);
		$csp = new ContentSecurityPolicy();
		$csp->addAllowedFrameDomain("'self'");
		$r->setContentSecurityPolicy($csp);
		return $r;
	}

	#[Gratis]
	#[PublicPage]
	#[BruteForceProtection(action: 'mailarchiv_pruefer')]
	#[AnonRateLimit(limit: 20, period: 600)]
	#[FrontpageRoute(verb: 'POST', url: '/p/{token}/anmelden')]
	public function anmelden(string $token, #[\SensitiveParameter] string $passwort = ''): JSONResponse {
		$r = $this->pruefer->anmelden($token, $passwort);
		if (!is_int($r)) {
			$a = new JSONResponse(['fehler' => $r], Http::STATUS_FORBIDDEN);
			$a->throttle(['token' => substr(hash('sha256', $token), 0, 16)]);
			return $a;
		}
		$this->sitzung->regenerateId(true, true);
		$this->sitzung->set($this->schluessel($token), $r);
		return new JSONResponse(['ok' => true]);
	}

	#[Gratis]
	#[PublicPage]
	#[AnonRateLimit(limit: 30, period: 600)]
	#[FrontpageRoute(verb: 'POST', url: '/p/{token}/abmelden')]
	public function abmelden(string $token): JSONResponse {
		$this->sitzung->remove($this->schluessel($token));
		return new JSONResponse(['ok' => true]);
	}

	#[Gratis]
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 600, period: 600)]
	#[FrontpageRoute(verb: 'GET', url: '/p/{token}/mails')]
	public function liste(string $token, int $offset = 0): JSONResponse {
		$a = $this->angemeldet($token);
		if ($a === null) {
			return new JSONResponse(['fehler' => 'nicht_angemeldet'], Http::STATUS_UNAUTHORIZED);
		}
		$filter = array_intersect_key($this->request->getParams(), array_flip(['q', 'von', 'bis', 'anhang', 'absender', 'empfaenger', 'postfach']));
		return new JSONResponse($this->suche->suchen($a[1], $filter, max(0, $offset), 50, $offset === 0));
	}

	#[Gratis]
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 600, period: 600)]
	#[FrontpageRoute(verb: 'GET', url: '/p/{token}/mails/{id}', requirements: ['id' => '\d+'])]
	public function mail(string $token, int $id): JSONResponse {
		$a = $this->angemeldet($token);
		if ($a === null) {
			return new JSONResponse(['fehler' => 'nicht_angemeldet'], Http::STATUS_UNAUTHORIZED);
		}
		$m = $this->mails->ansicht($a[1], $id);
		if ($m === null) {
			return new JSONResponse(['fehler' => 'nicht_gefunden'], Http::STATUS_NOT_FOUND);
		}
		unset($m['postfaecher']);
		return new JSONResponse($m);
	}

	#[Gratis]
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 300, period: 600)]
	#[FrontpageRoute(verb: 'GET', url: '/p/{token}/mails/{id}/original', requirements: ['id' => '\d+'])]
	public function original(string $token, int $id): Response {
		$a = $this->angemeldet($token);
		$o = $a === null ? null : $this->mails->original($a[1], $id);
		return $o === null ? new JSONResponse(['fehler' => 'nicht_gefunden'], Http::STATUS_NOT_FOUND) : DownloadController::eml($o);
	}

	#[Gratis]
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 300, period: 600)]
	#[FrontpageRoute(verb: 'GET', url: '/p/{token}/mails/{id}/anhang/{nr}', requirements: ['id' => '\d+', 'nr' => '\d+'])]
	public function anhang(string $token, int $id, int $nr): Response {
		$a = $this->angemeldet($token);
		$d = $a === null ? null : $this->mails->anhang($a[1], $id, $nr);
		return $d === null ? new JSONResponse(['fehler' => 'nicht_gefunden'], Http::STATUS_NOT_FOUND) : DownloadController::anhangAntwort($d);
	}

	/** Auswahl exportieren (nur wenn der Zugang Export erlaubt): Prüfungsexport mit Protokollauszug. */
	#[Gratis]
	#[PublicPage]
	#[AnonRateLimit(limit: 10, period: 600)]
	#[FrontpageRoute(verb: 'POST', url: '/p/{token}/export')]
	public function export(string $token, string $filter = '{}'): Response {
		$a = $this->angemeldet($token);
		if ($a === null) {
			return new JSONResponse(['fehler' => 'nicht_angemeldet'], Http::STATUS_UNAUTHORIZED);
		}
		if (Zeile::int($a[0], 'darf_export') !== 1) {
			return new JSONResponse(['fehler' => 'kein_export'], Http::STATUS_FORBIDDEN);
		}
		$f = json_decode($filter, true);
		$f = is_array($f) ? array_intersect_key($f, array_flip(['q', 'von', 'bis', 'anhang', 'absender', 'empfaenger', 'mail'])) : [];
		$u = $a[1];
		return new StromAntwort(fn (callable $senke) => $this->export->export($u, $f, true, $senke, ExportService::MAX_WEB),
			'pruefexport-' . gmdate('Ymd-His') . '.zip', 'application/zip');
	}

	// ----- Dateiarchiv (nur wenn der Zugang Dateien umfasst) -----

	/**
	 * Angemeldet und Dateien freigegeben: [Zeile, Umfang für DateiService], sonst Fehlerantwort.
	 *
	 * @return array{0: array<string, mixed>, 1: array<string, int>}|JSONResponse
	 */
	private function dateiZugang(string $token): array|JSONResponse {
		$a = $this->angemeldet($token);
		if ($a === null) {
			return new JSONResponse(['fehler' => 'nicht_angemeldet'], Http::STATUS_UNAUTHORIZED);
		}
		$u = $this->pruefer->dateiUmfang($a[0]);
		return $u === null ? new JSONResponse(['fehler' => 'nicht_gefunden'], Http::STATUS_NOT_FOUND) : [$a[0], $u];
	}

	#[Gratis]
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 600, period: 600)]
	#[FrontpageRoute(verb: 'GET', url: '/p/{token}/dateien')]
	public function dateien(string $token, int $offset = 0): JSONResponse {
		$a = $this->dateiZugang($token);
		if ($a instanceof JSONResponse) {
			return $a;
		}
		// Umfang des Zugangs zuletzt, damit die Eingabe ihn nicht überschreiben kann
		$filter = array_merge(array_intersect_key($this->request->getParams(), array_flip(DateiService::FILTER)), $a[1]);
		return new JSONResponse($this->dateien->suchen($filter, max(0, $offset), 50));
	}

	#[Gratis]
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 600, period: 600)]
	#[FrontpageRoute(verb: 'GET', url: '/p/{token}/dateien/{id}', requirements: ['id' => '\d+'])]
	public function datei(string $token, int $id): JSONResponse {
		$a = $this->dateiZugang($token);
		if ($a instanceof JSONResponse) {
			return $a;
		}
		$d = $this->dateien->imUmfang($id, $a[1]) ? $this->dateien->details($id) : null;
		if ($d === null) {
			return new JSONResponse(['fehler' => 'nicht_gefunden'], Http::STATUS_NOT_FOUND);
		}
		$this->protokoll->schreiben('pruefer_zugriff', 'pruefer:' . Zeile::int($a[0], 'id'), is_string($d['sha256'] ?? null) ? $d['sha256'] : null, ['zweck' => 'datei']);
		// Wer abgelegt hat und aus welchem Ordner, braucht die Prüfung nicht (Nutzernamen, Pfade); die Quelle bleibt
		unset($d['nutzer'], $d['herkunft']);
		$d['anker'] = $this->dateiAnker->fuerSeq((int)$d['seq']);
		return new JSONResponse($d);
	}

	#[Gratis]
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 300, period: 600)]
	#[FrontpageRoute(verb: 'GET', url: '/p/{token}/dateien/{id}/original', requirements: ['id' => '\d+'])]
	public function dateiOriginal(string $token, int $id): Response {
		$a = $this->dateiZugang($token);
		if ($a instanceof JSONResponse) {
			return $a;
		}
		$o = $this->dateien->imUmfang($id, $a[1]) ? $this->dateien->oeffnen($id) : null;
		if ($o !== null) {
			$this->protokoll->schreiben('pruefer_zugriff', 'pruefer:' . Zeile::int($a[0], 'id'), $o['sha256'], ['zweck' => 'datei_original']);
		}
		return $o === null ? new JSONResponse(['fehler' => 'nicht_gefunden'], Http::STATUS_NOT_FOUND) : DateiController::download($o);
	}

	#[Gratis]
	#[PublicPage]
	#[AnonRateLimit(limit: 10, period: 600)]
	#[FrontpageRoute(verb: 'POST', url: '/p/{token}/dateien/export')]
	public function dateiExport(string $token, string $filter = '{}'): Response {
		$a = $this->dateiZugang($token);
		if ($a instanceof JSONResponse) {
			return $a;
		}
		if (Zeile::int($a[0], 'darf_export') !== 1) {
			return new JSONResponse(['fehler' => 'kein_export'], Http::STATUS_FORBIDDEN);
		}
		$f = json_decode($filter, true);
		$f = array_merge(is_array($f) ? array_intersect_key($f, array_flip([...DateiService::FILTER, 'ids'])) : [], $a[1]);
		$wer = 'pruefer:' . Zeile::int($a[0], 'id');
		return new StromAntwort(fn (callable $senke) => $this->dateiExport->export($f, $wer, $senke, DateiExport::MAX_WEB, ['pruefer' => Zeile::int($a[0], 'id')]),
			'pruefexport-dateien-' . gmdate('Ymd-His') . '.zip', 'application/zip');
	}
}
