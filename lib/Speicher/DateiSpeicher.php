<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Speicher;

/**
 * Dateiarchiv in den App-Daten: dat/<erste 3 Hex>/<sha256>.bin. Gleiche Regeln wie für Mails (nie überschreiben,
 * Prüfsumme nach dem Schreiben). Außerhalb der Nutzer-Dateien, damit niemand per WebDAV ändern oder löschen kann.
 * Getrennt von eml/: Der Löschlauf des Mail-Archivs erreicht diese Dateien nicht (dessen Schlüssel passen nur auf eml/).
 */
class DateiSpeicher extends AppDataSpeicher {
	protected const ORDNER = 'dat';
	protected const ENDUNG = '.bin';

	#[\Override]
	public function art(): string {
		return 'appdata';
	}
}
