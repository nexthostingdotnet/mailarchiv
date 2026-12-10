<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Service;

/**
 * Fristberechnung (rein, ohne Datenbank).
 * Beginn „jahresende“ (§ 147 Abs. 4 AO, § 257 Abs. 5 HGB): Die Frist beginnt mit dem Schluss des Kalenderjahrs, in dem
 * die Mail empfangen oder abgesandt wurde. Beispiel: Mail vom 01.03.2026, 6 Jahre → aufzubewahren bis 31.12.2032.
 * Beginn „maildatum“: ab dem Datum der Mail (für kurze Klassen wie Bewerbungen 6 Monate).
 */
final class Frist {
	/** Vorschlag Deutschland (Vorgabe beim Einrichten, „bitte mit Steuerberatung abgleichen“). */
	public const VORSCHLAG_DE = [
		['system' => 'de_10', 'monate' => 120, 'beginn' => 'jahresende', 'name' => 'Books, annual financial statements, organisational documents (10 years)'],
		['system' => 'de_8', 'monate' => 96, 'beginn' => 'jahresende', 'name' => 'Accounting vouchers, e.g. invoices (8 years)'],
		['system' => 'de_6', 'monate' => 72, 'beginn' => 'jahresende', 'name' => 'Commercial and business letters (6 years)'],
	];

	public static function bis(int $datum, int $monate, string $beginn, string $zeitzone = 'Europe/Berlin'): int {
		$tz = new \DateTimeZone($zeitzone !== '' ? $zeitzone : 'UTC');
		$d = (new \DateTimeImmutable('@' . $datum))->setTimezone($tz);
		if ($beginn === 'jahresende') {
			$start = new \DateTimeImmutable($d->format('Y') . '-12-31 23:59:59', $tz);
			// Monate ab Jahresende: 12er-Vielfache landen wieder auf dem 31.12.
			$jahre = intdiv($monate, 12);
			$rest = $monate % 12;
			$ende = self::schieben($start, '+' . $jahre . ' years');
			if ($rest > 0) {
				$ende = self::schieben($ende, 'last day of +' . $rest . ' months')->setTime(23, 59, 59);
			}
			return $ende->getTimestamp();
		}
		return self::schieben($d, '+' . $monate . ' months')->getTimestamp();
	}

	private static function schieben(\DateTimeImmutable $d, string $um): \DateTimeImmutable {
		$n = $d->modify($um);
		if ($n === false) {
			throw new \RuntimeException('datum');
		}
		return $n;
	}
}
