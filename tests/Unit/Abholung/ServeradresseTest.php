<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Tests\Unit\Abholung;

use OCA\MailArchiv\Abholung\ImapFehler;
use OCA\MailArchiv\Abholung\ImapVerbindung;
use OCA\MailArchiv\Abholung\Serveradresse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * SSRF-Sperre für IMAP-Server: private, lokale und Link-Local-Adressen werden abgewiesen – auch dann, wenn erst die
 * DNS-Auflösung sie liefert (DNS-Rebinding). Verbunden wird mit genau der geprüften IP.
 */
class ServeradresseTest extends TestCase {
	/** @param array<string, list<string>> $dns */
	private static function mit(array $dns, ?int &$aufrufe = null): Serveradresse {
		$aufrufe = 0;
		return new Serveradresse(function (string $host) use ($dns, &$aufrufe): array {
			$aufrufe++;
			return $dns[$host] ?? [];
		});
	}

	/** @return array<string, array{string}> */
	public static function gesperrteAdressen(): array {
		return [
			'0.0.0.0' => ['0.0.0.0'],
			'0/8' => ['0.1.2.3'],
			'127/8' => ['127.0.0.1'],
			'127/8 Ende' => ['127.255.255.254'],
			'10/8' => ['10.20.30.40'],
			'172.16/12 Anfang' => ['172.16.0.1'],
			'172.16/12 Ende' => ['172.31.255.255'],
			'192.168/16' => ['192.168.1.10'],
			'169.254/16' => ['169.254.169.254'],
			'::1' => ['::1'],
			'::' => ['::'],
			'IPv4-kompatibel ::127.0.0.1' => ['::7f00:1'],
			'NAT64 lokal 64:ff9b:1::/48' => ['64:ff9b:1::a00:1'],
			'Site-Local fec0::/10' => ['fec0::1'],
			'6to4-Relay' => ['192.88.99.1'],
			'fc00::/7 fc' => ['fc00::1'],
			'fc00::/7 fd' => ['fd12:3456:789a::1'],
			'fe80::/10' => ['fe80::1'],
			'fe80::/10 Ende' => ['febf:ffff::1'],
			'IPv4-gemappt' => ['::ffff:127.0.0.1'],
			'IPv4-gemappt privat' => ['::ffff:192.168.0.5'],
			// Sicherheit-2 Nr. 49: bisher durchgelassene Bereiche
			'100.64/10 CGNAT' => ['100.64.0.1'],
			'100.64/10 Ende' => ['100.127.255.254'],
			'192.0.0/24' => ['192.0.0.170'],
			'192.0.2/24' => ['192.0.2.1'],
			'198.18/15' => ['198.19.255.1'],
			'198.51.100/24' => ['198.51.100.7'],
			'203.0.113/24' => ['203.0.113.9'],
			'Multicast v4' => ['224.0.0.1'],
			'240/4' => ['240.0.0.1'],
			'Broadcast' => ['255.255.255.255'],
			'NAT64 auf 127.0.0.1' => ['64:ff9b::7f00:1'],
			'NAT64 auf 10.0.0.1' => ['64:ff9b::a00:1'],
			'6to4 auf 192.168.1.1' => ['2002:c0a8:101::1'],
			'Teredo' => ['2001:0:4136:e378::1'],
			'Dokumentation v6' => ['2001:db8::1'],
			'Multicast v6' => ['ff02::1'],
			'Verwerfen 100::/64' => ['100::1'],
		];
	}

	#[DataProvider('gesperrteAdressen')]
	public function testGesperrt(string $ip): void {
		$this->assertTrue(Serveradresse::gesperrt($ip), $ip);
	}

	/** @return array<string, array{string}> */
	public static function freieAdressen(): array {
		return [
			'öffentlich v4' => ['93.184.216.34'],
			'knapp vor 172.16' => ['172.15.255.255'],
			'knapp nach 172.31' => ['172.32.0.1'],
			'knapp neben 169.254' => ['169.255.0.1'],
			'192.169' => ['192.169.0.1'],
			'11.0.0.1' => ['11.0.0.1'],
			'öffentlich v6' => ['2a01:4f8::1'],
			'fe7f (knapp vor fe80::/10)' => ['fe7f::1'],
			'fbff (nicht in fc00::/7)' => ['fbff::1'],
			'100.128 (nach CGNAT)' => ['100.128.0.1'],
			'NAT64 auf öffentliche Adresse' => ['64:ff9b::5db8:d822'],
			'6to4 auf öffentliche Adresse' => ['2002:5db8:d822::1'],
			'2001:4860 (nicht Teredo)' => ['2001:4860:4860::8888'],
		];
	}

	#[DataProvider('freieAdressen')]
	public function testFrei(string $ip): void {
		$this->assertFalse(Serveradresse::gesperrt($ip), $ip);
	}

	public function testUnlesbareAdresseGiltAlsGesperrt(): void {
		$this->assertTrue(Serveradresse::gesperrt('kein-ip'));
	}

	#[DataProvider('gesperrteAdressen')]
	public function testIpLiteralWirdAbgewiesen(string $ip): void {
		$aufrufe = 0;
		$a = self::mit([], $aufrufe);
		try {
			$a->pruefen($ip, false);
			$this->fail('nicht abgewiesen: ' . $ip);
		} catch (ImapFehler $e) {
			$this->assertSame('lokal', $e->getMessage());
		}
		$this->assertSame(0, $aufrufe, 'IP-Literale werden nicht aufgelöst');
	}

	public function testIpv6InKlammern(): void {
		$this->expectExceptionObject(new ImapFehler('lokal'));
		self::mit([])->pruefen('[::1]', false);
	}

	public function testNameMitPrivaterAdresseWirdAbgewiesen(): void {
		// DNS-Rebinding: öffentlicher Name, der auf eine interne Adresse zeigt
		$this->expectExceptionObject(new ImapFehler('lokal'));
		self::mit(['imap.boese.example' => ['192.168.0.10']])->pruefen('imap.boese.example', false);
	}

	public function testEinePrivateUnterMehrerenReicht(): void {
		$this->expectExceptionObject(new ImapFehler('lokal'));
		self::mit(['mx.example' => ['93.184.216.34', '10.0.0.5']])->pruefen('mx.example', false);
	}

	public function testPrivateIpv6ImAaaa(): void {
		$this->expectExceptionObject(new ImapFehler('lokal'));
		self::mit(['mx.example' => ['93.184.216.34', 'fd00::5']])->pruefen('MX.Example', false);
	}

	public function testLocalhostNameWirdAbgewiesen(): void {
		$this->expectExceptionObject(new ImapFehler('lokal'));
		self::mit(['localhost' => ['127.0.0.1', '::1']])->pruefen('localhost', false);
	}

	public function testOeffentlicherNameLiefertDieGepruefteIp(): void {
		$aufrufe = 0;
		$a = self::mit(['imap.example' => ['2a01:4f8::25', '93.184.216.34']], $aufrufe);
		$this->assertSame('93.184.216.34', $a->pruefen('imap.example', false), 'IPv4 zuerst');
		$this->assertSame(1, $aufrufe, 'genau eine Auflösung je Verbindung');
	}

	public function testNurIpv6(): void {
		$this->assertSame('2a01:4f8::25', self::mit(['imap.example' => ['2a01:4f8::25']])->pruefen('imap.example', false));
	}

	public function testKeineAufloesung(): void {
		$this->expectExceptionObject(new ImapFehler('aufloesung'));
		self::mit([])->pruefen('gibt-es-nicht.example', false);
	}

	public function testUnsinnigeAntwortZaehltNicht(): void {
		$this->expectExceptionObject(new ImapFehler('aufloesung'));
		self::mit(['x.example' => ['kein-ip', '']])->pruefen('x.example', false);
	}

	public function testLeererName(): void {
		$this->expectExceptionObject(new ImapFehler('host'));
		self::mit([])->pruefen('  ', false);
	}

	public function testErlaubtLaesstLokaleZu(): void {
		$a = self::mit(['localhost' => ['127.0.0.1']]);
		$this->assertSame('127.0.0.1', $a->pruefen('localhost', true));
		$this->assertSame('192.168.0.10', $a->pruefen('192.168.0.10', true));
	}

	public function testZielSetztIpv6InKlammern(): void {
		$this->assertSame('[2a01:4f8::25]', Serveradresse::ziel('2a01:4f8::25'));
		$this->assertSame('93.184.216.34', Serveradresse::ziel('93.184.216.34'));
	}

	/**
	 * Verbunden wird mit der geprüften IP, nicht mit dem Namen: ein Name, der beim zweiten Nachschlagen anders
	 * aufgelöst würde, spielt keine Rolle mehr. Hier: Name ist nicht auflösbar, Verbindung geht trotzdem an die IP.
	 */
	public function testVerbindungNutztDieIpNichtDenNamen(): void {
		$server = @stream_socket_server('tcp://127.0.0.1:0', $nr, $text);
		$this->assertIsResource($server, $text);
		$name = stream_socket_get_name($server, false);
		$this->assertIsString($name);
		$port = (int)substr($name, (int)strrpos($name, ':') + 1);
		$v = new ImapVerbindung('', 2);
		try {
			// Klartext-Server antwortet nicht mit TLS → Fehler „gruss“/„tls“, aber erst NACH erfolgreichem Verbindungsaufbau
			$v->verbinden('name-der-nicht-aufgeloest-wird.invalid', $port, 'starttls', '127.0.0.1');
			$this->fail('kein Fehler');
		} catch (ImapFehler $e) {
			$this->assertNotSame('verbindung', $e->getMessage(), 'Verbindung ging an die IP');
		} finally {
			fclose($server);
		}
	}
}
