<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.1.0 – erzeugt aus pakete/lizenz/tests/SchluesselTest.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Tests\Unit\Lizenz;

use OCA\MailArchiv\Lizenz\Schluessel;
use PHPUnit\Framework\TestCase;

class SchluesselTest extends TestCase {
	public function testVektoren(): void {
		$v = LizenzTestCase::vektoren();
		$this->assertGreaterThanOrEqual(10, count($v['schluessel']));
		foreach ($v['schluessel'] as $fall) {
			$norm = Schluessel::normalisieren($fall['eingabe']);
			$this->assertSame($fall['normal'], $norm, 'Normalform: ' . ($fall['notiz'] ?? $fall['eingabe']));
			$this->assertSame($fall['gueltig'], $norm !== null && Schluessel::istGueltig($norm), 'gültig: ' . ($fall['notiz'] ?? $fall['eingabe']));
			if ($fall['gueltig']) {
				$this->assertSame($fall['hash'], Schluessel::hash($norm));
				$this->assertSame($fall['fingerabdruck'], Schluessel::fingerabdruck($norm));
			}
		}
	}

	public function testJedesFalscheZeichenWirdErkannt(): void {
		$k = Schluessel::erzeugen('M');
		$this->assertTrue(Schluessel::istGueltig($k));
		$alphabet = Schluessel::ALPHABET;
		$treffer = 0;
		$geprueft = 0;
		for ($pos = 5; $pos < strlen($k); $pos++) {
			if ($k[$pos] === '-') {
				continue;
			}
			// jedes andere Zeichen des Alphabets an dieser Stelle
			foreach (str_split($alphabet) as $z) {
				if ($z === $k[$pos]) {
					continue;
				}
				$falsch = substr_replace($k, $z, $pos, 1);
				$geprueft++;
				if (Schluessel::istGueltig($falsch)) {
					$treffer++;
				}
			}
		}
		$this->assertSame(34 * 31, $geprueft); // 30 Zufallszeichen + 4 Prüfzeichen
		// 20-Bit-Prüfzeichen: einzelne Tippfehler im Prüfzeichen werden immer erkannt, im Zufallsteil mit 1 - 2^-20
		$this->assertLessThanOrEqual(1, $treffer, 'zu viele unerkannte Tippfehler');
	}

	public function testPruefzeichenTippfehlerImmerErkannt(): void {
		for ($n = 0; $n < 20; $n++) {
			$k = Schluessel::erzeugen('E');
			for ($pos = 35; $pos < 39; $pos++) {
				foreach (str_split(Schluessel::ALPHABET) as $z) {
					if ($z !== $k[$pos]) {
						$this->assertFalse(Schluessel::istGueltig(substr_replace($k, $z, $pos, 1)));
					}
				}
			}
		}
	}

	public function testNormalisierung(): void {
		$k = Schluessel::erzeugen('A');
		$this->assertSame($k, Schluessel::normalisieren(strtolower($k)));
		$this->assertSame($k, Schluessel::normalisieren(str_replace('-', '', $k)));
		$this->assertSame($k, Schluessel::normalisieren("  \t" . str_replace('-', ' - ', $k) . "\n"));
		$mitO = substr($k, 0, 5) . str_replace(['0', '1'], ['o', 'l'], substr($k, 5));
		$this->assertSame($k, Schluessel::normalisieren($mitO));
		$this->assertNull(Schluessel::normalisieren(''));
		$this->assertNull(Schluessel::normalisieren('NHM1'));
		$this->assertNull(Schluessel::normalisieren($k . 'A'));
		$this->assertNull(Schluessel::normalisieren('Schlüssel: ' . $k));
	}

	public function testErzeugenUndArten(): void {
		foreach (['M' => 'meldestelle', 'E' => 'erechnung', 'A' => 'mailarchiv', 'N' => 'nis2cockpit', 'U' => 'unterweisung', 'T' => null, 'X' => null] as $art => $app) {
			$k = Schluessel::erzeugen($art);
			$this->assertMatchesRegularExpression(Schluessel::MUSTER, $k);
			$this->assertTrue(Schluessel::istGueltig($k));
			$this->assertSame($art, Schluessel::art($k));
			$this->assertSame($app, Schluessel::appFuerArt($art));
		}
		$this->assertNotSame(Schluessel::erzeugen('M'), Schluessel::erzeugen('M'));
		$this->expectException(\InvalidArgumentException::class);
		Schluessel::erzeugen('Q');
	}

	public function testVerdecktZeigtNurPraefixUndPruefzeichen(): void {
		$k = Schluessel::erzeugen('M');
		$v = Schluessel::verdeckt($k);
		$this->assertStringStartsWith('NHM1-•••••', $v);
		$this->assertStringEndsWith(substr($k, -4), $v);
		$this->assertStringNotContainsString(substr($k, 5, 5), $v);
	}

	public function testHashUndFingerabdruckFormat(): void {
		$k = Schluessel::erzeugen('T');
		$this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', Schluessel::hash($k));
		$this->assertMatchesRegularExpression('/^[0-9a-f]{8}$/', Schluessel::fingerabdruck($k));
		$this->assertNotSame(substr(Schluessel::hash($k), 0, 8), Schluessel::fingerabdruck($k));
	}
}
