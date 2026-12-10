<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.0.0 – erzeugt aus pakete/lizenz/php/Gratis.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Lizenz;

/**
 * Markiert eine Controller-Methode ausdrücklich als Gratis-Funktion (keine Lizenzprüfung). Gegenstück zu #[Plus];
 * PlusRoutenTest verlangt an jeder Route eines von beiden, damit keine Plus-Aktion die Prüfung vergisst.
 *
 * @psalm-api
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final class Gratis {
}
