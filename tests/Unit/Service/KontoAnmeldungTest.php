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
 * Plus „konto_anmeldung“ (0.8.0): Anmeldung mit Google oder Microsoft (Einzelanmeldung, Microsoft-App-Zugang).
 * Frei bleibt 1 Postfach per Passwort. Bestandsschutz für Postfächer, die vor 0.8.0 so angelegt waren. Endet Plus,
 * pausieren die übrigen Google-/Microsoft-Postfächer (nichts gelöscht) und laufen mit Plus wieder an.
 */
class KontoAnmeldungTest extends TestCase {
	/** @var array<int, string> neue Zustände je Postfach aus kontingentDurchsetzen */
	private array $gesetzt = [];

	/**
	 * @param list<string> $funktionen Plus-Funktionen der Lizenz (leer = ohne Plus)
	 * @param list<array<string, mixed>> $zeilen Bestand in ma_postfach
	 */
	private function dienst(array $funktionen, array $zeilen = [], ?int $plaetze = null): PostfachService&MockObject {
		$lizenz = $this->createMock(Lizenz::class);
		$lizenz->method('hat')->willReturnCallback(fn (string $f): bool => in_array($f, $funktionen, true));
		$lizenz->method('plaetze')->willReturn($funktionen === [] ? null : $plaetze);
		$konfig = $this->createMock(Konfig::class);
		$konfig->method('erlaubtePorts')->willReturn([993, 143]);
		$konfig->method('lokaleServerErlaubt')->willReturn(false);
		$konfig->method('oauthHost')->willReturnCallback(fn (string $a): ?string => match (true) {
			str_starts_with($a, 'ms_') => 'outlook.office365.com',
			str_starts_with($a, 'google_') => 'imap.gmail.com',
			default => null,
		});
		$geheimnis = $this->createMock(GeheimnisService::class);
		$geheimnis->method('verschluesseln')->willReturn('verschluesselt');
		$db = $this->createMock(IDBConnection::class);
		// Alles hier geschieht ohne Datenbank (Bestand kommt aus alleRoh/roh, Zustände über zustandRoh)
		$db->expects($this->never())->method('getQueryBuilder');
		$p = $this->getMockBuilder(PostfachService::class)
			->setConstructorArgs([
				$db, $lizenz, $geheimnis,
				$this->createMock(ProtokollService::class),
				$this->createMock(ZugriffService::class),
				$konfig,
				$this->createMock(ITimeFactory::class),
			])
			->onlyMethods(['alleRoh', 'roh', 'zustandRoh'])
			->getMock();
		$p->method('alleRoh')->willReturn($zeilen);
		$p->method('roh')->willReturnCallback(function (int $id) use ($zeilen): ?array {
			foreach ($zeilen as $z) {
				if ($z['id'] === $id) {
					return $z;
				}
			}
			return null;
		});
		$p->method('zustandRoh')->willReturnCallback(function (int $id, string $zustand): void {
			$this->gesetzt[$id] = $zustand;
		});
		return $p;
	}

	/** @return array<string, mixed> */
	private static function postfach(int $id, string $auth, string $zustand = 'aktiv', int $bestand = 0): array {
		return [
			'id' => $id, 'art' => 'imap', 'name' => 'P' . $id, 'zustand' => $zustand, 'auth_art' => $auth, 'oauth_bestand' => $bestand,
			'host' => $auth === 'passwort' ? 'mail.example.test' : (str_starts_with($auth, 'ms_') ? 'outlook.office365.com' : 'imap.gmail.com'),
			'port' => 993, 'sicherheit' => 'ssl', 'benutzer' => 'p' . $id . '@example.test', 'oauth_id' => $auth === 'passwort' ? null : 1,
			'geheimnis' => 'x', 'takt_min' => 15, 'mails' => 0,
		];
	}

	/**
	 * Eingaben prüfen wie beim Anlegen/Ändern (privat, ohne Datenbank).
	 *
	 * @param array<string, mixed> $d
	 * @param array<string, mixed>|null $alt
	 * @return array<string, string|int|null>
	 */
	private static function pruefen(PostfachService $p, array $d, ?array $alt = null): array {
		$m = new \ReflectionMethod(PostfachService::class, 'pruefen');
		/** @var array<string, string|int|null> */
		return $m->invoke($p, $d, 'imap', $alt);
	}

	/** @return array<string, mixed> */
	private static function eingabe(string $auth): array {
		return ['name' => 'Neu', 'auth_art' => $auth, 'host' => 'mail.example.test', 'benutzer' => 'neu@example.test', 'oauth_id' => 1, 'passwort' => 'geheim'];
	}

	private function erwartePlus(string $funktion, callable $f): void {
		try {
			$f();
			$this->fail('PlusNoetig(' . $funktion . ') erwartet');
		} catch (PlusNoetig $e) {
			$this->assertSame($funktion, $e->funktion);
		}
	}

	// ----- frei -----

	public function testFreiPasswortGehtGoogleUndMicrosoftNicht(): void {
		$p = $this->dienst([]);
		$this->assertSame('passwort', self::pruefen($p, self::eingabe('passwort'))['auth_art']);
		foreach (['google_nutzer', 'ms_nutzer', 'ms_app'] as $auth) {
			$this->erwartePlus('konto_anmeldung', fn () => self::pruefen($p, self::eingabe($auth)));
		}
		// Das Dienstkonto bleibt bei seinem eigenen Merkmal
		$this->erwartePlus('google_dienstkonto', fn () => self::pruefen($p, self::eingabe('google_dienst')));
	}

	public function testFreiAnlegenScheitertVorDerDatenbank(): void {
		$this->erwartePlus('konto_anmeldung', fn () => $this->dienst([])->anlegen(['art' => 'imap'] + self::eingabe('google_nutzer'), 'admin'));
	}

	public function testFreiKeinWechselZuGoogle(): void {
		$alt = self::postfach(1, 'passwort');
		$this->erwartePlus('konto_anmeldung', fn () => self::pruefen($this->dienst([], [$alt]), ['auth_art' => 'google_nutzer', 'oauth_id' => 1], $alt));
	}

	public function testErlaubtIstRein(): void {
		$this->assertTrue(PostfachService::anmeldungErlaubtIn(self::postfach(1, 'passwort'), false));
		$this->assertTrue(PostfachService::anmeldungErlaubtIn(self::postfach(1, 'google_dienst'), false));
		$this->assertTrue(PostfachService::anmeldungErlaubtIn(['art' => 'import', 'auth_art' => 'ms_nutzer'], false));
		$this->assertFalse(PostfachService::anmeldungErlaubtIn(self::postfach(1, 'google_nutzer'), false));
		$this->assertFalse(PostfachService::anmeldungErlaubtIn(self::postfach(1, 'ms_app'), false));
	}

	// ----- Plus -----

	public function testPlusGoogleUndMicrosoft(): void {
		$p = $this->dienst(['konto_anmeldung', 'postfaecher'], [], 9);
		$this->assertSame(['host' => 'imap.gmail.com', 'auth' => 'google_nutzer', 'oauth' => 1], self::kurz(self::pruefen($p, self::eingabe('google_nutzer'))));
		$this->assertSame(['host' => 'outlook.office365.com', 'auth' => 'ms_nutzer', 'oauth' => 1], self::kurz(self::pruefen($p, self::eingabe('ms_nutzer'))));
		$this->assertSame('ms_app', self::pruefen($p, self::eingabe('ms_app'))['auth_art']);
		$this->assertTrue(PostfachService::anmeldungErlaubtIn(self::postfach(1, 'google_nutzer'), true));
	}

	/**
	 * @param array<string, string|int|null> $w
	 * @return array{host: mixed, auth: mixed, oauth: mixed}
	 */
	private static function kurz(array $w): array {
		return ['host' => $w['host'] ?? null, 'auth' => $w['auth_art'] ?? null, 'oauth' => $w['oauth_id'] ?? null];
	}

	// ----- Bestandsschutz -----

	public function testBestandLaeuftOhnePlusWeiter(): void {
		$alt = self::postfach(1, 'ms_nutzer', 'aktiv', 1);
		$this->assertTrue(PostfachService::anmeldungErlaubtIn($alt, false));
		$p = $this->dienst([], [$alt]);
		// Bearbeiten (Name, Takt) bleibt möglich, der Schutz bleibt
		$w = self::pruefen($p, ['name' => 'Umbenannt', 'takt_min' => 30], $alt);
		$this->assertSame('Umbenannt', $w['name']);
		$this->assertArrayNotHasKey('oauth_bestand', $w);
		// Abholung läuft weiter
		$r = $p->kontingentDurchsetzen();
		$this->assertSame(['aktiv' => 1, 'pausiert' => 0, 'neu_pausiert' => 0, 'neu_pausiert_anmeldung' => 0, 'pausiert_anmeldung' => 0], $r);
		$this->assertSame([], $this->gesetzt);
	}

	public function testBestandGiltNurFuerDieEigeneAnmeldeart(): void {
		$alt = self::postfach(1, 'ms_nutzer', 'aktiv', 1);
		$p = $this->dienst([], [$alt]);
		$this->erwartePlus('konto_anmeldung', fn () => self::pruefen($p, ['auth_art' => 'google_nutzer'], $alt));
		// Wechsel zum Passwort ist frei, danach ist der Schutz weg
		$w = self::pruefen($p, ['auth_art' => 'passwort', 'host' => 'mail.example.test', 'passwort' => 'geheim'], $alt);
		$this->assertSame(0, $w['oauth_bestand']);
	}

	// ----- Plus-Ende und Rückkehr -----

	public function testPlusEndePausiertOhneLoeschenUndPasswortBleibt(): void {
		$zeilen = [self::postfach(1, 'google_nutzer'), self::postfach(2, 'ms_app'), self::postfach(3, 'passwort')];
		$p = $this->dienst([], $zeilen);
		$r = $p->kontingentDurchsetzen();
		$this->assertSame([1 => 'pausiert_lizenz', 2 => 'pausiert_lizenz'], $this->gesetzt);
		$this->assertSame(2, $r['neu_pausiert_anmeldung']);
		$this->assertSame(2, $r['pausiert_anmeldung']);
		$this->assertSame(0, $r['neu_pausiert']);
		// Die pausierten belegen keinen Platz: das freie Passwort-Postfach läuft weiter
		$this->assertSame(1, $p->genutzt());
		$this->assertSame(1, $r['aktiv']);
	}

	public function testOhnePlusNichtVonHandFortsetzen(): void {
		$zeilen = [self::postfach(1, 'google_nutzer', 'pausiert_lizenz')];
		$this->erwartePlus('konto_anmeldung', fn () => $this->dienst([], $zeilen)->zustandSetzen(1, 'aktiv', 'admin'));
	}

	public function testPlusZurueckLaeuftWiederAn(): void {
		$zeilen = [self::postfach(1, 'google_nutzer', 'pausiert_lizenz'), self::postfach(2, 'ms_nutzer', 'pausiert_lizenz'), self::postfach(3, 'passwort')];
		$r = $this->dienst(['konto_anmeldung', 'postfaecher'], $zeilen, 9)->kontingentDurchsetzen();
		$this->assertSame([1 => 'aktiv', 2 => 'aktiv'], $this->gesetzt);
		$this->assertSame(3, $r['aktiv']);
		$this->assertSame(0, $r['pausiert_anmeldung']);
	}

	public function testVonHandPausiertBleibtPausiert(): void {
		$this->dienst([], [self::postfach(1, 'google_nutzer', 'pausiert')])->kontingentDurchsetzen();
		$this->assertSame([], $this->gesetzt);
	}

	// ----- Neu anmelden -----

	public function testNeuAnmelden(): void {
		$z = self::postfach(1, 'google_nutzer');
		$this->assertFalse(PostfachService::neuAnmeldenIn($z));
		$this->assertTrue(PostfachService::neuAnmeldenIn(['fehler_text' => 'anmeldung_noetig: invalid_grant'] + $z));
		$this->assertTrue(PostfachService::neuAnmeldenIn(['geheimnis' => null] + $z));
		$this->assertFalse(PostfachService::neuAnmeldenIn(['fehler_text' => 'verbindung'] + $z));
		// App-Zugang und Passwort kennen keine Anmeldung im Browser
		$this->assertFalse(PostfachService::neuAnmeldenIn(['fehler_text' => 'anmeldung_noetig'] + self::postfach(2, 'ms_app')));
		$this->assertFalse(PostfachService::neuAnmeldenIn(['geheimnis' => null] + self::postfach(3, 'passwort')));
	}
}
