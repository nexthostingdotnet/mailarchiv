<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.4.0 – erzeugt aus pakete/lizenz/php/HinweisQuelle.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Lizenz;

/**
 * Was jede App für Test- und Bewertungskarte liefert (Beschluss Reichweite 19.12., 1.3). Umsetzung in der App:
 * lib/Plus/Hinweise.php, eingetragen in Application::register (registerServiceAlias). Ohne Umsetzung zeigt die App
 * keine Karte.
 *
 * @psalm-api
 */
interface HinweisQuelle {
	/**
	 * Tabellen (ohne Präfix), deren Zeilen zusammen als „echte Nutzung“ zählen. Gezählt wird nur COUNT(*) beim Aufruf
	 * der Startansicht, kein Inhalt.
	 *
	 * @return list<string>
	 */
	public function nutzungsTabellen(): array;

	/** Ab so vielen Zeilen kommt die Testkarte in Frage. */
	public function schwelleTest(): int;

	/** Ab so vielen Zeilen kommt die Bewertungskarte in Frage. */
	public function schwelleBewertung(): int;

	/**
	 * Zusätzliche Zahlen für den Satz „Im Test …“ (z. B. 'gb' => 5). Die Plätze ('n') kommen aus
	 * FunktionenQuelle::plaetzeAusStufe('test'). Muss mit lizenz-server/src/config/lizenz.php übereinstimmen.
	 *
	 * @return array<string, int>
	 */
	public function imTestWerte(): array;
}
