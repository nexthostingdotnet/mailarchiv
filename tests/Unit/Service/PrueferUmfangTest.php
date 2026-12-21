<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Tests\Unit\Service;

use OCA\MailArchiv\Service\ProtokollService;
use OCA\MailArchiv\Service\PrueferService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Security\IHasher;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Umfang eines Prüferzugangs: Jede Einschränkung aus der Maske wirkt, keine fällt still weg. */
final class PrueferUmfangTest extends TestCase {
	/** @var array<string, mixed> */
	private array $gespeichert = [];

	private function dienst(): PrueferService {
		$db = $this->createMock(IDBConnection::class);
		$db->method('getQueryBuilder')->willReturnCallback(function (): IQueryBuilder {
			$r = $this->createMock(IResult::class);
			$r->method('fetch')->willReturn(false);
			$qb = $this->createMock(IQueryBuilder::class);
			foreach (['select', 'from', 'where', 'insert'] as $m) {
				$qb->method($m)->willReturnSelf();
			}
			$qb->method('expr')->willReturn($this->createMock(IExpressionBuilder::class));
			$qb->method('createNamedParameter')->willReturnCallback(fn (mixed $w): string => (string)$w);
			$qb->method('values')->willReturnCallback(function (array $w) use ($qb): IQueryBuilder {
				$this->gespeichert = $w;
				return $qb;
			});
			$qb->method('executeQuery')->willReturn($r);
			$qb->method('getLastInsertId')->willReturn(7);
			return $qb;
		});
		$zufall = $this->createMock(ISecureRandom::class);
		$zufall->method('generate')->willReturn(str_repeat('a', 40));
		$zeit = $this->createMock(ITimeFactory::class);
		$zeit->method('getTime')->willReturn(1797882016);
		return new PrueferService($db, $this->createMock(IHasher::class), $zufall, $this->createMock(ProtokollService::class), $zeit);
	}

	public function testAdressenBegrenzenDenZugang(): void {
		$d = $this->dienst();
		$d->anlegen('Betriebsprüfung', 30, ['adressen' => ['Post@Kanzlei.example.test '], 'von' => 100, 'bis' => 200], false, 'admin');
		$u = $d->umfang(['id' => 7, 'filter' => $this->gespeichert['filter']]);
		$this->assertSame(['post@kanzlei.example.test'], $u->adressen);
		$this->assertSame(100, $u->von);
		$this->assertSame(200, $u->bis);
		$this->assertSame(7, $u->prueferId);
	}

	/** @return array<string, array{array<string, mixed>}> */
	public static function unwirksam(): array {
		return [
			'nur leere Adressen' => [['adressen' => [' ']]],
			'Adressen als Text' => [['adressen' => 'a@example.test']],
			'Suchwort (gibt es beim Prüfer nicht)' => [['suche' => 'Rechnung']],
		];
	}

	/** @dataProvider unwirksam */
	#[DataProvider('unwirksam')]
	public function testUnwirksameGrenzeWirdAbgelehnt(array $filter): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->dienst()->anlegen('Betriebsprüfung', 30, $filter, false, 'admin');
	}
}
