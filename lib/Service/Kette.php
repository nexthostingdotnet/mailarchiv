<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Service;

/**
 * Reine Rechenregeln der Protokollkette (ohne Datenbank, damit sie in Tests und von Prüfern nachgerechnet werden können).
 *
 * hash = SHA-256(vorher "\n" seq "\n" zeit "\n" art "\n" akteur "\n" bezug "\n" kanonisches JSON(daten))
 * Der erste Eintrag hat vorher = 64 × "0".
 */
final class Kette {
	public const ANFANG = '0000000000000000000000000000000000000000000000000000000000000000';

	/** @param array<array-key, mixed> $daten */
	public static function hash(string $vorher, int $seq, int $zeit, string $art, string $akteur, ?string $bezug, array $daten): string {
		return hash('sha256', implode("\n", [$vorher, (string)$seq, (string)$zeit, $art, $akteur, $bezug ?? '', self::json($daten)]));
	}

	/** Kanonisches JSON: Schlüssel sortiert (rekursiv), ohne Escapes für / und Unicode. */
	public static function json(array $daten): string {
		$sortiert = self::sortieren($daten);
		$j = json_encode($sortiert, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
		return $j === false ? '{}' : $j;
	}

	private static function sortieren(mixed $w): mixed {
		if (!is_array($w)) {
			return $w;
		}
		if (array_is_list($w)) {
			return array_map(self::sortieren(...), $w);
		}
		ksort($w, SORT_STRING);
		$aus = [];
		foreach ($w as $k => $v) {
			$aus[$k] = self::sortieren($v);
		}
		return $aus === [] ? new \stdClass() : $aus;
	}
}
