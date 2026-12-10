<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.0.0 – erzeugt aus pakete/lizenz/php/PlusNoetig.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Lizenz;

/**
 * Eine Plus-Aktion wurde ohne freigeschaltete Funktion versucht. PlusMiddleware macht daraus HTTP 403
 * {"fehler":"plus_noetig","funktion":"…"}; in Jobs und occ-Befehlen einfach abbrechen.
 *
 * @psalm-api
 */
final class PlusNoetig extends \RuntimeException {
	public function __construct(
		public readonly string $funktion,
	) {
		parent::__construct('Plus-Funktion nicht freigeschaltet: ' . $funktion);
	}
}
