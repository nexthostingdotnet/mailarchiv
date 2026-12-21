<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Tests\Unit\Zeitstempel;

use OCA\MailArchiv\Zeitstempel\Der;
use OCA\MailArchiv\Zeitstempel\Pruefer;
use OCA\MailArchiv\Zeitstempel\ZeitstempelFehler;
use OCA\MailArchiv\Zeitstempel\ZeitstempelService;
use PHPUnit\Framework\TestCase;

/**
 * RFC 3161: Anfrage und Prüfung gegen Antworten einer echten OpenSSL-Zeitstempelstelle mit Test-Wurzel (daten/).
 * Erzeugt mit „openssl ts -reply“ aus daten/anfrage.tsq (Kopf-Hash = SHA-256 von „mailarchiv-test“, Nonce
 * 1a2b3c4d5e6f7081); im Repo liegen nur öffentliche Zertifikate, keine Schlüssel. Sie heißen .pem.txt, weil .pem in
 * diesem Repo grundsätzlich nicht eingecheckt wird (.gitignore, Geheimnis-Suche).
 */
final class PrueferTest extends TestCase {
	private const NONCE = '1a2b3c4d5e6f7081';
	/** genTime der Testantworten */
	private const ZEIT = 1797882016;

	private static function datei(string $name): string {
		return (string)file_get_contents(__DIR__ . '/daten/' . $name);
	}

	private static function kopf(): string {
		return hash('sha256', 'mailarchiv-test');
	}

	public function testAnfrageIstWieErwartet(): void {
		// gleiche Bytes wie die Anfrage, aus der die Testantworten entstanden (openssl ts -query -in … -text liest sie)
		$this->assertSame(self::datei('anfrage.tsq'), Pruefer::anfrage(self::kopf(), self::NONCE));
	}

	public function testGueltigerStempel(): void {
		$s = Pruefer::pruefen(self::datei('stempel.tsr'), self::kopf(), self::NONCE, [self::datei('wurzel.pem.txt')], self::ZEIT - 60, self::ZEIT + 60);
		$this->assertSame(self::ZEIT, $s->zeit);
		$this->assertSame('5', $s->serien);
		$this->assertSame('Test TSA', $s->aussteller);
		$this->assertSame('1.3.6.1.4.1.99999.1', $s->policy);
	}

	public function testMitZwischenzertifikat(): void {
		$s = Pruefer::pruefen(self::datei('stempel-zwischen.tsr'), self::kopf(), self::NONCE, [self::datei('wurzel.pem.txt')]);
		$this->assertSame('Test TSA 2', $s->aussteller);
		$this->assertSame('6', $s->serien);
	}

	/** Antwort mit mitgeschickter Wurzel und 128-Bit-Teil in der Richtlinie (2.25.<UUID>) */
	public function testAntwortEnthaeltDieWurzel(): void {
		$s = Pruefer::pruefen(self::datei('stempel-mit-wurzel.tsr'), self::kopf(), self::NONCE, [self::datei('wurzel3.pem.txt')]);
		$this->assertSame('Test TSA 3', $s->aussteller);
		$this->assertSame('2.25.144044988825442199059434282079825079317.1.1', $s->policy);
	}

	/** Eine Wurzel in der Antwort macht sich nicht selbst vertrauenswürdig, auch nicht bei der Nachprüfung. */
	public function testMitgeschickteWurzelZaehltNichtAlsVertraut(): void {
		foreach ([false, true] as $zurZeit) {
			try {
				Pruefer::pruefen(self::datei('stempel-mit-wurzel.tsr'), self::kopf(), self::NONCE, [self::datei('wurzel.pem.txt')], zurZeit: $zurZeit);
				$this->fail('fremde Wurzel angenommen');
			} catch (ZeitstempelFehler $e) {
				$this->assertSame('wurzel', $e->grund);
			}
		}
	}

	/** Das Zertifikat der Stelle ist inzwischen abgelaufen: beim Abruf ein Fehler, bei der Nachprüfung kein Alarm. */
	public function testAbgelaufenesZertifikatZaehltZurZeitDesStempels(): void {
		$tsr = self::datei('stempel-abgelaufen.tsr');
		$s = Pruefer::pruefen($tsr, self::kopf(), null, [self::datei('wurzel3.pem.txt')], zurZeit: true);
		$this->assertSame('Test TSA abgelaufen', $s->aussteller);
		try {
			Pruefer::pruefen($tsr, self::kopf(), null, [self::datei('wurzel.pem.txt')], zurZeit: true);
			$this->fail('fremde Wurzel angenommen');
		} catch (ZeitstempelFehler $e) {
			$this->assertSame('wurzel', $e->grund);
		}
		$this->expectException(ZeitstempelFehler::class);
		Pruefer::pruefen($tsr, self::kopf(), null, [self::datei('wurzel3.pem.txt')]);
	}

	/** @return array<string, array{0: string, 1: string}> Inhalt der OID (hex), Text */
	public static function oids(): array {
		return [
			'UUID mit 128 Bit' => ['6981d8de87918e82fab7f999ceded9e785dad8150101', '2.25.144044988825442199059434282079825079317.1.1'],
			'kurz' => ['2b06010401868d1f01', '1.3.6.1.4.1.99999.1'],
			'SHA-256' => ['608648016503040201', '2.16.840.1.101.3.4.2.1'],
			'erster Teil 0' => ['0992268993f22c640101', '0.9.2342.19200300.100.1.1'],
			'zweiter Teil über 39' => ['883703', '2.999.3'],
			'2.40 und 2.47' => ['78', '2.40'],
			'leer' => ['', ''],
			'abgeschnitten' => ['2b86', ''],
			'überlang' => [str_repeat('ff', 200) . '01', ''],
		];
	}

	/** @dataProvider oids */
	#[\PHPUnit\Framework\Attributes\DataProvider('oids')]
	public function testOidText(string $hex, string $text): void {
		$this->assertSame($text, Pruefer::oidText((string)hex2bin($hex)));
	}

	public function testOhneNonceNachpruefbar(): void {
		// spätere Prüfung (Integritätsprüfung) kennt die Nonce nicht mehr
		$s = Pruefer::pruefen(self::datei('stempel.tsr'), self::kopf(), null, [self::datei('wurzel.pem.txt')]);
		$this->assertSame(self::ZEIT, $s->zeit);
	}

	/** @return array<string, array{0: string}> */
	public static function fehlerFaelle(): array {
		return [
			'anderer Hash' => ['hash'],
			'andere Nonce' => ['nonce'],
			'fremde Wurzel' => ['wurzel'],
			'zu früh' => ['zeit'],
			'zu spät' => ['zeit_spaet'],
			'verändert' => ['signatur'],
			'Müll' => ['format'],
			'abgeschnitten' => ['format_kurz'],
			'ohne Wurzel' => ['keine_wurzel'],
			'zu groß' => ['groesse'],
		];
	}

	/** @dataProvider fehlerFaelle */
	public function testFehler(string $fall): void {
		$tsr = self::datei('stempel.tsr');
		$kopf = self::kopf();
		$nonce = self::NONCE;
		$wurzeln = [self::datei('wurzel.pem.txt')];
		$vor = null;
		$nach = null;
		$erwartet = $fall;
		switch ($fall) {
			case 'hash': $kopf = hash('sha256', 'anders');
				break;
			case 'nonce': $nonce = '1a2b3c4d5e6f7082';
				break;
			case 'wurzel': $wurzeln = [self::datei('fremde-wurzel.pem.txt')];
				break;
			case 'zeit': $vor = self::ZEIT + 600;
				break;
			case 'zeit_spaet': $nach = self::ZEIT - 600;
				$erwartet = 'zeit';
				break;
			case 'signatur':
				$p = strpos($tsr, (string)hex2bin($kopf));
				$this->assertNotFalse($p);
				$tsr[$p] = chr(ord($tsr[$p]) ^ 1);
				break;
			case 'format': $tsr = str_repeat("\x30\x82\xff\xff", 50);
				break;
			case 'format_kurz': $tsr = substr($tsr, 0, 200);
				$erwartet = 'format';
				break;
			case 'keine_wurzel': $wurzeln = ['kein Zertifikat'];
				break;
			case 'groesse': $tsr = str_repeat('x', Pruefer::MAX_GROESSE + 1);
				break;
		}
		try {
			Pruefer::pruefen($tsr, $kopf, $nonce, $wurzeln, $vor, $nach);
			$this->fail('kein Fehler bei ' . $fall);
		} catch (ZeitstempelFehler $e) {
			$this->assertSame($erwartet, $e->grund);
		}
	}

	public function testAbgelehnteAntwort(): void {
		// PKIStatusInfo status = 2 (rejection), kein Token
		$tsr = Der::element(Der::SEQUENCE, Der::element(Der::SEQUENCE, Der::ganzzahl("\x02")));
		$this->expectException(ZeitstempelFehler::class);
		$this->expectExceptionMessage('abgelehnt');
		Pruefer::token($tsr);
	}

	public function testNonceIstPositivesHex(): void {
		for ($i = 0; $i < 50; $i++) {
			$n = Pruefer::nonce();
			$this->assertMatchesRegularExpression('/^[1-9a-f][0-9a-f]{0,15}$/', $n);
			// die Anfrage muss sich damit bauen lassen
			$this->assertNotSame('', Pruefer::anfrage(self::kopf(), $n));
		}
	}

	public function testAnfrageNurMitSha256Hex(): void {
		$this->expectException(ZeitstempelFehler::class);
		Pruefer::anfrage('kein-hash', self::NONCE);
	}

	public function testDerLangeLaenge(): void {
		$inhalt = str_repeat('a', 300);
		$e = Der::element(Der::OCTET_STRING, $inhalt);
		$this->assertSame("\x04\x82\x01\x2c", substr($e, 0, 4));
		$this->assertSame($inhalt, Der::lesen($e, 0)['wert']);
	}

	public function testUrlPruefung(): void {
		$this->assertTrue(ZeitstempelService::urlGueltig('https://timestamp.nexthosting.net/'));
		$this->assertTrue(ZeitstempelService::urlGueltig('http://tsa.example.com:8080/tsr'));
		$this->assertFalse(ZeitstempelService::urlGueltig('ftp://tsa.example.com/'));
		$this->assertFalse(ZeitstempelService::urlGueltig('https://nutzer:geheim@tsa.example.com/'));
		$this->assertFalse(ZeitstempelService::urlGueltig('https://'));
		$this->assertFalse(ZeitstempelService::urlGueltig('https://tsa.example.com/' . str_repeat('a', 300)));
	}

	public function testWurzelName(): void {
		$this->assertSame('Test Timestamp Root CA', ZeitstempelService::wurzelName(self::datei('wurzel.pem.txt')));
		$this->assertNull(ZeitstempelService::wurzelName('-----BEGIN CERTIFICATE-----\nkaputt\n-----END CERTIFICATE-----'));
		$this->assertNull(ZeitstempelService::wurzelName('irgendwas'));
	}

	/** Das Zertifikat des Dienstes statt der Wurzel ist die häufigste Verwechslung: gleich beim Speichern ablehnen */
	public function testNurEchteWurzelnZaehlen(): void {
		$this->assertTrue(ZeitstempelService::enthaeltWurzel(self::datei('wurzel.pem.txt')));
		$this->assertFalse(ZeitstempelService::enthaeltWurzel(self::datei('blatt.pem.txt')));
		$this->assertTrue(ZeitstempelService::enthaeltWurzel(self::datei('blatt.pem.txt') . self::datei('wurzel3.pem.txt')));
	}

	public function testLiesmichIstEhrlich(): void {
		$t = ZeitstempelService::liesmich();
		$this->assertStringContainsString('openssl ts -verify -digest', $t);
		$this->assertStringContainsString('keine qualifizierten Zeitstempel nach eIDAS', $t);
		$this->assertStringContainsString('not qualified timestamps under eIDAS', $t);
		$this->assertStringNotContainsStringIgnoringCase('rechts' . 'sicher', $t);
		$this->assertStringNotContainsStringIgnoringCase('kon' . 'form', $t);
	}
}
