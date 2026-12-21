<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.5.1 – erzeugt aus pakete/lizenz/php/Paket.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Lizenz;

/**
 * Feste Werte des Lizenzpakets. Adresse und Schlüssel sind Konstanten. Eine Test-Überschreibung über config.php
 * ('nh_lizenz' => ['test_url' => …, 'test_pubkeys' => […]]) wirkt NUR, wenn TESTMODUS true ist – das setzt allein
 * ops/wsl/app-einspielen.sh in der eingespielten Entwicklungs-Kopie. Im Repo und in jedem Release steht false;
 * ops/release.sh bricht sonst ab (Prüfung LIZENZ-1, Befund 3). So wird config.php nie zum Generalschlüssel.
 *
 * @psalm-api
 */
final class Paket {
	public const APP_ID = 'mailarchiv';
	public const VERSION = '1.5.1';
	public const SERVER = 'https://lizenz.nexthosting.net/api/v1/';
	public const SHOP = 'https://nexthosting.net/apps';
	/** Adresse der Shop-Seite je App, wenn sie von der App-ID abweicht (Erik 18.12.: /apps/erechnung war 404) */
	public const SHOP_SEITEN = ['erechnung' => 'e-rechnung', 'mailarchiv' => 'mail-archiv', 'nis2cockpit' => 'nis2-cockpit', 'unterweisung' => 'unterweisungen'];

	public static function shopSeite(): string {
		/** @var array<string, string> $seiten */
		$seiten = self::SHOP_SEITEN;
		return self::SHOP . '/' . ($seiten[self::APP_ID] ?? self::APP_ID);
	}
	public const KUNDENBEREICH = 'https://nexthosting.net/account';
	public const ZWECK_ANTWORT = 'nh-lizenz-antwort-v1';
	/** Server-Leistungen (SCHNITTSTELLE 3.13, 3.15): eigene Zweckzeilen */
	public const ZWECK_INHALT = 'nh-lizenz-inhalt-v1';
	public const ZWECK_ANKER = 'nh-lizenz-anker-v1';
	/** Test-Überschreibung aus config.php zulassen? Nur Entwicklungs-Kopien (siehe oben). */
	public const TESTMODUS = false;
	/** nur für PHPUnit (setzt kein Nextcloud-Code); Produktivcode fragt testmodus() */
	public static bool $phpunitTestmodus = false;
	/** Antwort mit „ausgestellt“ so weit in der Zukunft wird verworfen (verstellter Server) */
	public const ZUKUNFT_TOLERANZ = 600;
	/** „Lizenziert für“ höchstens so viele Zeichen */
	public const INHABER_MAX = 80;

	/** Kulanz ohne Kontakt (Obergrenze für frist_bis, die App rechnet nie länger) */
	public const KULANZ_SEKUNDEN = 14 * 86400;
	/** ab hier gilt ein gültiger Stand als „Kulanz“ statt „aktiv“ */
	public const AKTIV_SEKUNDEN = 48 * 3600;
	/** liegt die Uhr so weit vor dem letzten Kontakt, gilt die Systemzeit als falsch */
	public const UHR_TOLERANZ = 48 * 3600;
	/** Tagesprüfung: frühestens so lange nach dem letzten Erfolg (+ fester Versatz 0–6 h) */
	public const PRUEF_ABSTAND = 24 * 3600;
	public const VERSATZ_MAX = 6 * 3600;
	/** „Jetzt prüfen“ höchstens einmal je Minute */
	public const SOFORT_ABSTAND = 60;
	/** Sicherheit-5, Befund 119: nach „instanz_belegt“ einmal so bald erneut prüfen (höchstens einmal je NACHPRUEF_SPERRE) */
	public const BELEGT_NACHPRUEFEN = 3600;
	public const NACHPRUEF_SPERRE = 24 * 3600;
	/** Hintergrundprüfung höchstens so oft (außer der Nachprüfung nach instanz_belegt) */
	public const JOB_ABSTAND = 6 * 3600;
	/** Antworten über dieser Größe werden verworfen */
	public const MAX_ANTWORT_BYTES = 8192;
	/** Antwort auf „inhalt“ (Paket bis 1 MiB als base64url plus Umschlag; bis 1.5.0 512 KiB) */
	public const MAX_INHALT_BYTES = 1572864;
	public const MAX_PAKET_BYTES = 1048576;
	/** Inhaltspakete: Abruf höchstens einmal am Tag (+ Versatz), nach Fehlschlag frühestens nach 6 h erneut */
	public const INHALT_ABSTAND = 24 * 3600;
	public const INHALT_FEHLER_ABSTAND = 6 * 3600;
	/** Anker-Quittung: Serverzeit höchstens so weit neben der eigenen Uhr */
	public const ANKER_ZEIT_TOLERANZ = 600;
	/**
	 * Eine Quittung belegt einen Tag nur, wenn sie zwischen dessen Beginn (00:00 UTC, ein Tag Spielraum davor für lokale
	 * Tage) und höchstens so vielen Tagen
	 * danach ausgestellt wurde (Nachholen bis 7 Tage plus Puffer). Ein später ausgestellter Anker für einen alten Tag
	 * beweist nichts über dessen damaligen Stand (Prüfung Plus-Server, Befund 1); der Server stellt ihn auch nicht aus.
	 */
	public const ANKER_TAG_SPAETESTENS = 9;
	public const ZEITLIMIT = 10;

	public static function testmodus(): bool {
		/** @psalm-suppress TypeDoesNotContainType, RedundantCondition die Konstante ändert sich beim Einspielen */
		return self::TESTMODUS === true || self::$phpunitTestmodus;
	}
}
