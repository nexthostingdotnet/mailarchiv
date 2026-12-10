<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Tests\Unit\Export;

use OCA\MailArchiv\Export\ZipSchreiber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * ZIP als Datenstrom: Ergebnis mit ZipArchive öffnen und Inhalt, CRC und Namen prüfen.
 */
class ZipSchreiberTest extends TestCase {
	private string $datei;
	private string $puffer = '';

	protected function setUp(): void {
		$this->datei = sys_get_temp_dir() . '/ma-zip-' . bin2hex(random_bytes(6)) . '.zip';
		$this->puffer = '';
	}

	protected function tearDown(): void {
		if (is_file($this->datei)) {
			unlink($this->datei);
		}
	}

	private function schreiber(): ZipSchreiber {
		return new ZipSchreiber(function (string $d): void {
			$this->puffer .= $d;
		});
	}

	private function oeffnen(): \ZipArchive {
		file_put_contents($this->datei, $this->puffer);
		$z = new \ZipArchive();
		$this->assertTrue($z->open($this->datei, \ZipArchive::CHECKCONS | \ZipArchive::RDONLY), 'ZIP ist gültig');
		return $z;
	}

	/** Lesestrom mit festem Inhalt. */
	private static function strom(string $inhalt): \Closure {
		return static function () use ($inhalt) {
			$s = fopen('php://temp', 'w+b');
			self::assertIsResource($s);
			fwrite($s, $inhalt);
			rewind($s);
			return $s;
		};
	}

	public function testTexteUndDateien(): void {
		$mail = "From: a@example.test\r\nSubject: Test\r\n\r\nHallo\r\n";
		$zip = $this->schreiber();
		$zip->text('liesmich.txt', 'Export vom 01.12.2026', 1764583200);
		$zip->datei('mails/2026/0001.eml', self::strom($mail), 1764583200);
		$zip->text('leer.txt', '');
		$zip->abschliessen();

		$z = $this->oeffnen();
		$this->assertSame(3, $z->numFiles);
		$this->assertSame('Export vom 01.12.2026', $z->getFromName('liesmich.txt'));
		$this->assertSame($mail, $z->getFromName('mails/2026/0001.eml'));
		$this->assertSame('', $z->getFromName('leer.txt'));

		$st = $z->statName('mails/2026/0001.eml');
		$this->assertIsArray($st);
		$this->assertSame(crc32($mail), $st['crc']);
		$this->assertSame(strlen($mail), $st['size']);
		$this->assertSame(strlen($mail), $st['comp_size'], 'unkomprimiert („stored“)');
		$this->assertSame(\ZipArchive::CM_STORE, $st['comp_method']);
		$z->close();
	}

	public function testDosZeitImKopf(): void {
		// DOS-Zeit ist Ortszeit ohne Zone und hat 2 Sekunden Auflösung; geprüft werden die Felder im lokalen Kopf
		$zeit = 1764583263;
		$zip = $this->schreiber();
		$zip->text('a.txt', 'x', $zeit);
		$zip->abschliessen();
		$f = unpack('vzeit/vdatum', substr($this->puffer, 10, 4));
		$this->assertIsArray($f);
		$d = getdate($zeit);
		$this->assertSame(($d['hours'] << 11) | ($d['minutes'] << 5) | intdiv($d['seconds'], 2), $f['zeit']);
		$this->assertSame((($d['year'] - 1980) << 9) | ($d['mon'] << 5) | $d['mday'], $f['datum']);
	}

	public function testZeitVor1980WirdAuf1980Gesetzt(): void {
		$zip = $this->schreiber();
		$zip->text('a.txt', 'x', 0);
		$zip->abschliessen();
		$f = unpack('vzeit/vdatum', substr($this->puffer, 10, 4));
		$this->assertIsArray($f);
		$this->assertSame(0, $f['datum'] >> 9, 'Jahr 1980');
	}

	public function testBytesBleibenUnveraendert(): void {
		$binaer = random_bytes(70000) . "\r\n\x00\r";
		$zip = $this->schreiber();
		$zip->datei('a.eml', self::strom($binaer));
		$zip->abschliessen();
		$z = $this->oeffnen();
		$this->assertSame(hash('sha256', $binaer), hash('sha256', (string)$z->getFromName('a.eml')));
		$z->close();
	}

	public function testGrosseDateiPerStrom(): void {
		// über 1 MiB, damit mehrere Leseblöcke nötig sind
		$gross = str_repeat(random_bytes(4096), 800) . 'ende';
		$zip = $this->schreiber();
		$zip->datei('gross.bin', self::strom($gross));
		$zip->abschliessen();
		$z = $this->oeffnen();
		$st = $z->statName('gross.bin');
		$this->assertIsArray($st);
		$this->assertSame(strlen($gross), $st['size']);
		$this->assertSame(crc32($gross), $st['crc']);
		$this->assertSame($gross, $z->getFromName('gross.bin'));
		$z->close();
	}

	public function testUtf8Namen(): void {
		$zip = $this->schreiber();
		$zip->text('Grüße/Ärger €.txt', 'x');
		$zip->abschliessen();
		$z = $this->oeffnen();
		$this->assertSame('Grüße/Ärger €.txt', $z->getNameIndex(0));
		$z->close();
	}

	/** @return array<string, array{0: string, 1: string}> */
	public static function namen(): array {
		return [
			'nach oben' => ['../../etc/passwd', 'etc/passwd'],
			'mittendrin' => ['mails/../../geheim.txt', 'mails/geheim.txt'],
			'absolut' => ['/etc/cron.d/job', 'etc/cron.d/job'],
			'Windows' => ['..\\..\\Windows\\win.ini', 'Windows/win.ini'],
			'Laufwerk' => ['C:\\Daten\\x.txt', 'C_/Daten/x.txt'],
			'nur Punkte' => ['../..', 'datei'],
			'leer' => ['', 'datei'],
			'Punkt-Ordner' => ['./a/./b', 'a/b'],
			'Steuerzeichen' => ["a\x00b\nc\x7f.txt", 'a_b_c_.txt'],
			'Sonderzeichen' => ['a*b?c"d<e>f|g:h', 'a_b_c_d_e_f_g_h'],
			'doppelte Schrägstriche' => ['a//b', 'a/b'],
		];
	}

	#[DataProvider('namen')]
	public function testNamenWerdenEntschaerft(string $roh, string $erwartet): void {
		$this->assertSame($erwartet, ZipSchreiber::name($roh));
	}

	public function testBoeserNameLandetEntschaerftImZip(): void {
		$zip = $this->schreiber();
		$zip->text('../../boese.sh', 'echo');
		$zip->datei('..\\..\\auch.sh', self::strom('echo'));
		$zip->abschliessen();
		$z = $this->oeffnen();
		$namen = [$z->getNameIndex(0), $z->getNameIndex(1)];
		$this->assertSame(['boese.sh', 'auch.sh'], $namen);
		$z->close();
	}

	public function testLangeNamenteileWerdenGekuerzt(): void {
		$n = ZipSchreiber::name(str_repeat('ä', 300) . '/' . str_repeat('b', 10));
		[$a, $b] = explode('/', $n);
		$this->assertSame(120, mb_strlen($a));
		$this->assertSame(str_repeat('b', 10), $b);
	}

	public function testLeeresZip(): void {
		$zip = $this->schreiber();
		$zip->abschliessen();
		$this->assertSame(22, strlen($this->puffer));
		$this->assertStringStartsWith("PK\x05\x06", $this->puffer);
	}

	public function testAbschliessenNurEinmal(): void {
		$zip = $this->schreiber();
		$zip->text('a.txt', 'a');
		$zip->abschliessen();
		$laenge = strlen($this->puffer);
		$zip->abschliessen();
		$this->assertSame($laenge, strlen($this->puffer));
	}

	public function testNachAbschlussKeinEintragMehr(): void {
		$zip = $this->schreiber();
		$zip->abschliessen();
		$this->expectException(\LogicException::class);
		$zip->text('a.txt', 'a');
	}

	public function testVeraenderteQuelleWirdErkannt(): void {
		$aufrufe = 0;
		$oeffnen = static function () use (&$aufrufe) {
			$aufrufe++;
			$s = fopen('php://temp', 'w+b');
			self::assertIsResource($s);
			fwrite($s, $aufrufe === 1 ? 'erster Durchgang' : 'kürzer');
			rewind($s);
			return $s;
		};
		$zip = $this->schreiber();
		$this->expectExceptionObject(new \RuntimeException('zip_quelle_veraendert'));
		$zip->datei('a.eml', $oeffnen);
	}

	public function testViele(): void {
		$zip = $this->schreiber();
		for ($i = 0; $i < 300; $i++) {
			$zip->text(sprintf('mails/%04d.eml', $i), "Mail $i");
		}
		$zip->abschliessen();
		$z = $this->oeffnen();
		$this->assertSame(300, $z->numFiles);
		$this->assertSame('Mail 299', $z->getFromName('mails/0299.eml'));
		$z->close();
	}
}
