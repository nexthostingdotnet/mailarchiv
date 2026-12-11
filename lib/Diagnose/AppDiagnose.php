<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Diagnose;

use OCA\MailArchiv\AppInfo\Application;
use OCA\MailArchiv\Lizenz\Bereich;
use OCA\MailArchiv\Lizenz\DiagnoseQuelle;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IAppConfig;
use OCP\IDBConnection;

/**
 * Beitrag des Mail-Archivs zu Diagnosebericht und Nutzungsstatistik (Lizenzpaket, DiagnoseQuelle).
 * Nur Zählwerte und Schalter: nie Postfach-Adressen, Server, Absender, Betreffs, Ordnernamen, Prüfer.
 *
 * @psalm-api
 */
class AppDiagnose implements DiagnoseQuelle {
	private const ZUSTAENDE = ['aktiv', 'pausiert', 'stillgelegt', 'fehler'];

	public function __construct(
		private IDBConnection $db,
		private IAppConfig $appConfig,
		private ITimeFactory $zeit,
	) {
	}

	#[\Override]
	public function gesundheit(): array {
		$aus = [];
		foreach (self::ZUSTAENDE as $z) {
			$aus['mailboxes_' . $z] = $this->zaehlen('ma_postfach', 'zustand', $z);
		}
		foreach (['imap', 'journal', 'import'] as $art) {
			$aus['mailboxes_type_' . $art] = $this->zaehlen('ma_postfach', 'art', $art);
		}
		$aus['mailboxes_oauth'] = $this->oauthPostfaecher();
		$aus['mails'] = Bereich::gross($this->zaehlen('ma_mail'));
		$aus['mails_deleted'] = Bereich::gross($this->nichtNull('ma_mail', 'geloescht_am'));
		$aus['legal_holds_active'] = $this->offen('ma_halt', 'aufgehoben_am');
		$aus['auditors_valid'] = $this->gueltigePruefer();
		$aus['seals'] = $this->zaehlen('ma_siegel');
		$aus['seals_with_anchor'] = $this->nichtNull('ma_siegel', 'anker_art');
		$aus['jobs_waiting_or_running'] = $this->laufendeAuftraege();
		$aus['anchor_on'] = $this->appConfig->getValueBool(Application::APP_ID, 'anker_an', true);
		$aus['auto_delete_on'] = $this->appConfig->getValueBool(Application::APP_ID, 'auto_loeschen', false);
		$aus['local_servers_allowed'] = $this->appConfig->getValueBool(Application::APP_ID, 'lokale_server', false);
		return $aus;
	}

	#[\Override]
	public function nutzung(): array {
		return [
			'postfaecher' => $this->zaehlen('ma_postfach') - $this->zaehlen('ma_postfach', 'zustand', 'stillgelegt'),
		];
	}

	#[\Override]
	public function nutzungGross(): array {
		return [
			'mails' => $this->zaehlen('ma_mail') - $this->nichtNull('ma_mail', 'geloescht_am'),
		];
	}

	#[\Override]
	public function funktionenAktiv(): array {
		return [
			'journal' => $this->zaehlen('ma_postfach', 'art', 'journal') > 0,
			'oauth' => $this->oauthPostfaecher() > 0,
			'halt' => $this->offen('ma_halt', 'aufgehoben_am') > 0,
			'pruefer' => $this->gueltigePruefer() > 0,
			'anker' => $this->appConfig->getValueBool(Application::APP_ID, 'anker_an', true),
			'auto_loeschen' => $this->appConfig->getValueBool(Application::APP_ID, 'auto_loeschen', false),
		];
	}

	#[\Override]
	public function erweiterungen(): array {
		return ['iconv'];
	}

	#[\Override]
	public function streng(): bool {
		return false;
	}

	private function zaehlen(string $tabelle, ?string $spalte = null, ?string $wert = null): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'n'))->from($tabelle);
		if ($spalte !== null) {
			$qb->where($qb->expr()->eq($spalte, $qb->createNamedParameter((string)$wert)));
		}
		return $this->zahl($qb);
	}

	private function nichtNull(string $tabelle, string $spalte): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'n'))->from($tabelle)->where($qb->expr()->isNotNull($spalte));
		return $this->zahl($qb);
	}

	private function offen(string $tabelle, string $spalte): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'n'))->from($tabelle)->where($qb->expr()->isNull($spalte));
		return $this->zahl($qb);
	}

	/** Anmeldung nicht per Passwort (OAuth bei Google oder Microsoft). */
	private function oauthPostfaecher(): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'n'))->from('ma_postfach')
			->where($qb->expr()->neq('auth_art', $qb->createNamedParameter('passwort')))
			->andWhere($qb->expr()->neq('zustand', $qb->createNamedParameter('stillgelegt')));
		return $this->zahl($qb);
	}

	private function gueltigePruefer(): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'n'))->from('ma_pruefer')
			->where($qb->expr()->gt('gueltig_bis', $qb->createNamedParameter($this->zeit->getTime(), IQueryBuilder::PARAM_INT)));
		return $this->zahl($qb);
	}

	private function laufendeAuftraege(): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'n'))->from('ma_auftrag')
			->where($qb->expr()->in('zustand', $qb->createNamedParameter(['wartet', 'laeuft'], IQueryBuilder::PARAM_STR_ARRAY)));
		return $this->zahl($qb);
	}

	private function zahl(IQueryBuilder $qb): int {
		$r = $qb->executeQuery();
		$w = $r->fetchOne();
		$r->closeCursor();
		return is_numeric($w) ? (int)$w : 0;
	}
}
