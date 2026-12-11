<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.1.0 – erzeugt aus pakete/lizenz/php/InhaltQuelle.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Lizenz;

/**
 * Was die App an gepflegten Inhaltspaketen vom Lizenzserver bezieht (SCHNITTSTELLE 3.15). Jede App registriert genau
 * eine Umsetzung (Application::register: registerServiceAlias(InhaltQuelle::class, …)); eine App ohne Pakete liefert
 * eine leere Liste.
 *
 * @psalm-api
 */
interface InhaltQuelle {
	/**
	 * Paketname => Plus-Funktion, an der es hängt (wie in lizenz-server/src/config/lizenz.php → apps.<app>.inhalte).
	 *
	 * @return array<string, string>
	 */
	public function inhaltPakete(): array;

	/**
	 * Strenge Schemaprüfung eines Pakets, bevor es gespeichert und bevor es verwendet wird. Auch ein korrekt signiertes
	 * Paket wird nur genommen, wenn jeder Wert Typ und Grenzen der App einhält.
	 *
	 * @param array<array-key, mixed> $inhalt
	 */
	public function inhaltPruefen(string $paket, array $inhalt): bool;
}
