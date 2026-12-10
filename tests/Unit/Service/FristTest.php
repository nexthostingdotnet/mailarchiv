<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Tests\Unit\Service;

use OCA\MailArchiv\Service\Frist;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Aufbewahrungsfristen: 10/8/6 Jahre ab Jahresende (§ 147 AO, § 257 HGB) und Fristen ab Maildatum.
 */
class FristTest extends TestCase {
	private const TZ = 'Europe/Berlin';

	private static function zeit(string $wann, string $tz = self::TZ): int {
		return (new \DateTimeImmutable($wann, new \DateTimeZone($tz)))->getTimestamp();
	}

	private static function lesbar(int $t, string $tz = self::TZ): string {
		return (new \DateTimeImmutable('@' . $t))->setTimezone(new \DateTimeZone($tz))->format('Y-m-d H:i:s');
	}

	/** @return array<string, array{0: string, 1: int, 2: string}> */
	public static function jahresende(): array {
		return [
			'Beispiel aus dem Kommentar, 6 Jahre' => ['2026-03-01 10:00:00', 72, '2032-12-31 23:59:59'],
			'8 Jahre (Buchungsbelege)' => ['2026-03-01 10:00:00', 96, '2034-12-31 23:59:59'],
			'10 Jahre (Bücher)' => ['2026-03-01 10:00:00', 120, '2036-12-31 23:59:59'],
			'erster Tag des Jahres' => ['2026-01-01 00:00:00', 120, '2036-12-31 23:59:59'],
			'letzte Sekunde des Jahres' => ['2026-12-31 23:59:59', 72, '2032-12-31 23:59:59'],
			'Schalttag' => ['2024-02-29 12:00:00', 72, '2030-12-31 23:59:59'],
			'Schalttag, 10 Jahre' => ['2024-02-29 12:00:00', 120, '2034-12-31 23:59:59'],
			'18 Monate' => ['2026-05-10 08:00:00', 18, '2028-06-30 23:59:59'],
			'14 Monate (Februar im Schaltjahr)' => ['2026-05-10 08:00:00', 14, '2028-02-29 23:59:59'],
		];
	}

	#[DataProvider('jahresende')]
	public function testFristAbJahresende(string $eingang, int $monate, string $bis): void {
		$this->assertSame($bis, self::lesbar(Frist::bis(self::zeit($eingang), $monate, 'jahresende', self::TZ)));
	}

	public function testVorschlagDeutschland(): void {
		$monate = array_column(Frist::VORSCHLAG_DE, 'monate', 'system');
		$this->assertSame(['de_10' => 120, 'de_8' => 96, 'de_6' => 72], $monate);
		foreach (Frist::VORSCHLAG_DE as $f) {
			$this->assertSame('jahresende', $f['beginn']);
		}
	}

	public function testZeitzoneEntscheidetUeberDasJahr(): void {
		// 31.12.2026 23:30 UTC ist in Berlin schon der 01.01.2027 → Frist beginnt erst Ende 2027
		$t = self::zeit('2026-12-31 23:30:00', 'UTC');
		$this->assertSame('2033-12-31 23:59:59', self::lesbar(Frist::bis($t, 72, 'jahresende', self::TZ)));
		$this->assertSame('2032-12-31 23:59:59', self::lesbar(Frist::bis($t, 72, 'jahresende', 'UTC'), 'UTC'));
	}

	public function testLeereZeitzoneIstUtc(): void {
		$t = self::zeit('2026-12-31 23:30:00', 'UTC');
		$this->assertSame(Frist::bis($t, 72, 'jahresende', 'UTC'), Frist::bis($t, 72, 'jahresende', ''));
	}

	public function testFristAbMaildatum(): void {
		$t = self::zeit('2026-03-15 09:30:00');
		$this->assertSame('2026-09-15 09:30:00', self::lesbar(Frist::bis($t, 6, 'maildatum', self::TZ)));
		$this->assertSame('2032-03-15 09:30:00', self::lesbar(Frist::bis($t, 72, 'maildatum', self::TZ)));
	}

	public function testMaildatumSchaltjahr(): void {
		$t = self::zeit('2024-02-29 12:00:00');
		// vier Jahre später gibt es den 29.02. wieder
		$this->assertSame('2028-02-29 12:00:00', self::lesbar(Frist::bis($t, 48, 'maildatum', self::TZ)));
		// ein Jahr später gibt es ihn nicht: die Frist darf nicht VOR dem 28.02.2025 enden (lieber einen Tag länger)
		$bis = Frist::bis($t, 12, 'maildatum', self::TZ);
		$this->assertGreaterThanOrEqual(self::zeit('2025-02-28 12:00:00'), $bis);
		$this->assertLessThanOrEqual(self::zeit('2025-03-01 12:00:00'), $bis);
	}

	public function testMonatsendeLaeuftNieZuFrueh(): void {
		// 31.08. + 6 Monate: Februar hat keinen 31. – Ende nicht vor dem 28.02.
		$t = self::zeit('2026-08-31 10:00:00');
		$bis = Frist::bis($t, 6, 'maildatum', self::TZ);
		$this->assertGreaterThanOrEqual(self::zeit('2027-02-28 10:00:00'), $bis);
		$this->assertLessThanOrEqual(self::zeit('2027-03-03 10:00:00'), $bis);
	}

	public function testFristEndetNieVorDemEingang(): void {
		$t = self::zeit('2026-06-01 00:00:00');
		foreach ([1, 6, 12, 72, 96, 120] as $m) {
			$this->assertGreaterThan($t, Frist::bis($t, $m, 'jahresende', self::TZ));
			$this->assertGreaterThan($t, Frist::bis($t, $m, 'maildatum', self::TZ));
		}
	}

	public function testNullMonateAbJahresende(): void {
		$t = self::zeit('2026-06-01 00:00:00');
		$this->assertSame('2026-12-31 23:59:59', self::lesbar(Frist::bis($t, 0, 'jahresende', self::TZ)));
	}
}
