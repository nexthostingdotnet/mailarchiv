<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Tests\Unit\Index;

use OCA\MailArchiv\Index\Wortbildner;
use PHPUnit\Framework\TestCase;

/**
 * Suchwörter für den Index: Kleinschreibung, Normalform, Umlaut-Faltung, Längen, Stoppwörter, Suchanfragen.
 */
class WortbildnerTest extends TestCase {
	public function testLeer(): void {
		$this->assertSame([], Wortbildner::woerter(''));
		$this->assertSame([], Wortbildner::woerter(' ,.;- '));
	}

	public function testKleinschreibungUndStoppwoerter(): void {
		$this->assertSame(['rechnung', 'kunde'], Wortbildner::woerter('Die Rechnung für den KUNDE und der Kunde'));
	}

	public function testUmlauteWerdenZusaetzlichGefaltet(): void {
		$w = Wortbildner::woerter('Grüße aus Köln');
		foreach (['grüße', 'gruesse', 'grusse', 'köln', 'koeln', 'koln'] as $f) {
			$this->assertContains($f, $w);
		}
		$this->assertNotContains('aus', $w);
	}

	public function testGrossbuchstabenMitUmlaut(): void {
		$w = Wortbildner::woerter('ÄRGER ÜBER STRAẞE');
		$this->assertContains('ärger', $w);
		$this->assertContains('aerger', $w);
		$this->assertContains('über', $w);
		$this->assertContains('ueber', $w);
	}

	public function testUnicodeNormalform(): void {
		// „ü“ als u + kombinierendes Trema (NFD) ergibt dasselbe Wort wie das fertige Zeichen
		$this->assertSame(Wortbildner::woerter("gr\u{00FC}n"), Wortbildner::woerter("gru\u{0308}n"));
	}

	public function testAndereSchriftenWerdenTransliteriert(): void {
		$w = Wortbildner::woerter('Café Ørsted Łódź');
		$this->assertContains('café', $w);
		$this->assertContains('cafe', $w);
		$this->assertContains('lodz', $w);
	}

	public function testLaengen(): void {
		$w = Wortbildner::woerter('x ab ' . str_repeat('a', 40) . ' ' . str_repeat('b', 41));
		$this->assertNotContains('x', $w);
		$this->assertContains('ab', $w);
		$this->assertContains(str_repeat('a', 40), $w);
		$this->assertNotContains(str_repeat('b', 41), $w);
		// Länge zählt Zeichen, nicht Bytes
		$this->assertContains(str_repeat('ä', 40), Wortbildner::woerter(str_repeat('ä', 40)));
	}

	public function testMailadressenUndNummernBleibenGanz(): void {
		$w = Wortbildner::woerter('Bitte an Buchhaltung@Example.test zu RE-2026/0815 und Artikel 4711-A, Version v2.80.3');
		$this->assertContains('buchhaltung@example.test', $w);
		$this->assertContains('re-2026/0815', $w);
		$this->assertContains('4711-a', $w);
		$this->assertContains('v2.80.3', $w);
		// die Einzelteile gibt es zusätzlich
		$this->assertContains('buchhaltung', $w);
		$this->assertContains('0815', $w);
	}

	public function testBindestrichWortOhneZifferNurInTeilen(): void {
		$w = Wortbildner::woerter('E-Mail-Archiv');
		$this->assertNotContains('e-mail-archiv', $w);
		$this->assertContains('mail', $w);
		$this->assertContains('archiv', $w);
	}

	public function testDoppelteWoerterNurEinmal(): void {
		$this->assertSame(['test'], Wortbildner::woerter('Test test TEST'));
	}

	public function testHoechstzahl(): void {
		$text = '';
		for ($i = 0; $i < 300; $i++) {
			$text .= 'wort' . $i . 'x ';
		}
		$this->assertCount(50, Wortbildner::woerter($text, 50));
		$this->assertLessThanOrEqual(Wortbildner::MAX_WOERTER, count(Wortbildner::woerter(str_repeat('abc ', 10) . $text)));
	}

	public function testUngueltigesUtf8(): void {
		$w = Wortbildner::woerter("Gr\xfc\xdfe \xff\xfe kaputt");
		$this->assertContains('kaputt', $w);
		foreach ($w as $x) {
			$this->assertTrue(mb_check_encoding($x, 'UTF-8'));
		}
	}

	public function testSehrLangerText(): void {
		// über 2 MB: wird gekürzt (das letzte Wort darf abgeschnitten sein), kein Absturz
		$w = Wortbildner::woerter(str_repeat('Lorem ipsum dolor ', 200000));
		$this->assertSame(['lorem', 'ipsum', 'dolor'], array_slice($w, 0, 3));
		$this->assertLessThanOrEqual(4, count($w));
	}

	public function testAnfrage(): void {
		$a = Wortbildner::anfrage('"Rechnung März" Kunde präf* die');
		$this->assertSame(['rechnung märz'], $a['phrasen']);
		$this->assertSame(['präf'], $a['anfaenge']);
		$this->assertSame(['kunde', 'rechnung', 'märz', 'maerz', 'marz'], $a['woerter']);
	}

	public function testAnfrageLeerUndNurStoppwoerter(): void {
		$this->assertSame(['woerter' => [], 'anfaenge' => [], 'phrasen' => []], Wortbildner::anfrage(''));
		$this->assertSame(['woerter' => [], 'anfaenge' => [], 'phrasen' => []], Wortbildner::anfrage('der die das *'));
	}

	public function testAnfrageMailadresse(): void {
		$this->assertSame(['erika@example.test'], Wortbildner::anfrage('Erika@example.test')['woerter']);
	}

	public function testAnfrageWirdGekuerzt(): void {
		$a = Wortbildner::anfrage(str_repeat('wort ', 50) . str_repeat('x', 1000) . ' ende');
		$this->assertNotContains('ende', $a['woerter']);
	}

	public function testZahlwoerterSindZeichenketten(): void {
		// Zahlen wurden zu int-Schlüsseln und brachen strlen() beim Suchtext des Dateiarchivs (Echttest 11.12.2026)
		$w = Wortbildner::woerter('Quittung 2026 Taxi 23,50 EUR');
		$this->assertContains('2026', $w);
		foreach ($w as $x) {
			$this->assertIsString($x);
		}
	}
}
