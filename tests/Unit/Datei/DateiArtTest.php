<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Tests\Unit\Datei;

use OCA\MailArchiv\Datei\DateiArt;
use PHPUnit\Framework\TestCase;

/**
 * Arten, E-Rechnungs-Erkennung, Fristen und Dateinamen des Dateiarchivs.
 */
class DateiArtTest extends TestCase {
	private static function berlin(int $t): string {
		return (new \DateTimeImmutable('@' . $t))->setTimezone(new \DateTimeZone('Europe/Berlin'))->format('Y-m-d H:i:s');
	}

	public function testGueltig(): void {
		$this->assertTrue(DateiArt::gueltig('beleg'));
		$this->assertTrue(DateiArt::gueltig('auto'));
		$this->assertFalse(DateiArt::gueltig('auto', false));
		$this->assertFalse(DateiArt::gueltig('Beleg'));
		$this->assertFalse(DateiArt::gueltig(null));
		$this->assertFalse(DateiArt::gueltig('../beleg'));
	}

	public function testERechnungWirdErkannt(): void {
		$ubl = '<?xml version="1.0"?><ubl:Invoice xmlns:ubl="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2">';
		$cii = '<rsm:CrossIndustryInvoice xmlns:rsm="urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100">';
		$this->assertTrue(DateiArt::istERechnung('re.xml', $ubl));
		$this->assertTrue(DateiArt::istERechnung('ohne-endung', "\xEF\xBB\xBF" . $cii));
		$this->assertFalse(DateiArt::istERechnung('re.pdf', '%PDF-1.7 urn:oasis:names:specification:ubl:schema:xsd:Invoice-2'));
		$this->assertFalse(DateiArt::istERechnung('notiz.xml', '<notiz>Rechnung</notiz>'));
	}

	public function testBestimmen(): void {
		$ubl = '<Invoice xmlns="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2">';
		// Eine erkannte E-Rechnung bleibt E-Rechnung, auch wenn eine Regel „vertrag“ wünscht
		$this->assertSame('erechnung', DateiArt::bestimmen('vertrag', 'x.xml', $ubl));
		$this->assertSame('vertrag', DateiArt::bestimmen('vertrag', 'x.pdf', '%PDF'));
		$this->assertSame('beleg', DateiArt::bestimmen('auto', 'x.pdf', '%PDF'));
		$this->assertSame('beleg', DateiArt::bestimmen('unbekannt', 'x.pdf', '%PDF'));
		$this->assertSame('beleg', DateiArt::bestimmen(null, 'x.pdf', '%PDF'));
	}

	public function testFristEndetAm31DezemberDeutscherZeit(): void {
		// Ablage am 11.12.2026 und am 1.1.2026 00:30 deutscher Zeit (31.12.2025 23:30 UTC): Jahr der Ablage ist 2026
		$ablage = (new \DateTimeImmutable('2026-12-11 20:51:00', new \DateTimeZone('Europe/Berlin')))->getTimestamp();
		$neujahr = (new \DateTimeImmutable('2026-01-01 00:30:00', new \DateTimeZone('Europe/Berlin')))->getTimestamp();
		$this->assertSame('2034-12-31 23:59:59', self::berlin((int)DateiArt::fristBis($ablage, 8)));
		$this->assertSame('2036-12-31 23:59:59', self::berlin((int)DateiArt::fristBis($ablage, 10)));
		$this->assertSame('2034-12-31 23:59:59', self::berlin((int)DateiArt::fristBis($neujahr, 8)));
		$this->assertNull(DateiArt::fristBis($ablage, 0));
		$this->assertSame('2056-12-31 23:59:59', self::berlin((int)DateiArt::fristBis($ablage, 99)), 'höchstens 30 Jahre');
	}

	public function testName(): void {
		$this->assertSame('rechnung.pdf', DateiArt::name('../../etc/rechnung.pdf'));
		$this->assertSame('rechnung.pdf', DateiArt::name('C:\\Users\\x\\rechnung.pdf'));
		$this->assertSame('rechnung.pdf', DateiArt::name("rech\x00nung.pdf"));
		$this->assertSame('datei', DateiArt::name('..'));
		$this->assertSame('datei', DateiArt::name(''));
		$lang = DateiArt::name(str_repeat('ä', 200) . '.pdf');
		$this->assertLessThanOrEqual(255, strlen($lang));
		$this->assertTrue(mb_check_encoding($lang, 'UTF-8'));
	}
}
