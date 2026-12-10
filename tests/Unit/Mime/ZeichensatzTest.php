<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Tests\Unit\Mime;

use OCA\MailArchiv\Mime\Zeichensatz;
use PHPUnit\Framework\TestCase;

/**
 * Zeichensätze nach UTF-8, kodierte Kopfzeilen (RFC 2047) und Parameter (RFC 2045/2231).
 */
class ZeichensatzTest extends TestCase {
	public function testUtf8BleibtUnveraendert(): void {
		$this->assertSame('Grüße ✓', Zeichensatz::utf8('Grüße ✓', 'UTF-8'));
		$this->assertSame('Grüße ✓', Zeichensatz::utf8('Grüße ✓', null));
		$this->assertSame('Grüße ✓', Zeichensatz::utf8('Grüße ✓', '"utf8"'));
	}

	public function testUngueltigesUtf8WirdAlsWindows1252Gelesen(): void {
		$this->assertSame('Grüße €', Zeichensatz::utf8("Gr\xfc\xdfe \x80", 'utf-8'));
	}

	public function testLatin1UndAndere(): void {
		$this->assertSame('Köln', Zeichensatz::utf8("K\xf6ln", 'ISO-8859-1'));
		$this->assertSame('Köln', Zeichensatz::utf8("K\xf6ln", 'latin1'));
		$this->assertSame('Привет', Zeichensatz::utf8("\xcf\xf0\xe8\xe2\xe5\xf2", 'windows-1251'));
		$this->assertSame('Ελλάδα', Zeichensatz::utf8("\xc5\xeb\xeb\xdc\xe4\xe1", 'iso-8859-7'));
	}

	public function testUnbekannterZeichensatzWirftNie(): void {
		$aus = Zeichensatz::utf8("abc \xe4", 'x-gibt-es-nicht');
		$this->assertTrue(mb_check_encoding($aus, 'UTF-8'));
		$this->assertStringStartsWith('abc ', $aus);
	}

	public function testErgebnisIstImmerGueltigesUtf8(): void {
		foreach (['utf-8', 'iso-2022-jp', 'shift_jis', 'big5', 'koi8-r', ''] as $cs) {
			$this->assertTrue(mb_check_encoding(Zeichensatz::utf8(random_bytes(64), $cs), 'UTF-8'), $cs);
		}
	}

	public function testKopf(): void {
		$this->assertSame('Grüße aus Köln', Zeichensatz::kopf('=?ISO-8859-1?Q?Gr=FC=DFe_aus_K=F6ln?='));
		$this->assertSame('Grüße', Zeichensatz::kopf("=?UTF-8?B?R3LDvA==?=\r\n\t=?UTF-8?B?w59l?="));
		$this->assertSame('a b', Zeichensatz::kopf("  a\r\n b  "));
	}

	public function testParameterEinfach(): void {
		[$haupt, $p] = Zeichensatz::parameter('Text/HTML; Charset="UTF-8"; format=flowed');
		$this->assertSame('text/html', $haupt);
		$this->assertSame(['charset' => 'UTF-8', 'format' => 'flowed'], $p);
	}

	public function testSemikolonImZitat(): void {
		[, $p] = Zeichensatz::parameter('attachment; filename="a;b.txt"; size=5');
		$this->assertSame('a;b.txt', $p['filename']);
		$this->assertSame('5', $p['size']);
	}

	public function testRfc2231(): void {
		[, $p] = Zeichensatz::parameter("attachment; filename*=iso-8859-1'de'K%F6ln.txt");
		$this->assertSame('Köln.txt', $p['filename']);
		// Fortsetzung über gefaltete Zeilen, zweites Stück unkodiert in Anführungszeichen
		[, $p] = Zeichensatz::parameter("attachment;\r\n filename*0*=UTF-8''%C3%9C; filename*1=\"ber sicht.pdf\"");
		$this->assertSame('Über sicht.pdf', $p['filename']);
	}

	public function testQuotedPairImParameter(): void {
		// RFC 2045: Backslash im quoted-string schützt nur das folgende Zeichen – keine C-Escapes wie \n oder \t
		[, $p] = Zeichensatz::parameter('attachment; filename="Ordner\\neu\\test \\"x\\".txt"');
		$this->assertSame('Ordnerneutest "x".txt', $p['filename']);
	}
}
