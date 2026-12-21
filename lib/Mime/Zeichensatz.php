<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Mime;

/**
 * Zeichensätze und kodierte Kopfzeilen (RFC 2047/2231) nach UTF-8. Unbekanntes wird als Windows-1252 gelesen,
 * Ungültiges ersetzt – nie eine Ausnahme, weil kaputte Mails trotzdem archiviert und angezeigt werden müssen.
 * Nullbytes fallen weg: PostgreSQL schneidet Werte daran ab. Der Betreff der Zeile wiche dann für immer von der Datei ab,
 * und die Mail gälte beim Löschen als in der Datenbank verändert. Das Original bleibt unangetastet.
 */
final class Zeichensatz {
	public static function utf8(string $s, ?string $charset): string {
		$cs = strtolower(trim((string)$charset, " \t\"'"));
		if ($cs === '' || $cs === 'us-ascii' || $cs === 'utf-8' || $cs === 'utf8') {
			if (mb_check_encoding($s, 'UTF-8')) {
				return str_replace("\0", '', $s);
			}
			$cs = 'windows-1252';
		}
		if ($cs === 'iso-8859-1' || $cs === 'latin1') {
			$cs = 'windows-1252';
		}
		$aus = null;
		try {
			if (in_array(strtolower($cs), array_map('strtolower', mb_list_encodings()), true)) {
				$aus = mb_convert_encoding($s, 'UTF-8', $cs);
			}
		} catch (\ValueError) {
			$aus = null;
		}
		if (!is_string($aus)) {
			$i = @iconv($cs, 'UTF-8//IGNORE', $s);
			$aus = is_string($i) ? $i : mb_convert_encoding($s, 'UTF-8', 'Windows-1252');
		}
		return str_replace("\0", '', mb_scrub($aus, 'UTF-8'));
	}

	/** Kopfzeile mit „encoded words“ dekodieren. */
	public static function kopf(string $roh): string {
		$roh = trim(preg_replace('/\r?\n[ \t]+/', ' ', $roh) ?? $roh);
		if (!str_contains($roh, '=?')) {
			return self::utf8($roh, null);
		}
		// Leerraum zwischen zwei kodierten Wörtern gehört nicht zum Text (RFC 2047 6.2)
		$roh = preg_replace('/(\?=)\s+(=\?)/', '$1$2', $roh) ?? $roh;
		$aus = preg_replace_callback('/=\?([^?]+)\?([bqBQ])\?([^?]*)\?=/', static function (array $m): string {
			$cs = explode('*', $m[1])[0];
			if (strtolower($m[2]) === 'b') {
				$bytes = base64_decode($m[3], false);
			} else {
				$bytes = quoted_printable_decode(str_replace('_', ' ', $m[3]));
			}
			return self::utf8($bytes, $cs);
		}, $roh);
		return self::utf8($aus ?? $roh, null);
	}

	/**
	 * Parameter einer Kopfzeile (Content-Type, Content-Disposition), inkl. RFC 2231 (name*=utf-8''…, name*0*=…).
	 *
	 * @return array{0: string, 1: array<string, string>} Hauptwert (klein) und Parameter
	 */
	public static function parameter(string $roh): array {
		$roh = preg_replace('/\r?\n[ \t]+/', ' ', $roh) ?? $roh;
		$teile = [];
		$aktuell = '';
		$inZitat = false;
		$len = strlen($roh);
		for ($i = 0; $i < $len; $i++) {
			$c = $roh[$i];
			if ($c === '"' && ($i === 0 || $roh[$i - 1] !== '\\')) {
				$inZitat = !$inZitat;
			}
			if ($c === ';' && !$inZitat) {
				$teile[] = $aktuell;
				$aktuell = '';
				continue;
			}
			$aktuell .= $c;
		}
		$teile[] = $aktuell;
		$haupt = strtolower(trim(array_shift($teile)));
		$param = [];
		$fortsetzung = [];
		foreach ($teile as $t) {
			$pos = strpos($t, '=');
			if ($pos === false) {
				continue;
			}
			$name = strtolower(trim(substr($t, 0, $pos)));
			$wert = trim(substr($t, $pos + 1));
			if (strlen($wert) >= 2 && $wert[0] === '"' && str_ends_with($wert, '"')) {
				// quoted-pair (RFC 822/2045): „\x“ steht für x – keine C-Escapes wie \n, \t oder \101
				$wert = preg_replace('/\\\\(.)/s', '$1', substr($wert, 1, -1)) ?? '';
			}
			if (preg_match('/^([a-z0-9_.-]+)\*(\d+)?(\*)?$/', $name, $m) === 1) {
				$basis = $m[1];
				$nr = isset($m[2]) && $m[2] !== '' ? (int)$m[2] : 0;
				$kodiert = isset($m[3]) && $m[3] === '*' || (!isset($m[2]) || $m[2] === '');
				$fortsetzung[$basis][$nr] = [$wert, $kodiert];
				continue;
			}
			$param[$name] = $wert;
		}
		foreach ($fortsetzung as $basis => $stuecke) {
			ksort($stuecke);
			$cs = null;
			$text = '';
			foreach ($stuecke as $nr => [$wert, $kodiert]) {
				if ($kodiert) {
					if ($nr === 0 && preg_match("/^([^']*)'[^']*'(.*)$/s", $wert, $m) === 1) {
						$cs = $m[1];
						$wert = $m[2];
					}
					$wert = rawurldecode($wert);
				}
				$text .= $wert;
			}
			$param[$basis] = self::utf8($text, $cs);
		}
		foreach ($param as $k => $v) {
			if (str_contains($v, '=?')) {
				$param[$k] = self::kopf($v);
			}
		}
		return [$haupt, $param];
	}
}
