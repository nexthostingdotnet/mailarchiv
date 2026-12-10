<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Mime;

/**
 * Adresslisten aus Kopfzeilen (From, To, Cc, Bcc, …) zerlegen: "Name" <a@b>, c@d, Gruppe: e@f;
 */
final class Adressen {
	/** @return list<array{name: string, adresse: string}> */
	public static function lesen(?string $roh): array {
		if ($roh === null || trim($roh) === '') {
			return [];
		}
		$text = Zeichensatz::kopf($roh);
		// Kommentare (…) entfernen, außer in Anführungszeichen
		$teile = [];
		$aktuell = '';
		$inZitat = false;
		$inWinkel = false;
		$klammer = 0;
		$len = strlen($text);
		for ($i = 0; $i < $len; $i++) {
			$c = $text[$i];
			if ($c === '\\' && $inZitat && $i + 1 < $len) {
				$aktuell .= $text[++$i];
				continue;
			}
			if ($c === '"' && $klammer === 0) {
				$inZitat = !$inZitat;
				$aktuell .= $c;
				continue;
			}
			if (!$inZitat) {
				if ($c === '(') {
					$klammer++;
					continue;
				}
				if ($c === ')' && $klammer > 0) {
					$klammer--;
					continue;
				}
				if ($klammer > 0) {
					continue;
				}
				if ($c === '<') {
					$inWinkel = true;
				} elseif ($c === '>') {
					$inWinkel = false;
				} elseif (($c === ',' || $c === ';') && !$inWinkel) {
					$teile[] = $aktuell;
					$aktuell = '';
					continue;
				} elseif ($c === ':' && !$inWinkel && !str_contains($aktuell, '@')) {
					// Gruppenname „Team:“ verwerfen
					$aktuell = '';
					continue;
				}
			}
			$aktuell .= $c;
		}
		$teile[] = $aktuell;
		$aus = [];
		foreach ($teile as $t) {
			$t = trim($t);
			if ($t === '') {
				continue;
			}
			if (preg_match('/^(.*)<([^<>]*)>\s*$/s', $t, $m) === 1) {
				$name = trim(trim($m[1]), '"');
				$adresse = trim($m[2]);
			} else {
				$name = '';
				$adresse = trim($t, '" ');
			}
			$adresse = strtolower($adresse);
			if (!str_contains($adresse, '@') || strlen($adresse) > 254 || preg_match('/\s/', $adresse) === 1) {
				continue;
			}
			$aus[] = ['name' => mb_substr($name, 0, 200), 'adresse' => $adresse];
			if (count($aus) >= 500) {
				break;
			}
		}
		return $aus;
	}
}
