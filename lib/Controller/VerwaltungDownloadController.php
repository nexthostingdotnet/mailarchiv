<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Controller;

use OCA\MailArchiv\AppInfo\Application;
use OCA\MailArchiv\Db\Zeile;
use OCA\MailArchiv\Export\ExportService;
use OCA\MailArchiv\Lizenz\Gratis;
use OCA\MailArchiv\Lizenz\Lizenz;
use OCA\MailArchiv\Lizenz\Plus;
use OCA\MailArchiv\Service\Kette;
use OCA\MailArchiv\Service\ProtokollService;
use OCA\MailArchiv\Service\VorlagenService;
use OCA\MailArchiv\Settings\AdminSettings;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Downloads der Verwaltung als Formular-POST (mit requesttoken): Vorlagen (Plus „vorlagen“), Protokoll als CSV.
 *
 * @psalm-api
 */
class VerwaltungDownloadController extends Controller {
	public function __construct(
		IRequest $request,
		private IUserSession $sitzung,
		private VorlagenService $vorlagen,
		private ProtokollService $protokoll,
		private Lizenz $lizenz,
		private IGroupManager $gruppen,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[Plus('vorlagen')]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[UserRateLimit(limit: 30, period: 600)]
	#[FrontpageRoute(verb: 'POST', url: '/verwaltung/vorlage')]
	public function vorlage(string $art = ''): Response {
		if (!$this->lizenz->hat('vorlagen')) {
			return new JSONResponse(['fehler' => 'plus_noetig', 'funktion' => 'vorlagen'], Http::STATUS_FORBIDDEN);
		}
		if (!in_array($art, VorlagenService::ARTEN, true)) {
			return new JSONResponse(['fehler' => 'art'], Http::STATUS_BAD_REQUEST);
		}
		$v = $this->vorlagen->erzeugen($art);
		$this->protokoll->schreiben('vorlage', $this->sitzung->getUser()?->getUID() ?? '', null, ['art' => $art]);
		return new DataDownloadResponse($v['text'], $v['name'], 'text/markdown; charset=utf-8');
	}

	/** Protokoll als CSV (Filter wie die Liste, höchstens 100.000 Einträge je Datei). */
	#[Gratis]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[UserRateLimit(limit: 10, period: 600)]
	#[FrontpageRoute(verb: 'POST', url: '/verwaltung/protokoll.csv')]
	public function protokollCsv(string $art = '', string $akteur = '', string $von = '', string $bis = ''): Response {
		$f = [];
		if ($art !== '') {
			$f['art'] = $art;
		}
		if ($akteur !== '') {
			$f['akteur'] = $akteur;
		}
		if (ctype_digit($von)) {
			$f['von'] = (int)$von;
		}
		if (ctype_digit($bis)) {
			$f['bis'] = (int)$bis;
		}
		$csv = "\xEF\xBB\xBF" . ExportService::csvZeile(['seq', 'zeit_utc', 'art', 'akteur', 'bezug', 'daten', 'vorher', 'hash']);
		$uid = $this->sitzung->getUser()?->getUID() ?? '';
		$filterZeigen = $uid !== '' && $this->gruppen->isAdmin($uid);
		for ($offset = 0; $offset < 100000; $offset += 1000) {
			$teil = $this->protokoll->liste($f, $offset, 1000, $filterZeigen);
			foreach ($teil as $e) {
				$csv .= ExportService::csvZeile([(string)Zeile::int($e, 'seq'), gmdate('Y-m-d\TH:i:s\Z', Zeile::int($e, 'zeit')), Zeile::str($e, 'art'),
					Zeile::str($e, 'akteur'), Zeile::str($e, 'bezug'), Kette::json(is_array($e['daten']) ? $e['daten'] : []),
					Zeile::str($e, 'vorher'), Zeile::str($e, 'hash')]);
			}
			if (count($teil) < 1000) {
				break;
			}
		}
		return new DataDownloadResponse($csv, 'mailarchiv-protokoll-' . gmdate('Ymd-His') . '.csv', 'text/csv; charset=utf-8');
	}
}
