<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Tests\Unit\Service;

use OCA\MailArchiv\Service\Kette;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Hash-Kette des Protokolls: kanonisches JSON, Determinismus und dass jede Änderung die Kette bricht.
 */
class KetteTest extends TestCase {
	/** Baut eine kleine Kette aus Einträgen und gibt die Hashes zurück. */
	private function kette(array $eintraege): array {
		$vorher = Kette::ANFANG;
		$hashes = [];
		foreach ($eintraege as $i => $e) {
			$vorher = Kette::hash($vorher, $i + 1, $e['zeit'], $e['art'], $e['akteur'], $e['bezug'], $e['daten']);
			$hashes[] = $vorher;
		}
		return $hashes;
	}

	private function beispiel(): array {
		return [
			['zeit' => 1767225600, 'art' => 'archiviert', 'akteur' => 'erika', 'bezug' => 'mail:1', 'daten' => ['sha256' => str_repeat('a', 64), 'groesse' => 1200]],
			['zeit' => 1767225660, 'art' => 'eingesehen', 'akteur' => 'max', 'bezug' => 'mail:1', 'daten' => ['grund' => 'Prüfung', 'pfad' => 'a/b']],
			['zeit' => 1767225720, 'art' => 'export', 'akteur' => 'erika', 'bezug' => null, 'daten' => ['anzahl' => 1, 'liste' => [3, 1, 2]]],
		];
	}

	public function testAnfangIst64Nullen(): void {
		$this->assertSame(str_repeat('0', 64), Kette::ANFANG);
	}

	public function testHashIstDeterministischUndSha256(): void {
		$a = Kette::hash(Kette::ANFANG, 1, 1767225600, 'archiviert', 'erika', 'mail:1', ['x' => 1]);
		$b = Kette::hash(Kette::ANFANG, 1, 1767225600, 'archiviert', 'erika', 'mail:1', ['x' => 1]);
		$this->assertSame($a, $b);
		$this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $a);
		// Formel aus dem Klassenkommentar nachrechnen
		$erwartet = hash('sha256', implode("\n", [Kette::ANFANG, '1', '1767225600', 'archiviert', 'erika', 'mail:1', '{"x":1}']));
		$this->assertSame($erwartet, $a);
	}

	public function testReihenfolgeDerSchluesselSpieltKeineRolle(): void {
		$a = ['b' => 2, 'a' => 1, 'innen' => ['z' => true, 'y' => null]];
		$b = ['innen' => ['y' => null, 'z' => true], 'a' => 1, 'b' => 2];
		$this->assertSame(Kette::json($a), Kette::json($b));
		$this->assertSame('{"a":1,"b":2,"innen":{"y":null,"z":true}}', Kette::json($a));
		$this->assertSame(
			Kette::hash(Kette::ANFANG, 1, 1, 'art', 'akteur', null, $a),
			Kette::hash(Kette::ANFANG, 1, 1, 'art', 'akteur', null, $b),
		);
	}

	public function testReihenfolgeInListenZaehlt(): void {
		$this->assertNotSame(Kette::json(['l' => [1, 2]]), Kette::json(['l' => [2, 1]]));
	}

	public function testObjekteInListenWerdenSortiert(): void {
		$this->assertSame('[{"a":1,"b":2}]', Kette::json([['b' => 2, 'a' => 1]]));
	}

	public function testKeineEscapesFuerSchraegstrichUndUnicode(): void {
		$this->assertSame('{"pfad":"a/b","text":"Grüße ✓"}', Kette::json(['text' => 'Grüße ✓', 'pfad' => 'a/b']));
	}

	public function testKommazahlBehaeltNachkommastelle(): void {
		$this->assertSame('{"f":1.0}', Kette::json(['f' => 1.0]));
		$this->assertNotSame(Kette::json(['f' => 1.0]), Kette::json(['f' => 1]));
	}

	public function testLeereDaten(): void {
		$this->assertSame('[]', Kette::json([]));
		$this->assertSame('{"a":[]}', Kette::json(['a' => []]));
	}

	public function testNumerischeSchluesselWerdenAlsTextSortiert(): void {
		// SORT_STRING: "10" vor "9"
		$this->assertSame('{"10":"b","9":"a"}', Kette::json([9 => 'a', 10 => 'b']));
	}

	public function testUngueltigesUtf8ErgibtLeeresObjekt(): void {
		$this->assertSame('{}', Kette::json(['x' => "\xff\xfe"]));
	}

	public function testKetteLaesstSichNachrechnen(): void {
		$e = $this->beispiel();
		$this->assertSame($this->kette($e), $this->kette($e));
		$this->assertCount(3, array_unique($this->kette($e)));
	}

	public function testAenderungEinesEintragsBrichtDieKette(): void {
		$original = $this->kette($this->beispiel());

		$geaendert = $this->beispiel();
		$geaendert[1]['daten']['grund'] = 'Prüfung!';
		$neu = $this->kette($geaendert);

		$this->assertSame($original[0], $neu[0], 'Einträge davor bleiben gleich');
		$this->assertNotSame($original[1], $neu[1]);
		$this->assertNotSame($original[2], $neu[2], 'alle folgenden Hashes ändern sich');
	}

	/** @return array<string, array{0: string, 1: mixed}> */
	public static function felder(): array {
		return [
			'zeit' => ['zeit', 1767225661],
			'art' => ['art', 'geloescht'],
			'akteur' => ['akteur', 'mallory'],
			'bezug' => ['bezug', 'mail:2'],
			'daten' => ['daten', ['grund' => 'Prüfung', 'pfad' => 'a/c']],
		];
	}

	#[DataProvider('felder')]
	public function testJedesFeldFliesstInDenHashEin(string $feld, mixed $wert): void {
		$original = $this->kette($this->beispiel());
		$geaendert = $this->beispiel();
		$geaendert[1][$feld] = $wert;
		$this->assertNotSame($original[1], $this->kette($geaendert)[1]);
	}

	public function testSequenzUndVorgaengerFliessenEin(): void {
		$basis = Kette::hash(Kette::ANFANG, 1, 1, 'a', 'b', null, []);
		$this->assertNotSame($basis, Kette::hash(Kette::ANFANG, 2, 1, 'a', 'b', null, []));
		$this->assertNotSame($basis, Kette::hash(str_repeat('f', 64), 1, 1, 'a', 'b', null, []));
	}

	public function testEntfernterEintragFaelltAuf(): void {
		$e = $this->beispiel();
		$original = $this->kette($e);
		unset($e[1]);
		$ohne = $this->kette(array_values($e));
		$this->assertNotSame($original[2], $ohne[1]);
	}
}
