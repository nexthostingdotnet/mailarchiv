<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Plus;

use OCA\MailArchiv\Lizenz\InhaltQuelle;
use OCA\MailArchiv\Service\Aufbewahrungssaetze;

/**
 * Gepflegte Inhalte dieser App (SCHNITTSTELLE 3.15): Vorschlagssätze für Aufbewahrungsfristen mehrerer Länder mit
 * Rechtsgrundlage, mit Plus „fristen“. Ohne Plus bleibt der eingebaute Satz Deutschland.
 *
 * @psalm-api
 */
class GepflegteInhalte implements InhaltQuelle {
	#[\Override]
	public function inhaltPakete(): array {
		return [Aufbewahrungssaetze::PAKET => 'fristen'];
	}

	#[\Override]
	public function inhaltPruefen(string $paket, array $inhalt): bool {
		return $paket === Aufbewahrungssaetze::PAKET && Aufbewahrungssaetze::inhaltGueltig($inhalt);
	}
}
