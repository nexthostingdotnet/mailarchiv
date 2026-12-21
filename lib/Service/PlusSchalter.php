<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Service;

use OCA\MailArchiv\Lizenz\Lizenz;

/**
 * Die Plus-Merkmale, die die Verwaltung für gesperrte Auswahlen und Knöpfe braucht. Beim Laden der Seite im
 * Anfangszustand, danach bei jeder Übersicht, damit ein Teststart ohne Neuladen wirkt (Prüfbericht 20.12., W06).
 */
final class PlusSchalter {
	public const MERKMALE = ['postfaecher', 'konto_anmeldung', 'google_dienstkonto', 'journal', 'anhang_volltext', 'fristen', 'halt', 'pruefer', 'pruefexport', 'revision', 'anker', 'zeitstempel', 'vorlagen'];

	/** @return array<string, bool> */
	public static function alle(Lizenz $lizenz): array {
		$plus = [];
		foreach (self::MERKMALE as $f) {
			$plus[$f] = $lizenz->hat($f);
		}
		return $plus;
	}
}
