<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Controller;

use OCA\MailArchiv\AppInfo\Application;
use OCA\MailArchiv\Lizenz\Gratis;
use OCA\MailArchiv\Lizenz\Lizenz;
use OCA\MailArchiv\Lizenz\Plus;
use OCA\MailArchiv\Service\EinsichtService;
use OCA\MailArchiv\Service\GespeicherteSuche;
use OCA\MailArchiv\Service\LoeschService;
use OCA\MailArchiv\Service\MailService;
use OCA\MailArchiv\Service\PostfachService;
use OCA\MailArchiv\Service\RegelService;
use OCA\MailArchiv\Service\SucheService;
use OCA\MailArchiv\Service\Umfang;
use OCA\MailArchiv\Service\ZugriffService;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Archiv-API für angemeldete Nutzer (/ocs/v2.php/apps/mailarchiv/api/v1/…). Jede Abfrage geht über den Umfang aus
 * ZugriffService (zugewiesene Postfächer, eigene Journal-Kennungen) oder eine freigegebene Einsicht (?einsicht=ID).
 * Fremde Mails → 404. Verwalter sehen hier nur, was ihnen selbst zugewiesen ist.
 *
 * @psalm-api
 */
class ArchivApiController extends OCSController {
	use Antworten;

	public function __construct(
		IRequest $request,
		private IUserSession $sitzung,
		private ZugriffService $zugriff,
		private SucheService $suche,
		private MailService $mails,
		private PostfachService $postfaecher,
		private RegelService $regeln,
		private GespeicherteSuche $gespeichert,
		private EinsichtService $einsicht,
		private LoeschService $loeschen,
		private Lizenz $lizenz,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	protected function lizenz(): Lizenz {
		return $this->lizenz;
	}

	private function uid(): string {
		return $this->sitzung->getUser()?->getUID() ?? '';
	}

	/** Umfang des Aufrufers: eigene Postfächer oder eine laufende, freigegebene Einsicht. null = Einsicht ungültig. */
	private function umfang(?int $einsicht): ?Umfang {
		if ($einsicht !== null && $einsicht > 0) {
			return $this->zugriff->einsichtUmfang($this->uid(), $einsicht);
		}
		return $this->zugriff->nutzerUmfang($this->uid());
	}

	#[Gratis]
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/start')]
	public function start(): DataResponse {
		$uid = $this->uid();
		$umfang = $this->zugriff->nutzerUmfang($uid);
		$einsichten = $this->zugriff->istRevisor($uid) || $this->einsichtenOffen($uid) ? $this->einsicht->liste($uid) : [];
		$verwalter = $this->zugriff->istVerwalter($uid);
		return new DataResponse([
			'postfaecher' => $this->postfaecher->fuerNutzer($umfang->postfaecher ?? []),
			'journal' => $umfang->journalAdressen !== [],
			'klassen' => array_map(fn (array $k): array => ['id' => $k['id'], 'name' => $k['name']], $this->regeln->klassen()),
			'suchen' => $this->gespeichert->liste($uid),
			'einsichten' => $einsichten,
			'revisor' => $this->zugriff->istRevisor($uid),
			'verwalter' => $verwalter,
			// Nur für Verwalter und nur die Zahl: unterscheidet „keins angebunden“ von „angebunden, dir nicht freigegeben“
			'postfaecher_gesamt' => $verwalter ? $this->postfaecher->anzahl() : null,
			'plus' => [
				'anhang_volltext' => $this->lizenz->hat('anhang_volltext'),
				'revision' => $this->lizenz->hat('revision'),
				'fristen' => $this->lizenz->hat('fristen'),
				'pruefexport' => $this->lizenz->hat('pruefexport'),
			],
		]);
	}

	private function einsichtenOffen(string $uid): bool {
		foreach ($this->einsicht->liste($uid) as $e) {
			if ($e['zustand'] === 'frei') {
				return true;
			}
		}
		return false;
	}

	/** Trefferliste (50 je Abruf, Datum absteigend). Filter: q, postfach, ordner, richtung, von, bis, anhang, klasse, absender, empfaenger. */
	#[Gratis]
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/mails')]
	public function liste(int $offset = 0, int $limit = 50, ?int $einsicht = null): DataResponse {
		$u = $this->umfang($einsicht);
		if ($u === null) {
			return self::nichtGefunden();
		}
		$filter = array_intersect_key($this->request->getParams(), array_flip(['q', 'postfach', 'ordner', 'richtung', 'von', 'bis', 'anhang', 'klasse', 'absender', 'empfaenger', 'halt']));
		return new DataResponse($this->suche->suchen($u, $filter, max(0, $offset), max(1, min(100, $limit)), $offset === 0));
	}

	#[Gratis]
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/mails/{id}', requirements: ['id' => '\d+'])]
	public function mail(int $id, ?int $einsicht = null): DataResponse {
		$u = $this->umfang($einsicht);
		$m = $u === null ? null : $this->mails->ansicht($u, $id);
		return $m === null ? self::nichtGefunden() : new DataResponse($m);
	}

	#[Gratis]
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 600)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/mails/{id}/pruefsumme', requirements: ['id' => '\d+'])]
	public function pruefsumme(int $id, ?int $einsicht = null): DataResponse {
		$u = $this->umfang($einsicht);
		$r = $u === null ? null : $this->mails->pruefsummePruefen($u, $id, $this->uid());
		return $r === null ? self::nichtGefunden() : new DataResponse($r);
	}

	/** Löschung vor Fristablauf beantragen (z. B. Art. 17 DSGVO); eine zweite Person entscheidet in der Verwaltung. */
	#[Plus('fristen')]
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 3600)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/mails/{id}/loeschantrag', requirements: ['id' => '\d+'])]
	public function loeschantrag(int $id, string $grund = ''): DataResponse {
		if ($r = $this->ohnePlus('fristen')) {
			return $r;
		}
		if (!$this->suche->darfMail($this->zugriff->nutzerUmfang($this->uid()), $id)) {
			return self::nichtGefunden();
		}
		return $this->ausfuehren(fn () => ['antrag' => $this->loeschen->einzelBeantragen($id, $grund, $this->uid())]);
	}

	// ----- Gespeicherte Suchen -----

	#[Gratis]
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/suchen')]
	public function suchen(): DataResponse {
		return new DataResponse($this->gespeichert->liste($this->uid()));
	}

	/** @param array<array-key, mixed> $abfrage */
	#[Plus('anhang_volltext')]
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/suchen')]
	public function sucheSpeichern(string $name = '', array $abfrage = []): DataResponse {
		if ($r = $this->ohnePlus('anhang_volltext')) {
			return $r;
		}
		return $this->ausfuehren(fn () => ['id' => $this->gespeichert->speichern($this->uid(), $name, $abfrage)]);
	}

	#[Gratis]
	#[NoAdminRequired]
	#[ApiRoute(verb: 'DELETE', url: '/api/v1/suchen/{id}', requirements: ['id' => '\d+'])]
	public function sucheLoeschen(int $id): DataResponse {
		$this->gespeichert->loeschen($this->uid(), $id);
		return new DataResponse(['ok' => true]);
	}

	// ----- Einsicht (Revisor) -----

	#[Gratis]
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/einsicht')]
	public function einsichten(): DataResponse {
		return new DataResponse($this->einsicht->liste($this->uid()));
	}

	/** @param array<array-key, mixed> $filter */
	#[Plus('revision')]
	#[NoAdminRequired]
	#[UserRateLimit(limit: 10, period: 3600)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/einsicht')]
	public function einsichtBeantragen(string $grund = '', array $filter = [], int $tage = 7): DataResponse {
		if ($r = $this->ohnePlus('revision')) {
			return $r;
		}
		if (!$this->zugriff->istRevisor($this->uid())) {
			return new DataResponse(['fehler' => 'kein_revisor'], 403);
		}
		return $this->ausfuehren(fn () => ['id' => $this->einsicht->beantragen($this->uid(), $grund, $filter, $tage)]);
	}

	#[Gratis]
	#[NoAdminRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/einsicht/{id}/beenden', requirements: ['id' => '\d+'])]
	public function einsichtBeenden(int $id): DataResponse {
		$eigen = false;
		foreach ($this->einsicht->liste($this->uid()) as $e) {
			$eigen = $eigen || $e['id'] === $id;
		}
		if (!$eigen) {
			return self::nichtGefunden();
		}
		return $this->ausfuehren(function () use ($id) {
			$this->einsicht->beenden($id, $this->uid());
			return null;
		});
	}
}
