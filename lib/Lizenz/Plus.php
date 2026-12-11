<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.1.0 – erzeugt aus pakete/lizenz/php/Plus.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Lizenz;

/**
 * Markiert eine Controller-Methode als Plus-Aktion. PlusMiddleware prüft vor dem Aufruf serverseitig
 * Lizenz::hat($funktion) und antwortet sonst mit 403 {"fehler":"plus_noetig"} (Prüfung LIZENZ-1, Befund 8).
 *
 *   #[Plus('fristen')]
 *   public function fristSetzen(…): JSONResponse { … }
 *
 * Jede Route einer App trägt entweder #[Plus(…)] oder #[Gratis]; PlusRoutenTest prüft das in der CI.
 * Lesen und Exportieren vorhandener Daten ist immer #[Gratis] (docs/SCHNITTSTELLE.md 3.8).
 *
 * @psalm-api
 */
#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
final class Plus {
	public function __construct(
		public readonly string $funktion,
	) {
	}
}
