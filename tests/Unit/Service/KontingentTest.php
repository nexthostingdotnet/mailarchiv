<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Tests\Unit\Service;

use OCA\MailArchiv\Lizenz\Lizenz;
use OCA\MailArchiv\Service\GeheimnisService;
use OCA\MailArchiv\Service\Konfig;
use OCA\MailArchiv\Service\PlusNoetig;
use OCA\MailArchiv\Service\PostfachService;
use OCA\MailArchiv\Service\ProtokollService;
use OCA\MailArchiv\Service\ZugriffService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Paketgrenze im Dienst: ohne Plus 1 Postfach, mit Plus so viele wie das Paket Plätze hat (0 = unbegrenzt).
 * Stillgelegte und Import-Postfächer zählen nicht. Ein volles Paket weist Neues ab, bevor die Datenbank berührt wird.
 */
class KontingentTest extends TestCase {
	/**
	 * @param list<array{art: string, zustand: string}> $bestand
	 */
	private function dienst(array $bestand, bool $plus, ?int $plaetze): PostfachService&MockObject {
		$lizenz = $this->createMock(Lizenz::class);
		$lizenz->method('hat')->willReturnCallback(fn (string $f): bool => $plus && $f === 'postfaecher');
		$lizenz->method('plaetze')->willReturn($plaetze);
		$db = $this->createMock(IDBConnection::class);
		// Abweisen geschieht vor jedem Schreibzugriff
		$db->expects($this->never())->method('getQueryBuilder');
		$p = $this->getMockBuilder(PostfachService::class)
			->setConstructorArgs([
				$db, $lizenz,
				$this->createMock(GeheimnisService::class),
				$this->createMock(ProtokollService::class),
				$this->createMock(ZugriffService::class),
				$this->createMock(Konfig::class),
				$this->createMock(ITimeFactory::class),
			])
			->onlyMethods(['alleRoh', 'roh'])
			->getMock();
		$zeilen = [];
		foreach ($bestand as $i => $b) {
			$zeilen[] = ['id' => $i + 1, 'art' => $b['art'], 'zustand' => $b['zustand']];
		}
		$p->method('alleRoh')->willReturn($zeilen);
		$p->method('roh')->willReturnCallback(fn (int $id): ?array => $zeilen[$id - 1] ?? null);
		return $p;
	}

	private static function imap(int $n, string $zustand = 'aktiv'): array {
		return array_fill(0, $n, ['art' => 'imap', 'zustand' => $zustand]);
	}

	public function testOhnePlusEinPostfach(): void {
		$this->assertSame(['genutzt' => 0, 'erlaubt' => 1, 'plus' => false], $this->dienst([], false, null)->kontingent());
		$this->assertTrue($this->dienst([], false, null)->platzFrei());
		$this->assertFalse($this->dienst(self::imap(1), false, null)->platzFrei());
	}

	public function testPlusMitPaketgroesse(): void {
		$k = $this->dienst(self::imap(8), true, 9)->kontingent();
		$this->assertSame(['genutzt' => 8, 'erlaubt' => 9, 'plus' => true], $k);
		$this->assertTrue($this->dienst(self::imap(8), true, 9)->platzFrei());
		$this->assertFalse($this->dienst(self::imap(9), true, 9)->platzFrei());
		$this->assertFalse($this->dienst(self::imap(8), true, 9)->platzFrei(2));
	}

	public function testUnbegrenztUndFehlendeZahl(): void {
		$this->assertNull($this->dienst(self::imap(300), true, 0)->kontingent()['erlaubt']);
		$this->assertTrue($this->dienst(self::imap(300), true, 0)->platzFrei());
		// Plus an, aber keine Platzzahl: vorsichtshalber 1, nie unbegrenzt aus Versehen
		$this->assertSame(1, $this->dienst([], true, null)->kontingent()['erlaubt']);
	}

	public function testStillgelegtUndImportZaehlenNicht(): void {
		$bestand = [...self::imap(2, 'stillgelegt'), ['art' => 'import', 'zustand' => 'aktiv'], ...self::imap(1, 'pausiert')];
		$this->assertSame(1, $this->dienst($bestand, false, null)->genutzt());
	}

	public function testPaketVollWeistNeuesPostfachAb(): void {
		$p = $this->dienst(self::imap(9), true, 9);
		try {
			$p->anlegen(['art' => 'imap', 'name' => 'Zehntes'], 'admin');
			$this->fail('Paket voll wurde nicht abgewiesen');
		} catch (PlusNoetig $e) {
			$this->assertSame('postfaecher', $e->funktion);
		}
	}

	public function testOhnePlusZweitesPostfachAbgewiesen(): void {
		$this->expectException(PlusNoetig::class);
		$this->dienst(self::imap(1), false, null)->anlegen(['art' => 'imap', 'name' => 'Zweites'], 'admin');
	}

	public function testImportOhnePlusAbgewiesen(): void {
		$this->expectException(PlusNoetig::class);
		$this->dienst([], false, null)->anlegen(['art' => 'import', 'name' => 'Alt'], 'admin');
	}

	public function testJournalOhnePlusAbgewiesen(): void {
		$this->expectException(PlusNoetig::class);
		$this->dienst([], false, null)->anlegen(['art' => 'journal', 'name' => 'Journal'], 'admin');
	}

	public function testStillgelegtesWiederaufnehmenBeiVollemPaket(): void {
		$bestand = [...self::imap(9), ...self::imap(1, 'stillgelegt')];
		$this->expectException(PlusNoetig::class);
		$this->dienst($bestand, true, 9)->zustandSetzen(10, 'aktiv', 'admin');
	}

	public function testPausiertLizenzNichtFreigebenWennUeberbucht(): void {
		// 10 belegen Plätze (eins davon „pausiert (Paket)“), Paket hat nur 9
		$bestand = [...self::imap(9), ...self::imap(1, 'pausiert_lizenz')];
		$this->expectException(PlusNoetig::class);
		$this->dienst($bestand, true, 9)->zustandSetzen(10, 'aktiv', 'admin');
	}
}
