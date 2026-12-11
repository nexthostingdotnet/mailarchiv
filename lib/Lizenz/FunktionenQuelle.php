<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.1.0 – erzeugt aus pakete/lizenz/php/FunktionenQuelle.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Lizenz;

/**
 * Das Einzige, was jede App dem Lizenzpaket liefern muss: ihre Plus-Funktionen und die Bedeutung der Plätze.
 * Umsetzung in der App: lib/Plus/Funktionen.php (wird in LizenzRegistrierung als Dienst eingetragen).
 *
 * @psalm-api
 */
interface FunktionenQuelle {
	/**
	 * Alle Plus-Funktionen dieser App mit übersetzter Bezeichnung für die Plus-Seite.
	 * Namen wie in lizenz-server/config/lizenz.php: ^[a-z][a-z0-9_]{1,30}$
	 *
	 * @return array<string, string>
	 */
	public function plusFunktionen(): array;

	/** Plätze aus der Stufe, falls die Antwort keine nennt (0 = unbegrenzt, null = unbekannt). */
	public function plaetzeAusStufe(string $stufe): ?int;

	/** Was ein Platz ist, übersetzt (z. B. „active reporting channels“); null = die App kennt keine Plätze. */
	public function plaetzeBezeichnung(): ?string;

	/** Wie viele Plätze gerade belegt sind (für „3 von 5“); null = die App zählt nicht. Nie an den Server gesendet. */
	public function plaetzeGenutzt(): ?int;
}
