<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.1.0 – erzeugt aus pakete/lizenz/php/Bereich.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Lizenz;

/**
 * Grobe Zahlenbereiche für die anonyme Nutzungsstatistik: Es geht nie eine genaue Zahl hinaus, nur der Bereich.
 * Der Lizenzserver nimmt nur genau diese Werte an (lizenz-server/app/Lizenz/Statistik.php, gleiche Listen).
 *
 * @psalm-api
 */
final class Bereich {
	/** Nutzer, Kanäle, Postfächer, Meldungen oder Rechnungen je Monat … */
	public const KLEIN = ['0', '1-10', '11-50', '51-250', '251-1000', '1001-5000', '5001+'];
	/** Große Mengen (archivierte Mails) */
	public const GROSS = ['0', '1-1000', '1001-10000', '10001-100000', '100001-1000000', '1000001+'];

	private const KLEIN_GRENZEN = [0, 10, 50, 250, 1000, 5000];
	private const GROSS_GRENZEN = [0, 1000, 10000, 100000, 1000000];

	public static function klein(int $n): string {
		return self::bilden($n, self::KLEIN_GRENZEN, self::KLEIN);
	}

	public static function gross(int $n): string {
		return self::bilden($n, self::GROSS_GRENZEN, self::GROSS);
	}

	/**
	 * @param list<int> $grenzen jeweils die Obergrenze eines Bereichs
	 * @param list<string> $namen ein Name mehr als Grenzen (der letzte ist „darüber“)
	 */
	private static function bilden(int $n, array $grenzen, array $namen): string {
		$n = max(0, $n);
		foreach ($grenzen as $i => $grenze) {
			if ($n <= $grenze) {
				return $namen[$i];
			}
		}
		return $namen[count($grenzen)];
	}
}
