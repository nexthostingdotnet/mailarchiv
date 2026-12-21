<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.5.1 – erzeugt aus pakete/lizenz/php/FunktionenEinschraenkung.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Lizenz;

/**
 * Freiwillige Ergänzung zur FunktionenQuelle: Die Klasse der App, die FunktionenQuelle umsetzt, kann zusätzlich diese
 * Schnittstelle umsetzen. Dann zeigt die Plus-Seite eine freigeschaltete Funktion, die gerade nur eingeschränkt läuft,
 * nicht als „aktiv“, sondern als dritten Zustand mit kurzer Erklärung (Prüfbericht 20.12., W07: im Test nur
 * Schnellcheck statt Prüfung gegen EN 16931). Nur Anzeige; durchsetzen muss die App selbst.
 *
 * @psalm-api
 */
interface FunktionenEinschraenkung {
	/**
	 * Freigeschaltete Funktionen, die gerade nur eingeschränkt nutzbar sind, je Name eine kurze übersetzte Erklärung.
	 * Die Lizenz wird übergeben, damit die Quelle selbst keine Abhängigkeit auf Lizenz braucht (Lizenz hängt an ihr).
	 *
	 * @return array<string, string>
	 */
	public function eingeschraenkt(Lizenz $lizenz): array;
}
