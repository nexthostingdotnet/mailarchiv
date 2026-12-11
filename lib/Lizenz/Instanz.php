<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.1.0 – erzeugt aus pakete/lizenz/php/Instanz.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Lizenz;

/**
 * Kennungen nach docs/SCHNITTSTELLE.md, Abschnitt 3.5 (Form v2, Prüfung Sicherheit-3, Befund 60):
 *   geheim  = base64url(HMAC-SHA256(secret aus config.php, "nh-lizenz-geheimnis-v1"))         verlässt die Nextcloud nie
 *   kennung = base64url(SHA-256("nh-lizenz-kennung-v2\n" + instanceid + "\n" + geheim))          Installation (Bindung am Server)
 *   instanz = base64url(SHA-256("nh-lizenz-instanz-v2\n" + kennung + "\n" + host + pfad))       Bindung der Antwort
 *   ort     = base64url(SHA-256("nh-lizenz-ort-v1\n" + host + pfad))                             nur beim Teststart
 *   adresse = host + pfad im Klartext (z. B. cloud.firma.de/nextcloud)                         Anzeige im Kundenbereich
 * Die instanceid ist öffentlich (Nextcloud nennt das Sitzungs-Cookie danach). Ohne das Geheimnis kann ein Dritter
 * Kennung und instanz nicht ausrechnen, also weder fremde Tests verbrauchen noch Anfragen im Namen dieser Nextcloud
 * stellen. Die alte Form v1 (nur instanceid) steht in kennungV1/instanzV1 – nur für die einmalige Umstellung
 * bestehender Bindungen (Feld kennung_v1, SCHNITTSTELLE.md 3.5).
 * host: aus overwrite.cli.url, sonst erster Eintrag aus trusted_domains; klein, ohne Port, ohne Punkt am Ende, IDN als Punycode.
 * pfad: Pfad aus overwrite.cli.url ohne Schrägstrich am Ende.
 *
 * @psalm-api
 */
final class Instanz {
	private function __construct(
		public readonly string $instanz,
		public readonly string $ort,
		public readonly string $host,
		public readonly string $pfad,
		public readonly string $kennung,
		public readonly string $kennungV1 = '',
		public readonly string $instanzV1 = '',
	) {
	}

	/**
	 * @param array<array-key, mixed> $trustedDomains
	 */
	public static function berechnen(string $instanceId, string $cliUrl, array $trustedDomains, #[\SensitiveParameter] string $secret = ''): self {
		$host = '';
		$pfad = '';
		$cliUrl = trim($cliUrl);
		if ($cliUrl !== '') {
			[$host, $pfad] = self::zerlegen($cliUrl);
		}
		if ($host === '') {
			$pfad = '';
			foreach (array_filter($trustedDomains, 'is_string') as $eintrag) {
				if (trim($eintrag) !== '') {
					[$host] = self::zerlegen(trim($eintrag));
					break;
				}
			}
		}
		$geheim = self::b64url(hash_hmac('sha256', 'nh-lizenz-geheimnis-v1', $secret, true));
		$kennung = self::b64url(hash('sha256', "nh-lizenz-kennung-v2\n" . $instanceId . "\n" . $geheim, true));
		$instanz = self::b64url(hash('sha256', "nh-lizenz-instanz-v2\n" . $kennung . "\n" . $host . $pfad, true));
		$ort = self::b64url(hash('sha256', "nh-lizenz-ort-v1\n" . $host . $pfad, true));
		$kennungV1 = self::b64url(hash('sha256', "nh-lizenz-kennung-v1\n" . $instanceId, true));
		$instanzV1 = self::b64url(hash('sha256', "nh-lizenz-instanz-v1\n" . $instanceId . "\n" . $host . $pfad, true));
		return new self($instanz, $ort, $host, $pfad, $kennung, $kennungV1, $instanzV1);
	}

	/** Dieselbe Nextcloud in der alten Form v1 – nur zum Prüfen einer vor der Umstellung gespeicherten Antwort. */
	public function alsV1(): self {
		return new self($this->instanzV1, $this->ort, $this->host, $this->pfad, $this->kennungV1, $this->kennungV1, $this->instanzV1);
	}

	/** Host und Pfad im Klartext, so wie der Server sie im Kundenbereich zeigt. */
	public function adresse(): string {
		return $this->host . $this->pfad;
	}

	/**
	 * Den Orts-Hash beim Teststart senden? Nicht bei localhost, IP-Adressen oder Namen ohne Punkt: Die teilen sich
	 * viele Installationen, der erste Test würde ihn sonst für alle verbrauchen (Prüfung LIZENZ-1, Befund 7).
	 */
	public function ortSenden(): bool {
		if ($this->host === '' || !str_contains($this->host, '.') || str_contains($this->host, ':')) {
			return false;
		}
		if (filter_var($this->host, FILTER_VALIDATE_IP) !== false) {
			return false;
		}
		return !str_ends_with($this->host, '.localhost') && !str_ends_with($this->host, '.local');
	}

	/** @return array{0: string, 1: string} Host und Pfad */
	private static function zerlegen(string $adresse): array {
		if (!str_contains($adresse, '://')) {
			$adresse = 'http://' . $adresse;
		}
		$teile = parse_url($adresse);
		if ($teile === false) {
			return ['', ''];
		}
		$host = strtolower($teile['host'] ?? '');
		$host = trim($host, '[]');
		$host = rtrim($host, '.');
		if ($host !== '' && preg_match('/[^\x20-\x7e]/', $host) === 1) {
			$host = self::punycode($host);
		}
		$pfad = rtrim($teile['path'] ?? '', '/');
		return [$host, $pfad];
	}

	private static function punycode(string $host): string {
		if (function_exists('idn_to_ascii')) {
			$ascii = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
			if (is_string($ascii) && $ascii !== '') {
				return strtolower($ascii);
			}
		}
		// Ohne intl bleibt der Host unverändert (in Kleinschrift); die Kennung ist dann innerhalb dieser Nextcloud trotzdem stabil.
		return mb_strtolower($host, 'UTF-8');
	}

	public static function b64url(string $roh): string {
		return rtrim(strtr(base64_encode($roh), '+/', '-_'), '=');
	}
}
