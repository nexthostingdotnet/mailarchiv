<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.0.0 – erzeugt aus pakete/lizenz/php/Sodium.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Lizenz;

/**
 * Ist das PHP-Modul sodium da? Ohne sodium lässt sich Plus nicht aktivieren; die Gratis-Funktionen laufen weiter.
 * Kein Polyfill, keine eigene Kryptografie.
 *
 * @psalm-api
 */
final class Sodium {
	/** Nur für Unit-Tests: so tun, als fehle sodium. */
	public static bool $testAus = false;

	public static function vorhanden(): bool {
		return !self::$testAus && function_exists('sodium_crypto_sign_verify_detached');
	}
}
