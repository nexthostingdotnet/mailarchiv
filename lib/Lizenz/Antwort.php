<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.1.0 – erzeugt aus pakete/lizenz/php/Antwort.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Lizenz;

/**
 * Eine geprüfte, signierte Antwort des Lizenzservers (unveränderliches Wertobjekt).
 *
 * Umschlag: {"kid": "...", "daten": "<base64url JSON>", "signatur": "<base64url, 64 Byte>"}
 * Signiert ist die Bytefolge "nh-lizenz-antwort-v1\n" + kid + "\n" + daten (der base64url-Text).
 * Eine Antwort entsteht NUR über pruefen(); jeder Fehler wirft LizenzFehler('antwort_ungueltig', <Detail fürs Log>).
 *
 * @psalm-api
 */
final class Antwort {
	public const GRUENDE = ['unbekannt', 'abgelaufen', 'gesperrt', 'instanz_belegt', 'falsche_app', 'test_verbraucht', 'umzug_limit'];

	/**
	 * @param list<string> $funktionen
	 * @param array{kid: string, daten: string, signatur: string} $umschlag
	 */
	private function __construct(
		public readonly array $umschlag,
		public readonly bool $gueltig,
		public readonly ?string $grund,
		public readonly ?string $art,
		public readonly string $app,
		public readonly ?string $stufe,
		public readonly array $funktionen,
		public readonly ?int $plaetze,
		public readonly ?int $gueltigBis,
		public readonly ?int $fristBis,
		public readonly ?int $endetAm,
		public readonly string $instanz,
		public readonly string $kennung,
		public readonly ?string $adresse,
		public readonly ?string $schluesselFp,
		public readonly string $nonce,
		public readonly int $ausgestellt,
		public readonly ?string $hinweis,
		public readonly ?string $schluessel,
		public readonly ?string $inhaber,
		public readonly ?int $ueberlappungBis,
	) {
	}

	/**
	 * Prüft einen Umschlag vollständig.
	 *
	 * @param mixed $umschlag dekodiertes JSON des HTTP-Körpers bzw. gespeicherter Umschlag
	 * @param Instanz $instanz frisch gerechnete eigene Werte: instanz, kennung und adresse müssen in der Antwort stehen
	 * @param string|null $nonce erwartete Nonce (null beim erneuten Lesen aus dem Speicher)
	 * @param string|null $schluesselFp erwarteter Fingerabdruck; null = aus dem mitgelieferten Testschlüssel ableiten (nur bei „test“)
	 * @param int|null $jetzt bei frischen Antworten: Uhrzeit, gegen die „ausgestellt“ nicht in der Zukunft liegen darf
	 * @throws LizenzFehler
	 */
	public static function pruefen(mixed $umschlag, OeffentlicheSchluessel $schluessel, Instanz $instanz, ?string $nonce, ?string $schluesselFp, ?int $jetzt = null): self {
		if (!Sodium::vorhanden()) {
			throw new LizenzFehler('sodium_fehlt');
		}
		$kid = is_array($umschlag) ? self::text($umschlag, 'kid') : null;
		$daten = is_array($umschlag) ? self::text($umschlag, 'daten') : null;
		$signaturText = is_array($umschlag) ? self::text($umschlag, 'signatur') : null;
		if ($kid === null || $daten === null || $signaturText === null) {
			throw self::fehler('umschlag');
		}
		if (preg_match('/^[a-z0-9-]{1,32}$/D', $kid) !== 1) {
			throw self::fehler('kid_format');
		}
		if (strlen($daten) > 12000 || preg_match('/^[A-Za-z0-9_-]+$/D', $daten) !== 1) {
			throw self::fehler('daten_format');
		}
		$signatur = self::b64urlDekodieren($signaturText);
		if ($signatur === null || strlen($signatur) !== 64) {
			throw self::fehler('signatur_format');
		}
		$pk = $schluessel->fuer($kid);
		if ($pk === null) {
			throw self::fehler('kid_unbekannt');
		}
		try {
			$ok = sodium_crypto_sign_verify_detached($signatur, Paket::ZWECK_ANTWORT . "\n" . $kid . "\n" . $daten, $pk);
		} catch (\SodiumException) {
			$ok = false;
		}
		if (!$ok) {
			throw self::fehler('signatur');
		}

		// Ab hier ist der Inhalt echt vom Server. Trotzdem streng prüfen: Bindung und Typen.
		$json = self::b64urlDekodieren($daten);
		if ($json === null) {
			throw self::fehler('daten_format');
		}
		try {
			$d = json_decode($json, true, 4, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			throw self::fehler('daten_json');
		}
		if (!is_array($d)) {
			throw self::fehler('daten_json');
		}
		if (($d['v'] ?? null) !== 1) {
			throw self::fehler('version');
		}
		if (!isset($d['gueltig']) || !is_bool($d['gueltig'])) {
			throw self::fehler('feld_gueltig');
		}
		$gueltig = $d['gueltig'];
		if (($d['app'] ?? null) !== Paket::APP_ID) {
			throw self::fehler('app');
		}
		$dInstanz = self::text($d, 'instanz');
		if ($dInstanz === null || !hash_equals($instanz->instanz, $dInstanz)) {
			throw self::fehler('instanz');
		}
		// Prüfung Sicherheit-2, Befund 1: Der Server bindet über die Kennung. Eine Antwort, die für die Kennung einer
		// ANDEREN Nextcloud ausgestellt wurde (per curl mit unserer instanz angefordert), gilt hier nicht.
		$dKennung = self::text($d, 'kennung');
		if ($dKennung === null || !hash_equals($instanz->kennung, $dKennung)) {
			throw self::fehler('kennung');
		}
		// Adresse: gesendet bei pruefen/umzug/freigeben. Nur die Antwort auf „test“ hat keine (die App sendet dort
		// keine Adresse); sie gilt höchstens bis zur ersten Prüfung, die dann die Adresse mitbringt.
		$dAdresse = null;
		if (isset($d['adresse'])) {
			$dAdresse = self::text($d, 'adresse');
			if ($dAdresse === null || !hash_equals($instanz->adresse(), $dAdresse)) {
				throw self::fehler('adresse');
			}
		}
		$dNonce = self::text($d, 'nonce');
		if ($dNonce === null || preg_match('/^[A-Za-z0-9_-]{22}$/D', $dNonce) !== 1) {
			throw self::fehler('feld_nonce');
		}
		if ($nonce !== null && !hash_equals($nonce, $dNonce)) {
			throw self::fehler('nonce');
		}
		$ausgestellt = self::zeit($d, 'ausgestellt', true);
		if ($jetzt !== null && $ausgestellt > $jetzt + Paket::ZUKUNFT_TOLERANZ) {
			throw self::fehler('zukunft');
		}
		$ueberlappungBis = self::zeit($d, 'ueberlappung_bis', false);
		$inhaber = self::inhaber($d);

		// Testschlüssel (nur in der Antwort auf „test“)
		$testSchluessel = self::optString($d, 'schluessel');
		if ($testSchluessel !== null) {
			$norm = Schluessel::normalisieren($testSchluessel);
			if ($norm === null || $norm !== $testSchluessel || !Schluessel::istGueltig($norm)) {
				throw self::fehler('feld_schluessel');
			}
		}
		$fp = self::optString($d, 'schluessel_fp');
		$erwartetFp = $schluesselFp ?? ($testSchluessel !== null ? Schluessel::fingerabdruck($testSchluessel) : null);
		if ($erwartetFp === null) {
			// Antwort auf „test“ ohne Schlüssel: nur als Ablehnung zulässig, dann ohne Fingerabdruck
			if ($gueltig || $fp !== null) {
				throw self::fehler('schluessel_fp');
			}
		} elseif ($fp === null || !hash_equals($erwartetFp, $fp)) {
			throw self::fehler('schluessel_fp');
		}

		$grund = self::optString($d, 'grund');
		$art = self::optString($d, 'art');
		$fristBis = self::zeit($d, 'frist_bis', $gueltig);
		$funktionen = [];
		if ($gueltig) {
			if ($art !== 'abo' && $art !== 'test') {
				throw self::fehler('feld_art');
			}
			if ($dAdresse === null && $art !== 'test') {
				throw self::fehler('adresse');
			}
			if (!isset($d['funktionen']) || !is_array($d['funktionen']) || !array_is_list($d['funktionen'])) {
				throw self::fehler('feld_funktionen');
			}
			foreach ($d['funktionen'] as $f) {
				if (!is_string($f)) {
					throw self::fehler('feld_funktionen');
				}
				// unbekannte oder seltsame Namen werden ignoriert, nicht abgelehnt
				if (preg_match('/^[a-z][a-z0-9_]{1,30}$/D', $f) === 1) {
					$funktionen[] = $f;
				}
			}
			// Kulanz nie länger als 14 Tage ab Ausstellung, auch wenn der Server mehr sagt
			$fristBis = min((int)$fristBis, $ausgestellt + Paket::KULANZ_SEKUNDEN);
			// Während eines Umzugs gilt die alte Nextcloud höchstens bis zum Ende der Überlappung (7 Tage, Befund 2)
			if ($ueberlappungBis !== null) {
				$fristBis = min($fristBis, $ueberlappungBis);
			}
		} else {
			if ($grund === null) {
				throw self::fehler('feld_grund');
			}
			if ($art !== null && $art !== 'abo' && $art !== 'test') {
				throw self::fehler('feld_art');
			}
		}
		$plaetze = null;
		if (array_key_exists('plaetze', $d) && $d['plaetze'] !== null) {
			if (!is_int($d['plaetze']) || $d['plaetze'] < 0) {
				throw self::fehler('feld_plaetze');
			}
			$plaetze = $d['plaetze'];
		}
		$stufe = self::optString($d, 'stufe');
		if ($stufe !== null && preg_match('/^[a-z0-9_]{1,16}$/D', $stufe) !== 1) {
			throw self::fehler('feld_stufe');
		}
		$hinweis = self::optString($d, 'hinweis');
		if ($hinweis !== null && preg_match('/^[a-z_]{1,32}$/D', $hinweis) !== 1) {
			$hinweis = null;
		}

		return new self(
			['kid' => $kid, 'daten' => $daten, 'signatur' => $signaturText],
			$gueltig,
			$gueltig ? null : $grund,
			$art,
			Paket::APP_ID,
			$stufe,
			$funktionen,
			$plaetze,
			self::zeit($d, 'gueltig_bis', false),
			$fristBis,
			self::zeit($d, 'endet_am', false),
			$dInstanz,
			$dKennung,
			$dAdresse,
			$fp,
			$dNonce,
			$ausgestellt,
			$hinweis,
			$testSchluessel,
			$inhaber,
			$ueberlappungBis,
		);
	}

	/**
	 * „Lizenziert für …“: Firmenname aus dem Shop-Konto, höchstens 80 Zeichen, ohne Steuerzeichen.
	 *
	 * @param array<array-key, mixed> $d
	 */
	private static function inhaber(array $d): ?string {
		if (!isset($d['inhaber'])) {
			return null;
		}
		if (!is_string($d['inhaber']) || !mb_check_encoding($d['inhaber'], 'UTF-8')) {
			throw self::fehler('feld_inhaber');
		}
		$text = trim((string)preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $d['inhaber']));
		if ($text === '' || mb_strlen($text, 'UTF-8') > Paket::INHABER_MAX) {
			throw self::fehler('feld_inhaber');
		}
		return $text;
	}

	public static function b64urlDekodieren(string $text): ?string {
		if (preg_match('/^[A-Za-z0-9_-]*$/D', $text) !== 1) {
			return null;
		}
		$roh = base64_decode(strtr($text, '-_', '+/') . str_repeat('=', (4 - strlen($text) % 4) % 4), true);
		return $roh === false ? null : $roh;
	}

	/** Zeit im Format 2026-12-09T10:15:00Z als Unix-Sekunden. */
	public static function zeitLesen(string $text): ?int {
		$t = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $text, new \DateTimeZone('UTC'));
		if ($t === false || $t->format('Y-m-d\TH:i:s\Z') !== $text) {
			return null;
		}
		return $t->getTimestamp();
	}

	/**
	 * @param array<array-key, mixed> $d
	 * @psalm-return ($pflicht is true ? int : int|null)
	 */
	private static function zeit(array $d, string $feld, bool $pflicht): ?int {
		if (!isset($d[$feld])) {
			if ($pflicht) {
				throw self::fehler('feld_' . $feld);
			}
			return null;
		}
		$t = is_string($d[$feld]) ? self::zeitLesen($d[$feld]) : null;
		if ($t === null) {
			throw self::fehler('feld_' . $feld);
		}
		return $t;
	}

	/** @param array<array-key, mixed> $d */
	private static function optString(array $d, string $feld): ?string {
		if (!isset($d[$feld])) {
			return null;
		}
		$wert = self::text($d, $feld);
		if ($wert === null || $wert === '' || strlen($wert) > 64) {
			throw self::fehler('feld_' . $feld);
		}
		return $wert;
	}

	/** @param array<array-key, mixed> $d */
	private static function text(array $d, string $feld): ?string {
		return isset($d[$feld]) && is_string($d[$feld]) ? $d[$feld] : null;
	}

	private static function fehler(string $detail): LizenzFehler {
		return new LizenzFehler('antwort_ungueltig', $detail);
	}
}
