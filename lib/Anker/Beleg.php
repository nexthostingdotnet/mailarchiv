<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Anker;

/**
 * Prüft einen Anker-Beleg {kid, daten, signatur}: Signatur über "nh-lizenz-anker-v1\n" + kid + "\n" + daten (base64url-Text),
 * Ed25519 mit dem öffentlichen Schlüssel zum kid. Liefert die Daten (tag, seq, kopf_hash, zeit, …) oder null.
 */
final class Beleg {
	public const ZWECK = "nh-lizenz-anker-v1\n";

	/**
	 * @param array<array-key, mixed> $umschlag
	 * @param array<string, string> $schluessel kid → base64
	 * @return array<array-key, mixed>|null
	 */
	public static function pruefen(array $umschlag, array $schluessel): ?array {
		$kid = $umschlag['kid'] ?? null;
		$daten = $umschlag['daten'] ?? null;
		$sig = $umschlag['signatur'] ?? null;
		if (!is_string($kid) || !is_string($daten) || !is_string($sig) || !isset($schluessel[$kid])) {
			return null;
		}
		$pub = base64_decode(strtr($schluessel[$kid], '-_', '+/'), true);
		$s = base64_decode(strtr($sig, '-_', '+/'), true);
		$roh = base64_decode(strtr($daten, '-_', '+/'), true);
		if ($pub === false || strlen($pub) !== 32 || $s === false || strlen($s) !== 64 || $roh === false) {
			return null;
		}
		try {
			if (!sodium_crypto_sign_verify_detached($s, self::ZWECK . $kid . "\n" . $daten, $pub)) {
				return null;
			}
		} catch (\Throwable) {
			return null;
		}
		$d = json_decode($roh, true);
		return is_array($d) ? $d : null;
	}
}
