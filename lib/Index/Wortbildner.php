<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Index;

/**
 * Zerlegt Text in Suchwörter: Kleinschreibung, Unicode-Normalform, Umlaut-Faltung zusätzlich (ä → ae und ä → a),
 * Trennung an Nicht-Buchstaben/Ziffern; Mailadressen und Nummern mit Bindestrich/Schrägstrich bleiben zusätzlich ganz.
 * Wörter 2–40 Zeichen, höchstens 5.000 verschiedene je Feld, Stoppwörter de/en weg.
 */
final class Wortbildner {
	public const MIN = 2;
	public const MAX = 40;
	public const MAX_WOERTER = 5000;

	private static ?\Transliterator $tl = null;

	private const STOPP = ['der', 'die', 'das', 'und', 'oder', 'ein', 'eine', 'einer', 'eines', 'einem', 'einen', 'ist', 'sind', 'mit', 'von',
		'den', 'dem', 'des', 'zu', 'zum', 'zur', 'im', 'in', 'an', 'am', 'auf', 'für', 'fuer', 'fur', 'nicht', 'sie', 'ich', 'wir', 'es', 'er', 'auch',
		'als', 'wie', 'bei', 'aus', 'nach', 'noch', 'so', 'dass', 'wird', 'werden', 'hat', 'haben', 'the', 'and', 'or', 'of', 'to', 'a', 'an',
		'is', 'are', 'for', 'on', 'with', 'be', 'by', 'at', 'this', 'that', 'it', 'as', 'from', 'was', 'not', 'you', 'we', 'your'];

	/** @return list<string> */
	public static function woerter(string $text, int $max = self::MAX_WOERTER): array {
		if ($text === '') {
			return [];
		}
		if (strlen($text) > 2 * 1024 * 1024) {
			$text = substr($text, 0, 2 * 1024 * 1024);
		}
		$text = mb_scrub($text, 'UTF-8');
		if (function_exists('normalizer_normalize')) {
			$n = normalizer_normalize($text, \Normalizer::FORM_C);
			if (is_string($n)) {
				$text = $n;
			}
		}
		$text = mb_strtolower($text, 'UTF-8');
		$aus = [];
		// ganze Mailadressen und Nummern (RE-2026/0815, 4711-A)
		if (preg_match_all('/[a-z0-9._%+\-]+@[a-z0-9.\-]+\.[a-z]{2,}|\b[\p{L}\p{N}]+(?:[\/\-.][\p{L}\p{N}]+)+\b/u', $text, $m) > 0) {
			foreach ($m[0] as $g) {
				if (mb_strlen($g) <= self::MAX && preg_match('/\d|@/', $g) === 1) {
					$aus[$g] = true;
				}
			}
		}
		$woerter = preg_split('/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY);
		foreach (is_array($woerter) ? $woerter : [] as $w) {
			if (count($aus) >= $max) {
				break;
			}
			foreach (self::formen($w) as $f) {
				$l = mb_strlen($f);
				if ($l < self::MIN || $l > self::MAX || in_array($f, self::STOPP, true)) {
					continue;
				}
				$aus[$f] = true;
			}
		}
		// PHP macht aus Zahlwörtern („2026“) int-Schlüssel – als Zeichenketten zurückgeben
		return array_slice(array_map('strval', array_keys($aus)), 0, $max);
	}

	/**
	 * Suchanfrage zerlegen: Wörter (UND), Wortanfang mit *, Phrasen in Anführungszeichen (als UND gesucht, im Text
	 * nachgeprüft).
	 *
	 * @return array{woerter: list<string>, anfaenge: list<string>, phrasen: list<string>}
	 */
	public static function anfrage(string $q): array {
		$woerter = [];
		$anfaenge = [];
		$phrasen = [];
		$q = mb_substr($q, 0, 500);
		if (preg_match_all('/"([^"]+)"/u', $q, $m) > 0) {
			foreach ($m[1] as $p) {
				$p = trim(mb_strtolower($p));
				if ($p !== '') {
					$phrasen[] = $p;
				}
			}
			$q = preg_replace('/"[^"]*"/u', ' ', $q) ?? '';
		}
		$teile = preg_split('/\s+/u', trim($q), -1, PREG_SPLIT_NO_EMPTY);
		foreach (is_array($teile) ? $teile : [] as $teil) {
			$stern = str_ends_with($teil, '*');
			$teil = rtrim($teil, '*');
			foreach (self::woerter($teil, 20) as $w) {
				if ($stern) {
					$anfaenge[] = $w;
				} else {
					$woerter[] = $w;
				}
				break;
			}
		}
		foreach ($phrasen as $p) {
			foreach (self::woerter($p, 20) as $w) {
				$woerter[] = $w;
			}
		}
		return ['woerter' => array_values(array_unique($woerter)), 'anfaenge' => array_values(array_unique($anfaenge)), 'phrasen' => $phrasen];
	}

	/** @return list<string> */
	private static function formen(string $w): array {
		$formen = [$w];
		if (preg_match('/[äöüß]/u', $w) === 1) {
			$formen[] = strtr($w, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
			$formen[] = strtr($w, ['ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'ß' => 'ss']);
		}
		if (class_exists(\Transliterator::class) && preg_match('/[^\x00-\x7f]/', $w) === 1) {
			self::$tl ??= \Transliterator::create('Any-Latin; Latin-ASCII');
			$a = self::$tl?->transliterate($w);
			if (is_string($a) && $a !== '' && $a !== $w) {
				$formen[] = strtolower($a);
			}
		}
		return array_values(array_unique($formen));
	}
}
