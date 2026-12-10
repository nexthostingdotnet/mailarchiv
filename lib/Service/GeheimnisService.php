<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Service;

use OCP\Security\ICrypto;

/**
 * Zugangsdaten verschlüsselt ablegen (Nextcloud-ICrypto: AES + HMAC, Schlüssel aus „secret“ in config.php).
 * Geheimnisse verlassen den Server nie über die API (nur „gesetzt ja/nein“) und landen nie im Log.
 */
class GeheimnisService {
	public function __construct(
		private ICrypto $crypto,
	) {
	}

	/** @param array<string, string|int|null> $werte */
	public function verschluesseln(#[\SensitiveParameter] array $werte): string {
		return $this->crypto->encrypt(json_encode($werte, JSON_THROW_ON_ERROR));
	}

	/** @return array<string, string|int|null> */
	public function entschluesseln(?string $geheim): array {
		if ($geheim === null || $geheim === '') {
			return [];
		}
		try {
			$d = json_decode($this->crypto->decrypt($geheim), true);
		} catch (\Throwable) {
			return [];
		}
		if (!is_array($d)) {
			return [];
		}
		$aus = [];
		foreach ($d as $k => $v) {
			if (is_string($k) && (is_string($v) || is_int($v) || $v === null)) {
				$aus[$k] = $v;
			}
		}
		return $aus;
	}
}
