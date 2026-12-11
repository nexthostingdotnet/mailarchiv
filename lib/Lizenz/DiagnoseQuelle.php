<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.1.0 – erzeugt aus pakete/lizenz/php/DiagnoseQuelle.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Lizenz;

/**
 * Was jede App zum Diagnosebericht und zur anonymen Nutzungsstatistik beiträgt. Umsetzung in der App:
 * lib/Diagnose/AppDiagnose.php, eingetragen in Application::register() mit
 *
 *   $context->registerServiceAlias(\OCA\<App>\Lizenz\DiagnoseQuelle::class, AppDiagnose::class);
 *
 * Fehlt die Umsetzung, gibt es Bericht und Statistik trotzdem, nur ohne den Teil der App.
 *
 * Regeln: Nur Zahlen, Ja/Nein und feste Kürzel. Nie Namen, Mailadressen, Adressen, Betreffs, Dateinamen, Inhalte von
 * Meldungen, Rechnungen oder Mails, Zugangsdaten, Kennungen von Kanälen oder Postfächern.
 *
 * @psalm-api
 */
interface DiagnoseQuelle {
	/**
	 * Gesundheitschecks für den Diagnosebericht (nur für den Admin, der ihn selbst weitergibt): Schlüssel in
	 * snake_case, Werte Zahl, Ja/Nein oder ein kurzes festes Kürzel (höchstens 40 Zeichen, wird zusätzlich bereinigt).
	 *
	 * @return array<string, int|bool|string|null>
	 */
	public function gesundheit(): array;

	/**
	 * Zählwerte für die Statistik, gesendet nur als Bereich (Bereich::klein, 0 | 1-10 | 11-50 | …).
	 * Schlüssel müssen beim Lizenzserver erlaubt sein (config/lizenz.php → statistik).
	 *
	 * @return array<string, int>
	 */
	public function nutzung(): array;

	/**
	 * Große Zählwerte (z. B. archivierte Mails), gesendet nur als Bereich (Bereich::gross, 0 | 1-1000 | …).
	 *
	 * @return array<string, int>
	 */
	public function nutzungGross(): array;

	/**
	 * Welche Funktionen eingerichtet bzw. eingeschaltet sind (nur ja/nein). Schlüssel wie bei nutzung().
	 *
	 * @return array<string, bool>
	 */
	public function funktionenAktiv(): array;

	/**
	 * PHP-Erweiterungen, die für diese App zusätzlich wichtig sind (z. B. 'imap', 'xsl').
	 *
	 * @return list<string>
	 */
	public function erweiterungen(): array;

	/**
	 * Strenger Bericht (Meldestelle, Hinweisgeberschutz): Aus dem Nextcloud-Log kommen nur Zeit, Stufe, Klasse,
	 * Datei und Zeile, kein Meldungstext.
	 */
	public function streng(): bool;
}
