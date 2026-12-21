<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Tests\Unit\Service;

use OCA\MailArchiv\Anker\AnkerService;
use OCA\MailArchiv\Service\Hochwasser;
use OCA\MailArchiv\Service\Konfig;
use OCA\MailArchiv\Service\ProtokollService;
use OCA\MailArchiv\Service\SiegelService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\Mail\IMailer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Tagessiegel ohne Lücke: Mit Wartungsfenster (maintenance_window_start = 1) läuft der Job nur nachts, nie nach 22 Uhr UTC.
 * Bis 0.8.2 entstand dann nie ein Siegel.
 */
final class SiegelTaeglichTest extends TestCase {
	/** @return array<string, array{string, bool, bool, ?string}> Uhrzeit (UTC), jüngeres Siegel da, ältere Einträge da, gesiegelter Tag */
	public static function faelle(): array {
		return [
			'22 Uhr: heute' => ['2026-12-21 22:05:00', true, true, '2026-12-21'],
			'nachts, gestern fehlt: gestern' => ['2026-12-21 01:10:00', false, true, '2026-12-20'],
			'nachts, gestern gesiegelt: nichts' => ['2026-12-21 01:10:00', true, true, null],
			'nachts, Archiv erst heute angelegt: nichts' => ['2026-12-21 01:10:00', false, false, null],
		];
	}

	/** @dataProvider faelle */
	#[DataProvider('faelle')]
	public function testTaeglich(string $zeit, bool $siegelDa, bool $eintraege, ?string $tag): void {
		// Nur die beiden Abfragen aus taeglich() antworten; siegeln() selbst ist ersetzt
		$zeilen = [$siegelDa ? ['id' => 1] : false, $eintraege ? ['seq' => 1] : false];
		$db = $this->createMock(IDBConnection::class);
		$db->method('getQueryBuilder')->willReturnCallback(function () use (&$zeilen): IQueryBuilder {
			$r = $this->createMock(IResult::class);
			$r->method('fetch')->willReturn(array_shift($zeilen) ?? false);
			$qb = $this->createMock(IQueryBuilder::class);
			foreach (['select', 'from', 'where', 'setMaxResults'] as $m) {
				$qb->method($m)->willReturnSelf();
			}
			$qb->method('expr')->willReturn($this->createMock(IExpressionBuilder::class));
			$qb->method('executeQuery')->willReturn($r);
			return $qb;
		});
		$uhr = $this->createMock(ITimeFactory::class);
		$uhr->method('getTime')->willReturn((int)strtotime($zeit . ' UTC'));
		$s = $this->getMockBuilder(SiegelService::class)
			->setConstructorArgs([$db, $this->createMock(ProtokollService::class), $this->createMock(AnkerService::class), $this->createMock(Konfig::class),
				$this->createMock(IMailer::class), $this->createMock(IL10N::class), $uhr, $this->createMock(LoggerInterface::class), $this->createMock(Hochwasser::class)])
			->onlyMethods(['siegeln'])->getMock();
		$gesiegelt = [];
		$s->method('siegeln')->willReturnCallback(function (bool $erzwingen = false, ?string $t = null) use (&$gesiegelt, $zeit): array {
			$gesiegelt[] = $t ?? substr($zeit, 0, 10);
			return [];
		});
		$s->taeglich();
		$this->assertSame($tag === null ? [] : [$tag], $gesiegelt);
	}
}
