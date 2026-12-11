<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Datei;

use OCA\MailArchiv\Service\Frist;

/**
 * Arten im Dateiarchiv und ihre voreingestellte Aufbewahrung in Jahren (ab Ende des Kalenderjahres der Ablage).
 * Die Jahre sind nur eine Voreinstellung nach den in Deutschland üblichen Fristen (Buchungsbelege 8 Jahre seit 2025,
 * Handels- und Geschäftsbriefe 6, Jahresabschlüsse 10); die Verwaltung kann sie ändern. Rein, ohne Nextcloud testbar.
 */
final class DateiArt {
	public const ARTEN = ['beleg', 'erechnung', 'vertrag', 'brief', 'abschluss', 'sonstiges'];
	/** „auto“ nur als Wunsch bei der Zufuhr: E-Rechnung erkennen, sonst Beleg */
	public const AUTO = 'auto';
	public const JAHRE = ['beleg' => 8, 'erechnung' => 8, 'vertrag' => 10, 'brief' => 6, 'abschluss' => 10, 'sonstiges' => 0];
	public const JAHRE_MAX = 30;

	/** Wunsch-Art (Regel, Ordner, Hochladen) gültig? */
	public static function gueltig(?string $art, bool $autoErlaubt = true): bool {
		return $art !== null && (in_array($art, self::ARTEN, true) || ($autoErlaubt && $art === self::AUTO));
	}

	/**
	 * Endgültige Art: Eine erkannte E-Rechnung (XRechnung/UBL oder CII, auch ZUGFeRD-XML) ist immer „erechnung“,
	 * sonst gilt der Wunsch, bei „auto“ oder Unbekanntem „beleg“.
	 */
	public static function bestimmen(?string $wunsch, string $name, string $anfang): string {
		if (self::istERechnung($name, $anfang)) {
			return 'erechnung';
		}
		return $wunsch !== null && in_array($wunsch, self::ARTEN, true) ? $wunsch : 'beleg';
	}

	/** Prüft die ersten Bytes einer XML-Datei auf die Namensräume von UBL-Rechnung/-Gutschrift und CII. */
	public static function istERechnung(string $name, string $anfang): bool {
		$endung = strtolower(pathinfo($name, PATHINFO_EXTENSION));
		if ($endung !== 'xml' && !str_starts_with(ltrim($anfang, "\xEF\xBB\xBF \t\r\n"), '<')) {
			return false;
		}
		return preg_match('#urn:oasis:names:specification:ubl:schema:xsd:(Invoice|CreditNote)-2|urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100#', $anfang) === 1;
	}

	/**
	 * Ende der Aufbewahrung: 31.12., 23:59:59 deutscher Zeit, des Jahres der Ablage plus Jahre; 0 Jahre = keine Frist
	 * (null). Wie bei Mails (Frist::bis): In UTC gerechnet zeigte die Oberfläche in Mitteleuropa den 1.1. des Folgejahres.
	 */
	public static function fristBis(int $archiviertAm, int $jahre): ?int {
		if ($jahre <= 0) {
			return null;
		}
		return Frist::bis($archiviertAm, min($jahre, self::JAHRE_MAX) * 12, 'jahresende');
	}

	/**
	 * Dateiname für Anzeige und Export: ohne Pfad, ohne Steuerzeichen, höchstens 255 Bytes (UTF-8 sauber gekürzt).
	 */
	public static function name(string $name): string {
		$name = basename(str_replace('\\', '/', $name));
		$name = preg_replace('/[\x00-\x1F\x7F]/u', '', mb_scrub($name, 'UTF-8')) ?? '';
		$name = trim($name);
		if ($name === '' || $name === '.' || $name === '..') {
			$name = 'datei';
		}
		while (strlen($name) > 255) {
			$name = mb_substr($name, 0, mb_strlen($name) - 1);
		}
		return $name;
	}
}
