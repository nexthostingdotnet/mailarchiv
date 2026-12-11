<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Tests\Unit\Anker;

use OCA\MailArchiv\Anker\Beleg;
use OCA\MailArchiv\Lizenz\AnkerSchluessel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Anker-Belege (Ed25519): mit eigens erzeugten sodium-Testschlüsseln signieren und prüfen; jede Manipulation fällt durch.
 */
class BelegTest extends TestCase {
	private const KID = 'test-2026';
	private const DATEN = ['tag' => '2026-12-01', 'seq' => 42, 'kopf_hash' => 'ab12cd34ab12cd34ab12cd34ab12cd34ab12cd34ab12cd34ab12cd34ab12cd34', 'zeit' => 1764547200];

	private static string $geheim = '';
	private static string $oeffentlich = '';

	public static function setUpBeforeClass(): void {
		$paar = sodium_crypto_sign_keypair();
		self::$geheim = sodium_crypto_sign_secretkey($paar);
		self::$oeffentlich = sodium_crypto_sign_publickey($paar);
	}

	private static function b64url(string $s): string {
		return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
	}

	/** @return array<string, string> */
	private static function schluessel(): array {
		return [self::KID => base64_encode(self::$oeffentlich)];
	}

	/** @return array{kid: string, daten: string, signatur: string} */
	private static function umschlag(array $daten = self::DATEN, string $kid = self::KID, ?string $geheim = null): array {
		$d = self::b64url((string)json_encode($daten));
		$sig = sodium_crypto_sign_detached(Beleg::ZWECK . $kid . "\n" . $d, $geheim ?? self::$geheim);
		return ['kid' => $kid, 'daten' => $d, 'signatur' => self::b64url($sig)];
	}

	public function testGueltigerBeleg(): void {
		$this->assertSame(self::DATEN, Beleg::pruefen(self::umschlag(), self::schluessel()));
	}

	public function testSchluesselAuchAlsBase64Url(): void {
		$s = [self::KID => self::b64url(self::$oeffentlich)];
		$this->assertSame(self::DATEN, Beleg::pruefen(self::umschlag(), $s));
	}

	public function testSignaturMitAuffuellung(): void {
		$u = self::umschlag();
		$u['signatur'] = base64_encode((string)base64_decode(strtr($u['signatur'], '-_', '+/')));
		$this->assertSame(self::DATEN, Beleg::pruefen($u, self::schluessel()));
	}

	public function testManipulierteDatenFallenDurch(): void {
		$u = self::umschlag();
		$anders = self::DATEN;
		$anders['seq'] = 43;
		$u['daten'] = self::b64url((string)json_encode($anders));
		$this->assertNull(Beleg::pruefen($u, self::schluessel()));
	}

	public function testManipulierteSignaturFaelltDurch(): void {
		$u = self::umschlag();
		$roh = (string)base64_decode(strtr($u['signatur'], '-_', '+/'));
		$roh[10] = chr(ord($roh[10]) ^ 1);
		$u['signatur'] = self::b64url($roh);
		$this->assertNull(Beleg::pruefen($u, self::schluessel()));
	}

	public function testKidIstMitSigniert(): void {
		// gleicher Schlüssel unter zweitem Namen: Beleg für „test-2026“ darf nicht als „anderer“ durchgehen
		$u = self::umschlag();
		$u['kid'] = 'anderer';
		$this->assertNull(Beleg::pruefen($u, ['anderer' => base64_encode(self::$oeffentlich)] + self::schluessel()));
	}

	public function testZweckzeileIstPflicht(): void {
		$d = self::b64url((string)json_encode(self::DATEN));
		$sig = sodium_crypto_sign_detached(self::KID . "\n" . $d, self::$geheim);
		$this->assertNull(Beleg::pruefen(['kid' => self::KID, 'daten' => $d, 'signatur' => self::b64url($sig)], self::schluessel()));
	}

	public function testFremderSchluesselFaelltDurch(): void {
		$fremd = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
		$this->assertNull(Beleg::pruefen(self::umschlag(geheim: $fremd), self::schluessel()));
	}

	public function testUnbekannteKid(): void {
		$this->assertNull(Beleg::pruefen(self::umschlag(kid: 'unbekannt'), self::schluessel()));
	}

	/** @return array<string, array{0: array<string, mixed>}> */
	public static function kaputteUmschlaege(): array {
		return [
			'leer' => [[]],
			'ohne Signatur' => [['kid' => self::KID, 'daten' => 'e30']],
			'Zahl statt Text' => [['kid' => self::KID, 'daten' => 'e30', 'signatur' => 5]],
			'kid als Liste' => [['kid' => [self::KID], 'daten' => 'e30', 'signatur' => str_repeat('A', 86)]],
			'Signatur zu kurz' => [['kid' => self::KID, 'daten' => 'e30', 'signatur' => 'AAAA']],
			'Signatur kein base64' => [['kid' => self::KID, 'daten' => 'e30', 'signatur' => str_repeat('!', 86)]],
			'Daten kein base64' => [['kid' => self::KID, 'daten' => '***', 'signatur' => str_repeat('A', 86)]],
		];
	}

	#[DataProvider('kaputteUmschlaege')]
	public function testKaputteUmschlaege(array $u): void {
		$this->assertNull(Beleg::pruefen($u, self::schluessel()));
	}

	public function testKaputterOeffentlicherSchluessel(): void {
		$this->assertNull(Beleg::pruefen(self::umschlag(), [self::KID => 'zu-kurz']));
		$this->assertNull(Beleg::pruefen(self::umschlag(), [self::KID => '%%%']));
	}

	public function testSigniertesNichtObjektErgibtNull(): void {
		$d = self::b64url('"nur Text"');
		$sig = sodium_crypto_sign_detached(Beleg::ZWECK . self::KID . "\n" . $d, self::$geheim);
		$this->assertNull(Beleg::pruefen(['kid' => self::KID, 'daten' => $d, 'signatur' => self::b64url($sig)], self::schluessel()));
	}

	public function testEingebauteLiveSchluesselNehmenFremdSigniertesNichtAn(): void {
		// seit 10.12.2026: anker-2026a (apps01) und anker-2026b (Reserve) – je 32 Byte
		$this->assertSame(['anker-2026a', 'anker-2026b'], array_keys(AnkerSchluessel::EINGEBAUT));
		foreach (AnkerSchluessel::EINGEBAUT as $pub) {
			$this->assertSame(32, strlen((string)base64_decode($pub, true)));
		}
		// ein mit einem anderen Schlüssel signierter Beleg unter der Live-kid wird nicht angenommen
		$this->assertNull(Beleg::pruefen(self::umschlag(kid: 'anker-2026a'), AnkerSchluessel::EINGEBAUT));
	}
}
