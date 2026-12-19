<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Plus;

use OCA\MailArchiv\Lizenz\HinweisQuelle;

/**
 * Was diese App für Test- und Bewertungskarte liefert (Beschluss Reichweite 19.12., 1.3). Gehört der App, wird NICHT
 * von lizenz-kopieren überschrieben. Gezählt wird nur COUNT(*) der Tabellen, kein Inhalt.
 * Nutzung: archivierte Mails (ab 10 für die Testkarte, ab 50 für die Bewertung).
 *
 * @psalm-api
 */
class Hinweise implements HinweisQuelle {
	/** Dateiarchiv im Test in GB; muss zu lizenz-server/src/config/lizenz.php (zusaetze test) passen. */
	public const TEST_GB = 5;

	#[\Override]
	public function nutzungsTabellen(): array {
		return ['ma_mail'];
	}

	#[\Override]
	public function schwelleTest(): int {
		return 10;
	}

	#[\Override]
	public function schwelleBewertung(): int {
		return 50;
	}

	#[\Override]
	public function imTestWerte(): array {
		return ['gb' => self::TEST_GB];
	}
}
