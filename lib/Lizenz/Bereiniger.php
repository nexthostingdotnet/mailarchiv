<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.1.0 – erzeugt aus pakete/lizenz/php/Bereiniger.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Lizenz;

/**
 * Macht Texte aus dem Nextcloud-Log für den Diagnosebericht unkenntlich, bevor ein Admin sie an den Support schickt:
 * bekannte Werte der Instanz (Hostnamen, Datenordner, Nutzerkennungen, Datenbank), Mailadressen, URLs, IP-Adressen,
 * Pfade (bis auf Code-Dateien der App), Inhalte in Anführungszeichen, lange Kennungen und Zahlen, Werte hinter
 * password=/token=/… Lieber zu viel als zu wenig: Ein Bericht soll zeigen, WAS schiefging, nicht WEM oder WOMIT.
 *
 * @psalm-api
 */
final class Bereiniger {
	public const MAX_LAENGE = 300;

	/**
	 * @param list<string> $bekannt Werte, die nie im Bericht stehen dürfen (Hostnamen, Pfade, Nutzerkennungen …)
	 */
	public static function text(string $text, array $bekannt = []): string {
		// Steuerzeichen und ungültiges UTF-8 weg, Zeilenumbrüche zu Leerzeichen
		$text = (string)preg_replace('/[\x00-\x1F\x7F]+/', ' ', self::utf8($text));
		$ersetzungen = [
			// Werte hinter Geheimnis-Namen (password=…, "token": "…", Authorization: Bearer …)
			'/\b(bearer|basic)\s+[A-Za-z0-9._~+\/=\-]{8,}/iu' => '$1 [hidden]',
			'/\b(pass(?:word|wort)?|pwd|secret|geheimnis|token|api[_-]?key|key|schluessel|authorization|cookie|session(?:id)?)(\s*[=:]\s*)(?!(?:bearer|basic) \[hidden\])("[^"]*"|\'[^\']*\'|\S+)/iu' => '$1$2[hidden]',
			// URLs (vor Mail und Pfad: sie enthalten beides)
			'#\b[a-z][a-z0-9+.\-]{1,15}://[^\s\'"<>]+#iu' => '[url]',
			// Mailadressen
			'/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/iu' => '[email]',
			// Hostnamen (imap.firma.de, db-intern.firma.lan); Code-Dateien (*.php) bleiben stehen
			'/(?<![\w\/.@\-])(?:[a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?\.)+(?!php\b)[a-z]{2,24}\b(?![\/.\-]?\w)/iu' => '[host]',
			// IPv4
			'/(?<![\d.])(?:\d{1,3}\.){3}\d{1,3}(?![\d.])/' => '[ip]',
			// Windows-Pfade
			'/\b[A-Za-z]:\\\\[^\s\'"]*/' => '[path]',
		];
		foreach ($ersetzungen as $muster => $ersatz) {
			$text = (string)preg_replace($muster, $ersatz, $text);
		}
		$text = self::ipv6($text);
		$text = self::pfade($text);
		// erst nach Mail, URL und Pfad: sonst bliebe von max@firma.de der Teil vor dem @ stehen
		$text = self::bekannteErsetzen($text, $bekannt);
		$weitere = [
			// Inhalte in Anführungszeichen (Datenbankfehler zitieren Werte, Nextcloud zitiert Dateinamen)
			'/"[^"]{1,500}"/u' => '"…"',
			"/'[^']{1,500}'/u" => "'…'",
			'/«[^»]{1,500}»|„[^“”]{1,500}[“”]/u' => '„…“',
			// UUIDs, lange Hex-Werte (Hashes, Kennungen), lange Zufallskennungen mit Ziffern, lange Zahlen
			'/\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b/i' => '[id]',
			'/\b[0-9a-f]{16,}\b/i' => '[id]',
			// ohne „/“ und nicht vor „.php“: Code-Dateien wie lib/Migration/Version1000Date….php bleiben lesbar
			'/(?<![\w\\\\])(?=[A-Za-z0-9+_\-]*\d)(?=[A-Za-z0-9+_\-]*[A-Za-z])[A-Za-z0-9+_\-]{20,}+(?!\.php)={0,2}/' => '[id]',
			'/\b\d{6,}\b/' => '[number]',
		];
		foreach ($weitere as $muster => $ersatz) {
			$text = (string)preg_replace($muster, $ersatz, $text);
		}
		$text = trim((string)preg_replace('/\s{2,}/', ' ', $text));
		if (mb_strlen($text) > self::MAX_LAENGE) {
			$text = mb_substr($text, 0, self::MAX_LAENGE - 1) . '…';
		}
		return $text;
	}

	/**
	 * Klassenname einer Ausnahme: nur ein echter PHP-Klassenname bleibt stehen, sonst „?“.
	 */
	public static function klasse(string $klasse): string {
		return preg_match('/^\\\\?[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*){0,10}$/D', $klasse) === 1 && strlen($klasse) <= 200
			? ltrim($klasse, '\\') : '?';
	}

	/**
	 * Datei einer Ausnahme: innerhalb der App relativ (lib/Service/X.php), sonst nur der Dateiname einer Code-Datei.
	 */
	public static function datei(string $datei, string $appId): string {
		$datei = str_replace('\\', '/', $datei);
		$teil = '/' . $appId . '/';
		$pos = strrpos($datei, $teil);
		if ($pos !== false) {
			$rel = substr($datei, $pos + strlen($teil));
			if (preg_match('#^(lib|appinfo|templates)/[A-Za-z0-9_./-]{1,200}\.php$#D', $rel) === 1 && !str_contains($rel, '..')) {
				return $rel;
			}
		}
		$name = basename($datei);
		return preg_match('/^[A-Za-z0-9_.-]{1,100}\.php$/D', $name) === 1 ? $name : '[path]';
	}

	/** @param list<string> $bekannt */
	private static function bekannteErsetzen(string $text, array $bekannt): string {
		$liste = array_values(array_unique(array_filter(array_map('trim', $bekannt), static fn (string $w): bool => mb_strlen($w) >= 3)));
		// längste zuerst, damit „cloud.firma.de“ vor „firma“ ersetzt wird
		usort($liste, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
		foreach ($liste as $wert) {
			$text = (string)preg_replace('/' . preg_quote($wert, '/') . '/iu', '[hidden]', $text);
		}
		return $text;
	}

	/** IPv6: mindestens zwei Doppelpunkte und entweder „::“, ein Hex-Buchstabe oder viele Gruppen (keine Uhrzeiten). */
	private static function ipv6(string $text): string {
		return (string)preg_replace_callback('/(?<![\w:.\/])[0-9A-Fa-f]{0,4}(?::[0-9A-Fa-f]{0,4}){2,7}(?:%\w+)?(?![\w:])/', static function (array $m): string {
			$w = $m[0];
			$doppel = str_contains($w, '::');
			$buchstabe = preg_match('/[A-Fa-f]/', $w) === 1;
			$gruppen = substr_count($w, ':');
			return ($doppel || $buchstabe || $gruppen >= 5) && preg_match('/[0-9A-Fa-f]/', $w) === 1 ? '[ip]' : $w;
		}, $text);
	}

	/**
	 * Unix-Pfade: Code-Dateien von Apps werden auf „apps/<app>/lib/…php“ gekürzt (ohne den Ort der Installation),
	 * alles andere (Datenordner, Nutzerordner, Dateinamen) wird zu [path].
	 */
	private static function pfade(string $text): string {
		return (string)preg_replace_callback('#(?<![\w.>])(?:~|\.{1,2})?(?:/[^\s/\'"():,;\[\]<>]+){2,}/?#u', static function (array $m): string {
			$pfad = $m[0];
			if (preg_match('#/((?:custom_)?apps(?:-extra)?/[a-z0-9_]{2,40}/(?:lib|appinfo|templates)/[A-Za-z0-9_./-]{1,200}\.php)$#D', $pfad, $t) === 1 && !str_contains($t[1], '..')) {
				return $t[1];
			}
			if (preg_match('#/((?:lib|core|3rdparty)/[A-Za-z0-9_./-]{1,200}\.php)$#D', $pfad, $t) === 1 && !str_contains($pfad, '/data/') && !str_contains($t[1], '..')) {
				return $t[1];
			}
			return '[path]';
		}, $text);
	}

	private static function utf8(string $text): string {
		if (mb_check_encoding($text, 'UTF-8')) {
			return $text;
		}
		return (string)mb_convert_encoding($text, 'UTF-8', 'UTF-8');
	}
}
