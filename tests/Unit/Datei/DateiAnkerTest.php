<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Tests\Unit\Datei;

use OCA\MailArchiv\Anker\AnkerService;
use OCA\MailArchiv\Anker\Beleg;
use OCA\MailArchiv\Datei\DateiAnker;
use OCA\MailArchiv\Datei\DateiExport;
use OCA\MailArchiv\Datei\DateiPruefung;
use PHPUnit\Framework\TestCase;

/**
 * Sicherheitsprüfung Dateiarchiv: Datei-Anker gelten nur mit echtem Schlüssel und passender Zeit (Nr. 1, 2, 4), eine
 * Datei-Quittung ist kein Mail-Anker (Nr. 3; erzwingt Lizenz\Anker::pruefen über die feste Feldliste), der Abgleich deckt Ablagezeit, Person, Herkunft und MIME-Typ (Nr. 5),
 * der Prüfer bekommt nur nötige Anker (Nr. 11).
 */
class DateiAnkerTest extends TestCase {
	private const KID = 'anker-test-echt';
	private const TEST_KID = 'anker-2026t';
	private const KOPF = 'ab12cd34ab12cd34ab12cd34ab12cd34ab12cd34ab12cd34ab12cd34ab12cd34';

	private static string $geheim = '';
	private static string $oeffentlich = '';

	public static function setUpBeforeClass(): void {
		$paar = sodium_crypto_sign_keypair();
		self::$geheim = sodium_crypto_sign_secretkey($paar);
		self::$oeffentlich = base64_encode(sodium_crypto_sign_publickey($paar));
	}

	private static function b64url(string $s): string {
		return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
	}

	private static function beleg(array $mehr = [], string $kid = self::KID): string {
		$daten = $mehr + ['v' => 1, 'app' => 'mailarchiv', 'kette' => 'dateien', 'tag' => '2026-12-11', 'seq' => 14, 'kopf_hash' => self::KOPF,
			'zeit' => '2026-12-11T20:53:00Z', 'dateien' => 11, 'bytes' => 9804];
		$d = self::b64url((string)json_encode($daten));
		$sig = sodium_crypto_sign_detached(Beleg::ZWECK . $kid . "\n" . $d, self::$geheim);
		return (string)json_encode(['kid' => $kid, 'daten' => $d, 'signatur' => self::b64url($sig)]);
	}

	/** @return array{tag: string, seq: int, dateien: int, bytes: int, zeit: int, beleg: string} */
	private static function zeile(string $beleg, array $mehr = []): array {
		return $mehr + ['tag' => '2026-12-11', 'seq' => 14, 'dateien' => 11, 'bytes' => 9804, 'zeit' => (int)strtotime('2026-12-11T20:53:00Z'), 'beleg' => $beleg];
	}

	private static function fehler(array $zeile): ?string {
		$s = [self::KID => self::$oeffentlich, self::TEST_KID => self::$oeffentlich];
		return DateiAnker::belegFehler($zeile, $s, [self::KID => self::$oeffentlich]);
	}

	public function testGueltigerBeleg(): void {
		$this->assertNull(self::fehler(self::zeile(self::beleg())));
	}

	/** Nr. 2: erfundene kid oder Datenmüll ist eine Abweichung, kein „neuere App nötig“ */
	public function testUnbekannteKidIstAbweichung(): void {
		$this->assertSame('anker_nicht_pruefbar', self::fehler(self::zeile('{"kid":"anker-2031a","daten":"","signatur":""}')));
		$this->assertSame('anker_beleg_kaputt', self::fehler(self::zeile('kaputt')));
	}

	/** Nr. 4: ein Schlüssel aus config.php ist kein echter Zeitstempel */
	public function testTestschluesselIstAbweichung(): void {
		$this->assertSame('anker_testschluessel', self::fehler(self::zeile(self::beleg([], self::TEST_KID))));
	}

	/** Nr. 1: Zeit aus der Quittung, nicht aus der Spalte; Tag muss zur Zeit passen; Zahlen wie signiert */
	public function testZeitTagUndZahlen(): void {
		$this->assertSame('anker_zeit', self::fehler(self::zeile(self::beleg(), ['zeit' => (int)strtotime('2025-01-01T00:00:00Z')])));
		$this->assertSame('anker_zeit', self::fehler(self::zeile(self::beleg(['tag' => '2025-01-01']), ['tag' => '2025-01-01'])));
		$this->assertSame('anker_beleg_ungueltig', self::fehler(self::zeile(self::beleg(), ['dateien' => 12])));
		$this->assertSame('anker_beleg_ungueltig', self::fehler(self::zeile(self::beleg(), ['bytes' => 1])));
		$this->assertSame('anker_beleg_ungueltig', self::fehler(self::zeile(self::beleg(['kette' => 'x']))));
		$this->assertSame('anker_beleg_ungueltig', self::fehler(self::zeile(self::beleg(), ['seq' => 15])));
		// Wiederholung nach Mitternacht: Tag am Vortag der Zeit ist erlaubt (ein Tag Spiel)
		$this->assertNull(self::fehler(self::zeile(self::beleg(['tag' => '2026-12-10']), ['tag' => '2026-12-10'])));
	}

	public function testTagNah(): void {
		$this->assertTrue(AnkerService::tagNah('2026-12-11', '2026-12-10'));
		$this->assertFalse(AnkerService::tagNah('2026-12-11', '2026-12-09'));
		$this->assertFalse(AnkerService::tagNah('11.12.2026', '2026-12-11'));
	}

	/** Nr. 5: Ablagezeit, Person, MIME-Typ und Herkunft gehören zum signierten Eintrag */
	public function testAbgleichDecktAlleFelder(): void {
		$z = ['sha256' => str_repeat('a', 64), 'groesse' => 10, 'art' => 'beleg', 'quelle' => 'ordner', 'frist_bis' => 2051222399, 'name' => 're.pdf',
			'mime' => 'application/pdf', 'herkunft' => 'alex:/Belege/re.pdf', 'archiviert_am' => 1765480000, 'nutzer' => 'alex'];
		$d = ['groesse' => 10, 'art' => 'beleg', 'quelle' => 'ordner', 'frist_bis' => 2051222399, 'name_sha256' => hash('sha256', 're.pdf'),
			'mime' => 'application/pdf', 'herkunft_sha256' => hash('sha256', 'alex:/Belege/re.pdf')];
		$sha = str_repeat('a', 64);
		$this->assertTrue(DateiPruefung::passt($z, $sha, $d, 1765480001, 'alex'));
		$this->assertFalse(DateiPruefung::passt(['archiviert_am' => 1700000000] + $z, $sha, $d, 1765480001, 'alex'), 'Ablagezeit aus dem Prüferzeitraum geschoben');
		$this->assertFalse(DateiPruefung::passt(['nutzer' => 'bob'] + $z, $sha, $d, 1765480001, 'alex'), 'andere Person');
		$this->assertFalse(DateiPruefung::passt(['mime' => 'text/html'] + $z, $sha, $d, 1765480001, 'alex'));
		$this->assertFalse(DateiPruefung::passt(['herkunft' => 'bob:/x.pdf'] + $z, $sha, $d, 1765480001, 'alex'));
		$this->assertFalse(DateiPruefung::passt(['herkunft' => null] + $z, $sha, $d, 1765480001, 'alex'));
	}

	/** Nr. 11: Prüfer bekommen je Datei nur den ersten Anker, der sie abdeckt */
	public function testNoetigeBelege(): void {
		$b = static fn (int $id, int $seq): array => ['id' => $id, 'tag' => '2026-12-11', 'seq' => $seq, 'kopf_hash' => '', 'dateien' => 0, 'bytes' => 0, 'zeit' => 0, 'beleg' => (string)$id];
		$alle = [$b(1, 4), $b(2, 8), $b(3, 14), $b(4, 20)];
		$this->assertSame([2], array_column(DateiExport::noetigeBelege($alle, [6]), 'id'));
		$this->assertSame([1, 3], array_column(DateiExport::noetigeBelege($alle, [4, 13, 10]), 'id'));
		$this->assertSame([], DateiExport::noetigeBelege($alle, [21]), 'noch nicht verankert');
	}
}
