<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Search;

use OCA\MailArchiv\AppInfo\Application;
use OCA\MailArchiv\Service\SucheService;
use OCA\MailArchiv\Service\ZugriffService;
use OCP\IDateTimeFormatter;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\Search\IProvider;
use OCP\Search\ISearchQuery;
use OCP\Search\SearchResult;
use OCP\Search\SearchResultEntry;

/**
 * Treffer im Nextcloud-Suchfeld: nur Mails aus Postfächern, die dem Nutzer zugewiesen sind (gleicher Umfang wie die App).
 *
 * @psalm-api
 */
class SuchAnbieter implements IProvider {
	public function __construct(
		private ZugriffService $zugriff,
		private SucheService $suche,
		private IURLGenerator $url,
		private IL10N $l,
		private IDateTimeFormatter $datumFormat,
	) {
	}

	#[\Override]
	public function getId(): string {
		return Application::APP_ID;
	}

	#[\Override]
	public function getName(): string {
		return $this->l->t('Mail archive');
	}

	#[\Override]
	public function getOrder(string $route, array $routeParameters): ?int {
		return str_starts_with($route, Application::APP_ID . '.') ? -1 : 60;
	}

	#[\Override]
	public function search(IUser $user, ISearchQuery $query): SearchResult {
		$begriff = trim($query->getTerm());
		$umfang = $this->zugriff->nutzerUmfang($user->getUID());
		if (mb_strlen($begriff) < 2 || $umfang->istLeer()) {
			return SearchResult::complete($this->getName(), []);
		}
		$offset = is_numeric($query->getCursor()) ? (int)$query->getCursor() : 0;
		$limit = max(1, min(25, $query->getLimit()));
		$r = $this->suche->suchen($umfang, ['q' => $begriff], $offset, $limit, false);
		$eintraege = [];
		foreach ($r['treffer'] as $t) {
			$eintraege[] = new SearchResultEntry(
				'',
				$t['betreff'] !== '' ? $t['betreff'] : $this->l->t('(no subject)'),
				trim(($t['absender_name'] !== '' ? $t['absender_name'] : $t['absender']) . ' · ' . $this->datumFormat->formatDate((int)$t['datum'], 'medium')),
				$this->url->linkToRouteAbsolute('mailarchiv.seite.index') . '#/mail/' . $t['id'],
				'icon-mail',
			);
		}
		return $r['weiter'] ? SearchResult::paginated($this->getName(), $eintraege, $offset + $limit) : SearchResult::complete($this->getName(), $eintraege);
	}
}
