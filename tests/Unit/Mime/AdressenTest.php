<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Tests\Unit\Mime;

use OCA\MailArchiv\Mime\Adressen;
use PHPUnit\Framework\TestCase;

/**
 * Adresslisten aus Kopfzeilen: Namen, Gruppen, Kommentare, kodierte Namen, Ungültiges.
 */
class AdressenTest extends TestCase {
	public function testLeer(): void {
		$this->assertSame([], Adressen::lesen(null));
		$this->assertSame([], Adressen::lesen('  '));
	}

	public function testNameUndAdresse(): void {
		$this->assertSame(
			[
				['name' => 'Erika Muster', 'adresse' => 'erika@example.test'],
				['name' => '', 'adresse' => 'max@example.test'],
				['name' => 'Team', 'adresse' => 'team@example.test'],
			],
			Adressen::lesen('"Erika Muster" <Erika@Example.TEST>, max@example.test, Team <team@example.test>'),
		);
	}

	public function testKommaImZitat(): void {
		$a = Adressen::lesen('"Muster, Erika" <erika@example.test>; "Beispiel; Max" <max@example.test>');
		$this->assertSame(['Muster, Erika', 'Beispiel; Max'], array_column($a, 'name'));
		$this->assertSame(['erika@example.test', 'max@example.test'], array_column($a, 'adresse'));
	}

	public function testEscapeImZitat(): void {
		$a = Adressen::lesen('"Erika \"die Prüferin\" Muster" <erika@example.test>');
		$this->assertSame('Erika "die Prüferin" Muster', $a[0]['name']);
	}

	public function testGruppen(): void {
		$a = Adressen::lesen('Vertrieb: a@example.test, b@example.test;, Leer:;, c@example.test');
		$this->assertSame(['a@example.test', 'b@example.test', 'c@example.test'], array_column($a, 'adresse'));
	}

	public function testKommentareFallenWeg(): void {
		$a = Adressen::lesen('erika@example.test (Erika, Büro), max@example.test (Max (privat))');
		$this->assertSame(['erika@example.test', 'max@example.test'], array_column($a, 'adresse'));
	}

	public function testKodierterName(): void {
		$a = Adressen::lesen('=?UTF-8?Q?J=C3=BCrgen_M=C3=BCller?= <juergen@example.test>');
		$this->assertSame([['name' => 'Jürgen Müller', 'adresse' => 'juergen@example.test']], $a);
	}

	public function testUngueltigesWirdUebersprungen(): void {
		$a = Adressen::lesen('undisclosed-recipients:;, kein-at, <>, "a b"@example.test, ok@example.test, ' . str_repeat('x', 260) . '@example.test');
		$this->assertSame(['ok@example.test'], array_column($a, 'adresse'));
	}

	public function testHoechstens500(): void {
		$liste = [];
		for ($i = 0; $i < 700; $i++) {
			$liste[] = "n$i@example.test";
		}
		$this->assertCount(500, Adressen::lesen(implode(', ', $liste)));
	}

	public function testLangerNameWirdGekuerzt(): void {
		$a = Adressen::lesen('"' . str_repeat('ä', 300) . '" <a@example.test>');
		$this->assertSame(200, mb_strlen($a[0]['name']));
	}
}
