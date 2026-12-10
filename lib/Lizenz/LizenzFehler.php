<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.0.0 – erzeugt aus pakete/lizenz/php/LizenzFehler.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Lizenz;

/**
 * Fehler im Lizenzpaket. $grund ist ein fester Code (für Oberfläche und Log), $detail ein kurzer technischer Hinweis
 * nur fürs Log. Beide enthalten NIE den Schlüssel.
 *
 * Codes: sodium_fehlt, format, pruefzeichen, falsche_app, kein_schluessel, schluessel_vorhanden, netz, server_429,
 * server_5xx, server_antwort, antwort_ungueltig, veraltet, gedrosselt, test_ohne_schluessel
 *
 * @psalm-api
 */
final class LizenzFehler extends \RuntimeException {
	public function __construct(
		public readonly string $grund,
		public readonly string $detail = '',
	) {
		parent::__construct($grund . ($detail !== '' ? ': ' . $detail : ''));
	}
}
