<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Controller;

use OCA\MailArchiv\AppInfo\Application;
use OCA\MailArchiv\Datei\DateiAnker;
use OCA\MailArchiv\Datei\DateiArt;
use OCA\MailArchiv\Datei\DateiExport;
use OCA\MailArchiv\Datei\DateiFehler;
use OCA\MailArchiv\Datei\DateiLoeschen;
use OCA\MailArchiv\Datei\DateiService;
use OCA\MailArchiv\Http\StromAntwort;
use OCA\MailArchiv\Lizenz\Gratis;
use OCA\MailArchiv\Lizenz\Lizenz;
use OCA\MailArchiv\Lizenz\Plus;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Http\StreamResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Dateiarchiv für angemeldete Nutzer (/apps/mailarchiv/dateien/…): Archivverwalter und die eingestellte Gruppe.
 * Alle anderen bekommen 404 (die Existenz des Archivs wird nicht verraten). Lesen, Suchen und Export sind gratis,
 * Hochladen braucht Plus „dateiarchiv“ und freies Kontingent.
 *
 * @psalm-api
 */
class DateiController extends Controller {
	public function __construct(
		IRequest $request,
		private IUserSession $sitzung,
		private DateiService $dateien,
		private DateiAnker $anker,
		private DateiLoeschen $loeschen,
		private DateiExport $export,
		private Lizenz $lizenz,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	private function uid(): string {
		return $this->sitzung->getUser()?->getUID() ?? '';
	}

	private static function nichtGefunden(): JSONResponse {
		return new JSONResponse(['fehler' => 'nicht_gefunden'], Http::STATUS_NOT_FOUND);
	}

	/** Zustand für die Seite: Zugriff, Plus, Kontingent, Bestand, Anker */
	#[Gratis]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/dateien/start')]
	public function start(): JSONResponse {
		if (!$this->dateien->darfLesen($this->uid())) {
			return new JSONResponse(['zugriff' => false]);
		}
		$bestand = $this->dateien->bestand();
		$anker = $this->anker->liste(1)[0] ?? null;
		return new JSONResponse([
			'zugriff' => true,
			'plus' => $this->dateien->plus(),
			'kontingent' => $this->dateien->kontingent(),
			'dateien' => $bestand['dateien'],
			'bytes' => $bestand['bytes'],
			'arten' => DateiArt::ARTEN,
			'anker' => $anker === null ? null : ['zeit' => $anker['zeit'], 'seq' => $anker['seq'], 'dateien' => $anker['dateien']],
			'test' => $this->lizenz->art() === 'test',
		]);

	}

	/** Trefferliste (50 je Abruf, neueste zuerst). Filter: q, art, von, bis, quelle. */
	#[Gratis]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/dateien/liste')]
	public function liste(int $offset = 0): JSONResponse {
		if (!$this->dateien->darfLesen($this->uid())) {
			return self::nichtGefunden();
		}
		$filter = array_intersect_key($this->request->getParams(), array_flip(DateiService::FILTER));
		return new JSONResponse($this->dateien->suchen($filter, max(0, $offset), 50));
	}

	#[Gratis]
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/dateien/{id}', requirements: ['id' => '\d+'])]
	public function details(int $id): JSONResponse {
		$d = $this->dateien->darfLesen($this->uid()) ? $this->dateien->details($id) : null;
		if ($d !== null) {
			$d['anker'] = $this->anker->fuerSeq((int)$d['seq']);
		}
		return $d === null ? self::nichtGefunden() : new JSONResponse($d);
	}

	#[Gratis]
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[FrontpageRoute(verb: 'GET', url: '/dateien/{id}/original', requirements: ['id' => '\d+'])]
	public function original(int $id): Response {
		$o = $this->dateien->darfLesen($this->uid()) ? $this->dateien->oeffnen($id) : null;
		return $o === null ? self::nichtGefunden() : self::download($o);
	}

	/**
	 * Original als Download. Aktive Typen (HTML, SVG, XML, Skripte) als application/octet-stream, nie inline.
	 *
	 * @param array{name: string, mime: string, strom: resource, groesse: int, sha256: string} $o
	 */
	public static function download(array $o): StreamResponse {
		$typ = preg_match(DownloadController::AKTIVE_TYPEN, $o['mime']) === 1 || preg_match('#^[a-z0-9.+-]+/[a-z0-9.+-]+$#i', $o['mime']) !== 1
			? 'application/octet-stream' : $o['mime'];
		$name = str_replace(['"', '\\', "\r", "\n", ';'], '_', $o['name']);
		$ascii = preg_replace('/[^\x20-\x7E]/', '_', $name) ?? 'datei';
		$r = new StreamResponse($o['strom']);
		$r->addHeader('Content-Type', $typ);
		$r->addHeader('Content-Disposition', 'attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($name));
		$r->addHeader('Content-Length', (string)$o['groesse']);
		$r->addHeader('Content-Security-Policy', "default-src 'none'; sandbox");
		$r->addHeader('X-Content-Type-Options', 'nosniff');
		return $r;
	}

	/** Prüfsumme jetzt neu rechnen */
	#[Gratis]
	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 600)]
	#[FrontpageRoute(verb: 'POST', url: '/dateien/{id}/pruefsumme', requirements: ['id' => '\d+'])]
	public function pruefsumme(int $id): JSONResponse {
		$ok = $this->dateien->darfLesen($this->uid()) ? $this->dateien->pruefsumme($id) : null;
		return $ok === null ? self::nichtGefunden() : new JSONResponse(['ok' => $ok]);
	}

	/** Hochladen (multipart, Feld „datei“, eine oder mehrere Dateien), Art optional */
	#[Plus('dateiarchiv')]
	#[NoAdminRequired]
	#[UserRateLimit(limit: 120, period: 600)]
	#[FrontpageRoute(verb: 'POST', url: '/dateien/hochladen')]
	public function hochladen(string $art = DateiArt::AUTO): JSONResponse {
		if (!$this->lizenz->hat('dateiarchiv')) {
			return new JSONResponse(['fehler' => 'plus_noetig', 'funktion' => 'dateiarchiv'], Http::STATUS_FORBIDDEN);
		}
		$uid = $this->uid();
		if (!$this->dateien->darfLesen($uid)) {
			return self::nichtGefunden();
		}
		if (!DateiArt::gueltig($art)) {
			return new JSONResponse(['fehler' => 'art'], Http::STATUS_BAD_REQUEST);
		}
		$dateien = self::hochgeladen($this->request->getUploadedFile('datei'));
		if ($dateien === []) {
			return new JSONResponse(['fehler' => 'keine_datei'], Http::STATUS_BAD_REQUEST);
		}
		$ergebnisse = [];
		foreach (array_slice($dateien, 0, 50) as $d) {
			$strom = @fopen($d['tmp'], 'rb');
			if ($strom === false) {
				$ergebnisse[] = ['name' => $d['name'], 'fehler' => 'nicht_lesbar'];
				continue;
			}
			try {
				$r = $this->dateien->ablegen($strom, $d['name'], $d['typ'], $art, 'hochladen', null, null, $uid);
				$ergebnisse[] = ['name' => $d['name'], 'id' => $r['id'], 'neu' => $r['neu'], 'art' => $r['art']];
			} catch (DateiFehler $e) {
				$ergebnisse[] = ['name' => $d['name'], 'fehler' => $e->getMessage()];
				if ($e->getMessage() === 'kontingent') {
					break;
				}
			} finally {
				fclose($strom);
			}
		}
		return new JSONResponse(['ergebnisse' => $ergebnisse]);
	}

	/**
	 * Hochgeladene Dateien aus $_FILES-Form (einzeln oder Liste), nur echte Uploads ohne Fehler.
	 *
	 * @param mixed $f
	 * @return list<array{name: string, typ: string, tmp: string}>
	 */
	public static function hochgeladen(mixed $f): array {
		if (!is_array($f) || !isset($f['tmp_name'])) {
			return [];
		}
		$einzeln = !is_array($f['tmp_name']);
		$tmp = $einzeln ? [$f['tmp_name']] : $f['tmp_name'];
		$n = $f['name'] ?? null;
		$y = $f['type'] ?? null;
		$e = $f['error'] ?? null;
		$namen = $einzeln ? [$n] : (is_array($n) ? $n : []);
		$typen = $einzeln ? [$y] : (is_array($y) ? $y : []);
		$fehler = $einzeln ? [$e] : (is_array($e) ? $e : []);
		$aus = [];
		foreach ($tmp as $i => $t) {
			if (!is_string($t) || $t === '' || ($fehler[$i] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($t)) {
				continue;
			}
			$aus[] = ['name' => is_string($namen[$i] ?? null) ? $namen[$i] : 'datei', 'typ' => is_string($typen[$i] ?? null) ? $typen[$i] : '', 'tmp' => $t];
		}
		return $aus;
	}

	/** Export als ZIP (POST mit requesttoken). filter = JSON (q, art, von, bis, quelle, ids) */
	#[Gratis]
	#[NoAdminRequired]
	#[UserRateLimit(limit: 10, period: 600)]
	#[FrontpageRoute(verb: 'POST', url: '/dateien/export')]
	public function export(string $filter = '{}'): Response {
		$uid = $this->uid();
		if (!$this->dateien->darfLesen($uid)) {
			return self::nichtGefunden();
		}
		$f = json_decode($filter, true);
		$f = is_array($f) ? array_intersect_key($f, array_flip([...DateiService::FILTER, 'ids'])) : [];
		return new StromAntwort(fn (callable $senke) => $this->export->export($f, $uid, $senke, DateiExport::MAX_WEB),
			'dateiarchiv-export-' . gmdate('Ymd-His') . '.zip', 'application/zip');
	}
	/**
	 * Löschung beantragen (wer das Dateiarchiv lesen darf). Freigeben oder ablehnen muss eine andere Person in der
	 * Archivverwaltung (DateiVerwaltungController::loeschentscheid).
	 */
	#[Gratis]
	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 3600)]
	#[FrontpageRoute(verb: 'POST', url: '/dateien/{id}/loeschantrag', requirements: ['id' => '\d+'])]
	public function loeschantrag(int $id, string $grund = ''): JSONResponse {
		if (!$this->dateien->darfLesen($this->uid())) {
			return self::nichtGefunden();
		}
		try {
			return new JSONResponse(['antrag' => $this->loeschen->beantragen($id, $grund, $this->uid())]);
		} catch (DateiFehler $e) {
			$code = $e->getMessage();
			return $code === 'nicht_gefunden' ? self::nichtGefunden() : new JSONResponse(['fehler' => $code], Http::STATUS_BAD_REQUEST);
		}
	}
}
