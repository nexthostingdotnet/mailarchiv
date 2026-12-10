<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Tests\Unit\Abholung;

use OCA\MailArchiv\Abholung\Zeitbudget;
use PHPUnit\Framework\TestCase;

/**
 * Zeitbudget eines Laufs: ohne Grenze nie abgelaufen, mit 0 Sekunden sofort, Jobs bekommen 240 bzw. 20 Sekunden.
 */
class ZeitbudgetTest extends TestCase {
	public function testOhneGrenze(): void {
		$this->assertFalse((new Zeitbudget(null))->abgelaufen());
	}

	public function testNullSekunden(): void {
		$this->assertTrue((new Zeitbudget(0))->abgelaufen());
	}

	public function testNegativIstSofortAbgelaufen(): void {
		$this->assertTrue((new Zeitbudget(-5))->abgelaufen());
	}

	public function testJobsHabenZeit(): void {
		$this->assertFalse(Zeitbudget::fuerJob(true)->abgelaufen());
		$this->assertFalse(Zeitbudget::fuerJob(false)->abgelaufen());
	}

	public function testBudgetWerte(): void {
		$ende = static function (Zeitbudget $z): float {
			$p = new \ReflectionProperty(Zeitbudget::class, 'ende');
			return (float)$p->getValue($z);
		};
		$jetzt = microtime(true);
		$this->assertEqualsWithDelta($jetzt + 240, $ende(Zeitbudget::fuerJob(true)), 5);
		$this->assertEqualsWithDelta($jetzt + 20, $ende(Zeitbudget::fuerJob(false)), 5);
	}
}
