<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.1.0 – erzeugt aus pakete/lizenz/php/Schluessel.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)
//
// Diese Datei ist in App, Lizenzserver und Shop-Modul GLEICH (nur die namespace-Zeile unterscheidet sich).
// Sie hängt von nichts ab außer PHP selbst. Format siehe docs/SCHNITTSTELLE.md, Abschnitt 3.4.

namespace OCA\MailArchiv\Lizenz;

/**
 * Lizenzschlüssel: NH<Art>1-GGGGG-GGGGG-GGGGG-GGGGG-GGGGG-GGGGG-PPPP
 *  - Art: M Meldestelle, E E-Rechnung, A Mail-Archiv, N NIS2-Cockpit, T Test, X reserviert
 *  - 30 Zeichen Zufall (Crockford-Base32, 150 Bit), PPPP = Prüfzeichen (20 Bit aus SHA-256)
 *
 * @psalm-api
 */
final class Schluessel {
	/** Crockford-Base32 ohne I, L, O, U */
	public const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
	public const MUSTER = '/^NH[MEANUTX]1(-[0-9A-HJKMNP-TV-Z]{5}){6}-[0-9A-HJKMNP-TV-Z]{4}$/D';
	/** Zufallszeichen je Schlüssel (je 5 Bit = 150 Bit) */
	public const ZUFALL_ZEICHEN = 30;
	/** Länge ohne Bindestriche: NH?1 + Zufall + Prüfzeichen */
	public const LAENGE = 38;
	public const ARTEN = ['M' => 'meldestelle', 'E' => 'erechnung', 'A' => 'mailarchiv', 'N' => 'nis2cockpit', 'U' => 'unterweisung', 'T' => null, 'X' => null];

	/**
	 * Bringt eine Eingabe in die Normalform (Großschrift, Gruppen mit Bindestrich).
	 * Liefert null, wenn danach Länge oder Zeichen nicht stimmen. Prüft das Prüfzeichen NICHT (siehe istGueltig()).
	 */
	public static function normalisieren(#[\SensitiveParameter] string $eingabe): ?string {
		$s = strtoupper($eingabe);
		$s = (string)preg_replace('/[\s\-]+/u', '', $s);
		$s = strtr($s, ['O' => '0', 'I' => '1', 'L' => '1']);
		if (strlen($s) !== self::LAENGE || !preg_match('/^NH[MEANUTX]1[0-9A-HJKMNP-TV-Z]{34}$/D', $s)) {
			return null;
		}
		$k = substr($s, 0, 4);
		for ($i = 0; $i < 6; $i++) {
			$k .= '-' . substr($s, 4 + 5 * $i, 5);
		}
		$k .= '-' . substr($s, 34, 4);
		return $k;
	}

	/** Prüft Format und Prüfzeichen eines schon normalisierten Schlüssels. */
	public static function istGueltig(#[\SensitiveParameter] string $schluessel): bool {
		if (preg_match(self::MUSTER, $schluessel) !== 1) {
			return false;
		}
		$praefix = substr($schluessel, 0, 4);
		$zufall = str_replace('-', '', substr($schluessel, 5, 35));
		$pz = substr($schluessel, 41, 4);
		return hash_equals(self::pruefzeichen($praefix, $zufall), $pz);
	}

	/** Die ersten 20 Bit von SHA-256("nh-lizenz-pz-v1\n" + Präfix + Zufall) als 4 Crockford-Zeichen. */
	public static function pruefzeichen(string $praefix, string $zufall): string {
		$h = hash('sha256', "nh-lizenz-pz-v1\n" . $praefix . $zufall, true);
		$bits = (ord($h[0]) << 12) | (ord($h[1]) << 4) | (ord($h[2]) >> 4);
		$out = '';
		for ($i = 3; $i >= 0; $i--) {
			$out .= self::ALPHABET[($bits >> (5 * $i)) & 31];
		}
		return $out;
	}

	/** Neuer Schlüssel (für Lizenzserver und Shop; die App erzeugt nie Schlüssel). */
	public static function erzeugen(string $art): string {
		if (!array_key_exists($art, self::ARTEN)) {
			throw new \InvalidArgumentException('unbekannte Art');
		}
		// je Zeichen ein Zufallsbyte, davon die unteren 5 Bit (256 ist durch 32 teilbar, also gleichverteilt): 150 Bit
		$zufall = '';
		foreach (str_split(random_bytes(self::ZUFALL_ZEICHEN)) as $byte) {
			$zufall .= self::ALPHABET[ord($byte) & 31];
		}
		$praefix = 'NH' . $art . '1';
		$schluessel = self::normalisieren($praefix . $zufall . self::pruefzeichen($praefix, $zufall));
		if ($schluessel === null) {
			throw new \LogicException('Schlüssel konnte nicht gebildet werden');
		}
		return $schluessel;
	}

	/** hex(SHA-256("nh-lizenz-hash-v1\n" + Schlüssel)) – nur dieser Wert liegt auf dem Lizenzserver. */
	public static function hash(#[\SensitiveParameter] string $schluessel): string {
		return hash('sha256', "nh-lizenz-hash-v1\n" . $schluessel);
	}

	/** Erste 8 Hex-Zeichen von SHA-256("nh-lizenz-fp-v1\n" + Schlüssel) – für Anzeige, Antwort und Log. */
	public static function fingerabdruck(#[\SensitiveParameter] string $schluessel): string {
		return substr(hash('sha256', "nh-lizenz-fp-v1\n" . $schluessel), 0, 8);
	}

	/** Art-Buchstabe (M, E, A, T, X) eines normalisierten Schlüssels. */
	public static function art(#[\SensitiveParameter] string $schluessel): string {
		return $schluessel[2];
	}

	/** App-ID, für die ein Schlüssel gekauft wurde; null bei Test- und reservierten Schlüsseln. */
	public static function appFuerArt(string $art): ?string {
		return self::ARTEN[$art] ?? null;
	}

	/** Verdeckte Form für die Anzeige: NHM1-•••••-•••••-•••••-•••••-•••••-•••••-J5F2 */
	public static function verdeckt(#[\SensitiveParameter] string $schluessel): string {
		return substr($schluessel, 0, 4) . str_repeat('-•••••', 6) . '-' . substr($schluessel, -4);
	}
}
