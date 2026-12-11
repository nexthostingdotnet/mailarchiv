<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Tests\Unit\Service;

use OCA\MailArchiv\Lizenz\Inhalte;
use OCA\MailArchiv\Plus\GepflegteInhalte;
use OCA\MailArchiv\Service\Aufbewahrungssaetze;
use OCA\MailArchiv\Service\Frist;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;

/**
 * Gepflegte Aufbewahrungssätze (Inhaltspaket „aufbewahrung“, Plus „fristen“): Ohne Paket nur der eingebaute Satz
 * Deutschland; mit Paket DE, AT, CH mit Rechtsgrundlage; ein kaputtes Paket wird nie benutzt.
 */
class AufbewahrungssaetzeTest extends TestCase {
	private const PAKET = '/lizenz-server/src/inhalte/mailarchiv/aufbewahrung/0001.json';

	/** @return array<array-key, mixed> */
	private static function paket(): array {
		$datei = dirname(__DIR__, 5) . self::PAKET;
		if (!is_file($datei)) {
			self::markTestSkipped('Paketdatei nicht in dieser Kopie');
		}
		$j = json_decode((string)file_get_contents($datei), true);
		self::assertIsArray($j);
		self::assertIsArray($j['inhalt']);
		return $j['inhalt'];
	}

	/** @param array<array-key, mixed>|null $inhalt */
	private function saetze(?array $inhalt, string $sprache = 'de'): Aufbewahrungssaetze {
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(static fn (string $s): string => $s);
		$l->method('getLanguageCode')->willReturn($sprache);
		$i = $this->createMock(Inhalte::class);
		$i->method('aktuell')->with('aufbewahrung')->willReturn($inhalt);
		return new Aufbewahrungssaetze($l, $i);
	}

	public function testPaketDesLizenzserversIstGueltig(): void {
		$q = new GepflegteInhalte();
		self::assertSame(['aufbewahrung' => 'fristen'], $q->inhaltPakete());
		self::assertTrue($q->inhaltPruefen('aufbewahrung', self::paket()));
	}

	public function testOhnePaketNurDeutschland(): void {
		$l = $this->saetze(null)->liste();
		self::assertSame('app', $l['quelle']);
		self::assertSame(['de'], array_column($l['saetze'], 'land'));
		self::assertSame(array_column(Frist::VORSCHLAG_DE, 'system'), array_column($l['saetze'][0]['klassen'], 'system'));
	}

	public function testMitPaketDreiLaenderInDerSpracheDerNutzerin(): void {
		$l = $this->saetze(self::paket(), 'de')->liste();
		self::assertSame('plus', $l['quelle']);
		self::assertSame(['de', 'at', 'ch'], array_column($l['saetze'], 'land'));
		self::assertNotNull($l['hinweis']);
		$at = self::satz($this->saetze(self::paket(), 'de'), 'at');
		self::assertNotNull($at);
		self::assertSame('Österreich (BAO, UGB)', $at['name']);
		foreach ($at['klassen'] as $k) {
			self::assertStringStartsWith('at_', $k['system']);
			self::assertNotSame('', $k['grundlage']);
		}
		// Sprache ohne eigenen Text: Englisch
		$en = self::satz($this->saetze(self::paket(), 'sv'), 'at');
		self::assertNotNull($en);
		self::assertSame('Austria (BAO, UGB)', $en['name']);
	}

	public function testDeutscheKlassenGleichDenEingebauten(): void {
		$de = self::satz($this->saetze(self::paket()), 'de');
		self::assertNotNull($de);
		foreach (Frist::VORSCHLAG_DE as $i => $v) {
			self::assertSame($v['system'], $de['klassen'][$i]['system']);
			self::assertSame($v['monate'], $de['klassen'][$i]['monate']);
			self::assertSame($v['name'], $de['klassen'][$i]['name_en']);
		}
	}

	public function testAnzeigenameNurSolangeNichtUmbenannt(): void {
		$s = $this->saetze(self::paket(), 'de');
		$at = self::satz($s, 'at');
		self::assertNotNull($at);
		$k = $at['klassen'][0];
		self::assertSame($k['name'], $s->anzeigeName($k['system'], $k['name_en']));
		self::assertNull($s->anzeigeName($k['system'], 'Eigener Name'));
		self::assertNull($s->anzeigeName(null, $k['name_en']));
	}

	public function testKaputtesPaketWirdNieBenutzt(): void {
		$p = self::paket();
		$faelle = [];
		$a = $p;
		$a['saetze']['at']['klassen'][0]['monate'] = 0;
		$faelle[] = $a;
		$a = $p;
		$a['saetze']['at']['klassen'][0]['monate'] = 601;
		$faelle[] = $a;
		$a = $p;
		$a['saetze']['at']['klassen'][0]['system'] = 'de_10';
		$faelle[] = $a;
		$a = $p;
		$a['saetze']['at']['klassen'][0]['beginn'] = 'gestern';
		$faelle[] = $a;
		$a = $p;
		$a['saetze']['at']['name']['de'] = '<b>Österreich</b>';
		$faelle[] = $a;
		$a = $p;
		unset($a['saetze']['at']['name']['en']);
		$faelle[] = $a;
		$a = $p;
		$a['saetze']['at']['klassen'][1] = $a['saetze']['at']['klassen'][0];
		$faelle[] = $a;
		$a = $p;
		$a['saetze']['AT'] = $a['saetze']['at'];
		$faelle[] = $a;
		$a = $p;
		$a['mehr'] = true;
		$faelle[] = $a;
		foreach ($faelle as $i => $kaputt) {
			self::assertFalse(Aufbewahrungssaetze::inhaltGueltig($kaputt), (string)$i);
			self::assertSame(['de'], array_column($this->saetze($kaputt)->liste()['saetze'], 'land'), (string)$i);
		}
	}

	/** Satz eines Landes aus liste() oder null */
	private static function satz(Aufbewahrungssaetze $s, string $land): ?array {
		foreach ($s->liste()['saetze'] as $x) {
			if ($x['land'] === $land) {
				return $x;
			}
		}
		return null;
	}
}
