<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Speicher;

/**
 * Wählt den Speicher. Phase 1/2: nur App-Daten (Stufe 1). S3 mit Object Lock (Stufe 3) kommt in Phase 3
 * (siehe docs/PHASE3-C-mailarchiv.md); dann wird hier nach Einstellung und je Mail nach ma_mail.speicher gewählt.
 */
class SpeicherVerwaltung {
	public function __construct(
		private AppDataSpeicher $appData,
	) {
	}

	public function aktiv(): Speicher {
		return $this->appData;
	}

	public function fuer(string $art): Speicher {
		if ($art === 'appdata') {
			return $this->appData;
		}
		throw new SpeicherFehler('speicher_unbekannt');
	}
}
