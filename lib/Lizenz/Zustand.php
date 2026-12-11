<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.1.0 – erzeugt aus pakete/lizenz/php/Zustand.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Lizenz;

/**
 * Zustand der Lizenz in der App (docs/SCHNITTSTELLE.md, Abschnitt 3.6).
 *
 * @psalm-api
 */
enum Zustand: string {
	case Keine = 'keine';
	case Test = 'test';
	case Aktiv = 'aktiv';
	case Kulanz = 'kulanz';
	case Abgelaufen = 'abgelaufen';
	case Gesperrt = 'gesperrt';
	case Belegt = 'belegt';

	/** Plus-Funktionen sind an */
	public function plusAn(): bool {
		return $this === self::Test || $this === self::Aktiv || $this === self::Kulanz;
	}
}
