<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Controller;

use OCA\MailArchiv\AppInfo\Application;
use OCA\MailArchiv\Export\ExportService;
use OCA\MailArchiv\Http\StromAntwort;
use OCA\MailArchiv\Lizenz\Gratis;
use OCA\MailArchiv\Lizenz\Lizenz;
use OCA\MailArchiv\Service\MailService;
use OCA\MailArchiv\Service\Umfang;
use OCA\MailArchiv\Service\ZugriffService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Http\StreamResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Downloads für angemeldete Nutzer: Original (.eml), Anhang, Export (ZIP). Rechte wie die Archiv-API (Umfang).
 * Lesende GET-Downloads ohne CSRF-Token (Links), der Export nur als POST mit requesttoken.
 * Anhänge immer als Download (Content-Disposition: attachment), aktive Typen als application/octet-stream.
 *
 * @psalm-api
 */
class DownloadController extends Controller {
	public const AKTIVE_TYPEN = '#^(text/html|application/xhtml|image/svg|text/xml|application/xml|text/javascript|application/javascript|application/x-javascript|text/x-|application/x-sh|application/hta)#i';

	public function __construct(
		IRequest $request,
		private IUserSession $sitzung,
		private ZugriffService $zugriff,
		private MailService $mails,
		private ExportService $export,
		private Lizenz $lizenz,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	private function uid(): string {
		return $this->sitzung->getUser()?->getUID() ?? '';
	}

	private function umfang(?int $einsicht): ?Umfang {
		if ($einsicht !== null && $einsicht > 0) {
			return $this->zugriff->einsichtUmfang($this->uid(), $einsicht);
		}
		return $this->zugriff->nutzerUmfang($this->uid());
	}

	#[Gratis]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/mail/{id}/original', requirements: ['id' => '\d+'])]
	public function original(int $id, ?int $einsicht = null): Response {
		$u = $this->umfang($einsicht);
		$o = $u === null ? null : $this->mails->original($u, $id);
		return $o === null ? new JSONResponse(['fehler' => 'nicht_gefunden'], Http::STATUS_NOT_FOUND) : self::eml($o);
	}

	/** @param array{name: string, strom: resource, groesse: int} $o */
	public static function eml(array $o): StreamResponse {
		$r = new StreamResponse($o['strom']);
		$r->addHeader('Content-Type', 'message/rfc822');
		$r->addHeader('Content-Disposition', 'attachment; filename="' . $o['name'] . '"');
		$r->addHeader('Content-Length', (string)$o['groesse']);
		return $r;
	}

	#[Gratis]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/mail/{id}/anhang/{nr}', requirements: ['id' => '\d+', 'nr' => '\d+'])]
	public function anhang(int $id, int $nr, ?int $einsicht = null): Response {
		$u = $this->umfang($einsicht);
		$a = $u === null ? null : $this->mails->anhang($u, $id, $nr);
		return $a === null ? new JSONResponse(['fehler' => 'nicht_gefunden'], Http::STATUS_NOT_FOUND) : self::anhangAntwort($a);
	}

	/** @param array{name: string, typ: string, inhalt: string} $a */
	public static function anhangAntwort(array $a): DataDownloadResponse {
		$typ = preg_match(self::AKTIVE_TYPEN, $a['typ']) === 1 || preg_match('#^[a-z0-9.+-]+/[a-z0-9.+-]+$#i', $a['typ']) !== 1 ? 'application/octet-stream' : $a['typ'];
		$name = str_replace(['"', '\\', "\r", "\n"], '_', $a['name'] === '' ? 'anhang' : $a['name']);
		$r = new DataDownloadResponse($a['inhalt'], $name, $typ);
		$r->addHeader('Content-Security-Policy', "default-src 'none'; sandbox");
		return $r;
	}

	/**
	 * Export als ZIP. filter = JSON der Suchfilter; pruefung = Prüfungsexport (Plus „pruefexport“, nur Verwalter und Einsicht).
	 */
	// Plus-Prüfung je nach Eingabe im Code (siehe unten), daher hier ohne Middleware
	#[Gratis]
	#[NoAdminRequired]
	#[UserRateLimit(limit: 10, period: 600)]
	#[FrontpageRoute(verb: 'POST', url: '/export')]
	public function export(string $filter = '{}', bool $pruefung = false, ?int $einsicht = null): Response {
		if ($pruefung && !$this->lizenz->hat('pruefexport')) {
			return new JSONResponse(['fehler' => 'plus_noetig', 'funktion' => 'pruefexport'], Http::STATUS_FORBIDDEN);
		}
		$u = $this->umfang($einsicht);
		if ($u === null) {
			return new JSONResponse(['fehler' => 'nicht_gefunden'], Http::STATUS_NOT_FOUND);
		}
		// Der Protokollauszug zeigt, wer eine Mail wann geöffnet hat, auch Revision und Prüfer. Wem das Postfach gehört, soll
		// von einer laufenden Einsicht nicht auf diesem Weg erfahren: nur Verwalter oder innerhalb einer Einsicht
		if ($pruefung && $u->einsichtId === null && !$this->zugriff->istVerwalter($this->uid())) {
			return new JSONResponse(['fehler' => 'nur_verwalter'], Http::STATUS_FORBIDDEN);
		}
		$f = json_decode($filter, true);
		$f = is_array($f) ? array_intersect_key($f, array_flip(['q', 'postfach', 'ordner', 'richtung', 'von', 'bis', 'anhang', 'klasse', 'absender', 'empfaenger', 'mail', 'halt'])) : [];
		$name = ($pruefung ? 'pruefexport-' : 'mailarchiv-export-') . gmdate('Ymd-His') . '.zip';
		return new StromAntwort(fn (callable $senke) => $this->export->export($u, $f, $pruefung, $senke, ExportService::MAX_WEB), $name, 'application/zip');
	}
}
