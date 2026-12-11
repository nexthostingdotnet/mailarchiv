<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Controller;

use OCA\MailArchiv\Abholung\Zeitbudget;
use OCA\MailArchiv\AppInfo\Application;
use OCA\MailArchiv\Datei\DateiAnker;
use OCA\MailArchiv\Datei\DateiArt;
use OCA\MailArchiv\Datei\DateiAuftrag;
use OCA\MailArchiv\Datei\DateiKonfig;
use OCA\MailArchiv\Datei\DateiLoeschen;
use OCA\MailArchiv\Datei\DateiPruefung;
use OCA\MailArchiv\Datei\DateiService;
use OCA\MailArchiv\Lizenz\Gratis;
use OCA\MailArchiv\Lizenz\Lizenz;
use OCA\MailArchiv\Lizenz\Plus;
use OCA\MailArchiv\Service\ProtokollService;
use OCA\MailArchiv\Settings\AdminSettings;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Verwaltung des Dateiarchivs (/ocs/v2.php/apps/mailarchiv/api/v1/verwaltung/dateien/…), nur für Archivverwalter.
 * Einstellungen, die Leserechte oder die Zufuhr fremder Dateien ändern (Gruppe, Eingangsordner, Anker aus), nur volle
 * Admins; jede Änderung landet im Protokoll.
 *
 * @psalm-api
 */
class DateiVerwaltungController extends OCSController {
	use Antworten;

	public function __construct(
		IRequest $request,
		private IUserSession $sitzung,
		private DateiService $dateien,
		private DateiKonfig $konfig,
		private DateiAuftrag $auftrag,
		private DateiAnker $anker,
		private DateiPruefung $pruefung,
		private ProtokollService $protokoll,
		private Lizenz $lizenz,
		private IGroupManager $gruppen,
		private DateiLoeschen $loeschen,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[\Override]
	protected function lizenz(): Lizenz {
		return $this->lizenz;
	}

	private function uid(): string {
		return $this->sitzung->getUser()?->getUID() ?? '';
	}

	#[Gratis]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/verwaltung/dateien')]
	public function status(): DataResponse {
		$bestand = $this->dateien->bestand();
		return new DataResponse([
			'plus' => $this->dateien->plus(),
			'kontingent' => $this->dateien->kontingent(),
			'dateien' => $bestand['dateien'],
			'bytes' => $bestand['bytes'],
			'wartend' => $this->auftrag->offen(),
			'einstellungen' => $this->konfig->alle(),
			'arten' => DateiArt::ARTEN,
			'jahre_standard' => array_combine(DateiArt::ARTEN, DateiArt::JAHRE),
			'anker' => $this->anker->liste(20),
			'anker_hinweis' => $this->anker->hinweis(),
			'verankert_bis' => $this->anker->verankertBis(),
			'pruefung' => $this->pruefung->letztes(),
			'darf_alles' => $this->gruppen->isAdmin($this->uid()),
			'abgelehnt' => $this->auftrag->abgelehnt(),
			'loeschantraege' => $this->loeschen->antraege(),
			'ich' => $this->uid(),
		]);
	}

	/** @param array<array-key, mixed> $einstellungen */
	#[Gratis]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[PasswordConfirmationRequired]
	#[ApiRoute(verb: 'PUT', url: '/api/v1/verwaltung/dateien')]
	public function speichern(array $einstellungen = []): DataResponse {
		$alt = $this->konfig->alle();
		$geaendert = [];
		foreach (['gruppe', 'anker_an', 'max_mb', 'jahre', 'ordner'] as $k) {
			if (array_key_exists($k, $einstellungen) && $einstellungen[$k] !== $alt[$k]) {
				$geaendert[] = $k;
			}
		}
		if ($geaendert === []) {
			return new DataResponse(['ok' => true, 'einstellungen' => $alt]);
		}
		// Gruppe (wer liest), Eingangsordner (wessen Dateien ins Archiv gehen) und Anker: nur volle Admins
		if (array_intersect($geaendert, ['gruppe', 'ordner', 'anker_an']) !== [] && !$this->gruppen->isAdmin($this->uid())) {
			return new DataResponse(['fehler' => 'nur_admin'], Http::STATUS_FORBIDDEN);
		}
		$fehler = $this->konfig->setzen(array_intersect_key($einstellungen, array_flip($geaendert)));
		if ($fehler !== []) {
			return new DataResponse(['fehler' => 'eingabe', 'felder' => $fehler], Http::STATUS_BAD_REQUEST);
		}
		$neu = $this->konfig->alle();
		$daten = [];
		foreach ($geaendert as $k) {
			$daten[$k] = ['alt' => $alt[$k], 'neu' => $neu[$k]];
		}
		$this->protokoll->schreiben('datei_einstellungen', $this->uid(), null, $daten);
		return new DataResponse(['ok' => true, 'einstellungen' => $neu]);
	}

	/** Neue Einträge jetzt verankern (sonst stündlich im Hintergrund) */
	#[Plus('dateiarchiv')]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[UserRateLimit(limit: 6, period: 3600)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/verwaltung/dateien/verankern')]
	public function verankern(): DataResponse {
		if ($r = $this->ohnePlus('dateiarchiv')) {
			return $r;
		}
		return new DataResponse(['ergebnis' => $this->anker->verankern(true, $this->uid()), 'hinweis' => $this->anker->hinweis()]);
	}

	/** Alle Dateien jetzt vollständig prüfen (bis 60 Sekunden, Rest im Hintergrund) */
	#[Gratis]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[UserRateLimit(limit: 6, period: 3600)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/verwaltung/dateien/pruefen')]
	public function pruefen(): DataResponse {
		return new DataResponse($this->pruefung->pruefen(true, new Zeitbudget(60), $this->uid()));
	}

	/** Liste nicht archivierter Dateien nach Kenntnisnahme leeren */
	#[Gratis]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[ApiRoute(verb: 'DELETE', url: '/api/v1/verwaltung/dateien/abgelehnt')]
	public function abgelehntLeeren(): DataResponse {
		$n = count($this->auftrag->abgelehnt());
		$this->auftrag->abgelehntLeeren();
		$this->protokoll->schreiben('datei_abgelehnt_gesehen', $this->uid(), null, ['anzahl' => $n]);
		return new DataResponse(['ok' => true]);
	}

	/** Löschantrag freigeben oder ablehnen (nicht die beantragende Person) */
	#[Gratis]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[PasswordConfirmationRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/verwaltung/dateien/loeschantrag/{antrag}', requirements: ['antrag' => '\d+'])]
	public function loeschentscheid(int $antrag, bool $freigeben = false): DataResponse {
		$r = $this->loeschen->entscheiden($antrag, $freigeben, $this->uid());
		return match ($r) {
			'ok' => new DataResponse(['ok' => true]),
			'nicht_gefunden' => self::nichtGefunden(),
			default => new DataResponse(['fehler' => $r], Http::STATUS_BAD_REQUEST),
		};
	}

	/** Vorhandene Dateien eines Eingangsordners vormerken */
	#[Plus('dateiarchiv')]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[UserRateLimit(limit: 20, period: 3600)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/verwaltung/dateien/ordner/{index}/einlesen', requirements: ['index' => '\d+'])]
	public function einlesen(int $index): DataResponse {
		if ($r = $this->ohnePlus('dateiarchiv')) {
			return $r;
		}
		$n = $this->auftrag->ordnerEinlesen($index);
		if ($n === null) {
			return self::nichtGefunden();
		}
		$this->protokoll->schreiben('datei_einlesen', $this->uid(), null, ['ordner' => $index, 'vorgemerkt' => $n]);
		return new DataResponse(['vorgemerkt' => $n]);
	}
}
