<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Plus;

use OCA\MailArchiv\Lizenz\FunktionenQuelle;
use OCA\MailArchiv\Service\PostfachService;
use OCP\IL10N;
use Psr\Container\ContainerInterface;

/**
 * Plus-Funktionen dieser App für das Lizenzpaket (Namen aus PLAN-0 3.8, Quelle der Wahrheit:
 * lizenz-server/config/lizenz.php). Diese Datei gehört der App – sie wird NICHT von lizenz-kopieren überschrieben.
 * Durchsetzung im App-Code: $this->lizenz->hat('<name>') serverseitig an jeder Plus-Aktion.
 *
 * @psalm-api
 */
class Funktionen implements FunktionenQuelle {
	public function __construct(
		private IL10N $l,
		private ContainerInterface $container,
	) {
	}

	#[\Override]
	public function plusFunktionen(): array {
		return [
			'postfaecher' => $this->l->t('More mailboxes (IMAP)'),
			'konto_anmeldung' => $this->l->t('Sign-in with Google or Microsoft instead of a password, retrieved automatically'),
			'google_dienstkonto' => $this->l->t('Google service account for all mailboxes'),
			'journal' => $this->l->t('Journal mailbox (all company mail)'),
			'anhang_volltext' => $this->l->t('Search in attachments and saved searches'),
			'fristen' => $this->l->t('Retention classes and deletion after the period, suggestions for several countries kept up to date'),
			'halt' => $this->l->t('Legal hold'),
			'pruefer' => $this->l->t('Auditor access (read only, limited in time)'),
			'pruefexport' => $this->l->t('Audit export'),
			'revision' => $this->l->t('Access across mailboxes with dual control'),
			'anker' => $this->l->t('External timestamp anchor'),
			'zeitstempel' => $this->l->t('Independent timestamps (RFC 3161) for every daily seal'),
			'vorlagen' => $this->l->t('Templates and procedure documentation'),
			// Zusatzbaustein (eigene Stufen 50/250/1.000 GB), nicht in Plus enthalten; Kontingent über dateiarchiv_<GB>
			'dateiarchiv' => $this->l->t('File archive add-on (receipts, contracts, e-invoices)'),
			// „S3 mit Object Lock“ und „Zurückspielen ins Postfach“ sind nicht gebaut und stehen deshalb nicht in der Liste
			// (wir werben nur mit dem, was funktioniert). Die Namen s3_sperre/zurueckspielen nutzt der App-Code nirgends.
		];
	}

	#[\Override]
	public function plaetzeAusStufe(string $stufe): ?int {
		return match ($stufe) {
			'a9' => 9,
			'a15' => 15,
			'a25' => 25,
			'a50' => 50,
			'a100' => 100,
			'a250' => 250,
			'test' => 25,
			default => null,
		};
	}

	#[\Override]
	public function plaetzeBezeichnung(): ?string {
		return $this->l->t('archived mailboxes');
	}

	#[\Override]
	public function plaetzeGenutzt(): ?int {
		// Zählt die App selbst (nicht stillgelegte IMAP-Postfächer, Journal je Person). Wird nie an den Server gesendet.
		// Erst hier aus dem Container holen: PostfachService braucht Lizenz, Lizenz braucht diese Klasse (Kreis).
		try {
			$p = $this->container->get(PostfachService::class);
			return $p instanceof PostfachService ? $p->genutzt() : null;
		} catch (\Throwable) {
			return null;
		}
	}
}
