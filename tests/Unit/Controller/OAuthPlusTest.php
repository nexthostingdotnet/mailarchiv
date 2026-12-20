<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Tests\Unit\Controller;

use OCA\MailArchiv\Controller\OAuthController;
use OCA\MailArchiv\Notification\Melder;
use OCA\MailArchiv\OAuth\OAuthService;
use OCA\MailArchiv\Service\PostfachService;
use OCA\MailArchiv\Service\ProtokollService;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\IRequest;
use OCP\ISession;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\Security\ISecureRandom;
use PHPUnit\Framework\TestCase;

/**
 * Anmeldung beim Anbieter (Start und Rückkehr) ist ohne Plus „konto_anmeldung“ gesperrt, außer für Postfächer mit
 * Bestandsschutz: die müssen eine abgelaufene Anmeldung erneuern können.
 */
class OAuthPlusTest extends TestCase {
	/** @var array<string, mixed> */
	private array $sitzung = [];
	private bool $eingeloest = false;

	/** @param array<string, mixed> $postfach */
	private function controller(array $postfach, bool $plus): OAuthController {
		$p = $this->createMock(PostfachService::class);
		$p->method('roh')->willReturn($postfach);
		$p->method('anmeldungErlaubt')->willReturnCallback(fn (array $z): bool => PostfachService::anmeldungErlaubtIn($z, $plus));
		$oauth = $this->createMock(OAuthService::class);
		$oauth->method('anmeldeAdresse')->willReturn('https://login.example.test/authorize');
		$oauth->method('codeEinloesen')->willReturnCallback(function (): void {
			$this->eingeloest = true;
		});
		$sitzung = $this->createMock(ISession::class);
		$sitzung->method('set')->willReturnCallback(function (string $k, mixed $v): void {
			$this->sitzung[$k] = $v;
		});
		$sitzung->method('get')->willReturnCallback(fn (string $k): mixed => $this->sitzung[$k] ?? null);
		$url = $this->createMock(IURLGenerator::class);
		$url->method('linkToRouteAbsolute')->willReturn('https://cloud.example.test/x');
		$zufall = $this->createMock(ISecureRandom::class);
		$zufall->method('generate')->willReturn('abc');
		return new OAuthController(
			$this->createMock(IRequest::class), $oauth, $p, $this->createMock(ProtokollService::class), $sitzung,
			$this->createMock(IUserSession::class), $url, $zufall, $this->createMock(Melder::class),
		);
	}

	/** @return array<string, mixed> */
	private static function postfach(int $bestand): array {
		return ['id' => 7, 'art' => 'imap', 'auth_art' => 'google_nutzer', 'oauth_bestand' => $bestand];
	}

	public function testStartOhnePlusGesperrt(): void {
		$r = $this->controller(self::postfach(0), false)->start(7);
		$this->assertSame(403, $r->getStatus());
		$this->assertSame(['fehler' => 'plus_noetig', 'funktion' => 'konto_anmeldung'], $r->getData());
		$this->assertSame([], $this->sitzung);
	}

	public function testStartMitPlusOderBestand(): void {
		foreach ([[0, true], [1, false]] as [$bestand, $plus]) {
			$r = $this->controller(self::postfach($bestand), $plus)->start(7);
			$this->assertSame(200, $r->getStatus());
			$this->assertSame('https://login.example.test/authorize', $r->getData()['adresse']);
		}
	}

	public function testRueckkehrNachPlusEndeLoestNichtsEin(): void {
		$this->sitzung['mailarchiv_oauth'] = json_encode(['state' => 'abc', 'verifier' => 'v', 'postfach' => 7, 'zeit' => time()]);
		$r = $this->controller(self::postfach(0), false)->rueckkehr('abc', 'code');
		$this->assertInstanceOf(RedirectResponse::class, $r);
		$this->assertStringEndsWith('?oauth=plus', $r->getRedirectURL());
		$this->assertFalse($this->eingeloest);
	}

	public function testRueckkehrMitPlus(): void {
		$this->sitzung['mailarchiv_oauth'] = json_encode(['state' => 'abc', 'verifier' => 'v', 'postfach' => 7, 'zeit' => time()]);
		$r = $this->controller(self::postfach(0), true)->rueckkehr('abc', 'code');
		$this->assertStringEndsWith('?oauth=ok', $r->getRedirectURL());
		$this->assertTrue($this->eingeloest);
	}
}
