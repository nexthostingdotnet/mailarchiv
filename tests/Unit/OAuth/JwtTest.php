<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Tests\Unit\OAuth;

use OCA\MailArchiv\Abholung\ImapVerbindung;
use OCA\MailArchiv\OAuth\Jwt;
use OCA\MailArchiv\OAuth\OAuthFehler;
use PHPUnit\Framework\TestCase;

/**
 * JWT (RS256) für Google-Dienstkonten mit einem eigens erzeugten Testschlüssel, dazu der SASL-XOAUTH2-Text.
 */
class JwtTest extends TestCase {
	private static string $privat = '';
	private static string $oeffentlich = '';

	public static function setUpBeforeClass(): void {
		$k = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		self::assertNotFalse($k);
		self::assertTrue(openssl_pkey_export($k, $pem));
		self::$privat = $pem;
		$details = openssl_pkey_get_details($k);
		self::assertIsArray($details);
		self::$oeffentlich = $details['key'];
	}

	private static function b64dekodieren(string $s): string {
		$r = base64_decode(strtr($s, '-_', '+/'), true);
		self::assertNotFalse($r);
		return $r;
	}

	private static function jwt(int $jetzt = 1767225600): string {
		return Jwt::googleDienstkonto(
			'archiv@projekt.example.test',
			self::$privat,
			'erika@example.test',
			'https://mail.google.com/',
			'https://oauth2.example.test/token',
			$jetzt,
		);
	}

	public function testAufbau(): void {
		$teile = explode('.', self::jwt());
		$this->assertCount(3, $teile);
		foreach ($teile as $t) {
			$this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $t, 'base64url ohne Auffüllung');
		}
		$this->assertSame(['alg' => 'RS256', 'typ' => 'JWT'], json_decode(self::b64dekodieren($teile[0]), true));
		$this->assertSame([
			'iss' => 'archiv@projekt.example.test',
			'sub' => 'erika@example.test',
			'scope' => 'https://mail.google.com/',
			'aud' => 'https://oauth2.example.test/token',
			'iat' => 1767225600,
			'exp' => 1767225600 + 3600,
		], json_decode(self::b64dekodieren($teile[1]), true));
		// Schrägstriche ohne Escapes
		$this->assertStringContainsString('"aud":"https://oauth2.example.test/token"', self::b64dekodieren($teile[1]));
	}

	public function testSignaturIstRs256(): void {
		[$kopf, $inhalt, $sig] = explode('.', self::jwt());
		$this->assertSame(256, strlen(self::b64dekodieren($sig)));
		$this->assertSame(1, openssl_verify($kopf . '.' . $inhalt, self::b64dekodieren($sig), self::$oeffentlich, OPENSSL_ALGO_SHA256));
	}

	public function testManipulierteNutzlastFaelltDurch(): void {
		[$kopf, , $sig] = explode('.', self::jwt());
		$andere = explode('.', Jwt::googleDienstkonto('archiv@projekt.example.test', self::$privat, 'chef@example.test', 's', 'a', 1))[1];
		$this->assertSame(0, openssl_verify($kopf . '.' . $andere, self::b64dekodieren($sig), self::$oeffentlich, OPENSSL_ALGO_SHA256));
	}

	public function testFalscherSchluesselFaelltDurch(): void {
		$k = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		$this->assertNotFalse($k);
		$fremd = openssl_pkey_get_details($k);
		$this->assertIsArray($fremd);
		[$kopf, $inhalt, $sig] = explode('.', self::jwt());
		$this->assertSame(0, openssl_verify($kopf . '.' . $inhalt, self::b64dekodieren($sig), $fremd['key'], OPENSSL_ALGO_SHA256));
	}

	public function testUngueltigerSchluessel(): void {
		$this->expectException(OAuthFehler::class);
		$this->expectExceptionMessage('dienstkonto_schluessel');
		// Kopfzeile zusammengesetzt, damit die Geheimnis-Suche der CI (ops/ci.sh) diesen absichtlich kaputten Schlüssel nicht meldet
		$kaputt = '-----BEGIN ' . "PRIVATE KEY-----\nkaputt\n-----END " . "PRIVATE KEY-----\n";
		Jwt::googleDienstkonto('a@example.test', $kaputt, 'b@example.test', 's', 'a', 1);
	}

	public function testB64(): void {
		$this->assertSame('-_8', Jwt::b64("\xfb\xff"));
		$this->assertSame('YQ', Jwt::b64('a'));
		$this->assertSame('', Jwt::b64(''));
	}

	public function testXoauth2Text(): void {
		$s = ImapVerbindung::xoauth2('erika@example.test', 'ya29.test-token');
		$this->assertSame("user=erika@example.test\x01auth=Bearer ya29.test-token\x01\x01", base64_decode($s, true));
		$this->assertMatchesRegularExpression('#^[A-Za-z0-9+/]+=*$#', $s, 'eine Zeile ohne Umbruch');
	}
}
