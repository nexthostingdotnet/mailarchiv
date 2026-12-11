<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.0.0 – erzeugt aus pakete/lizenz/tests/DiagnoseRoutenTest.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Tests\Unit\Lizenz;

use OCA\MailArchiv\Controller\DiagnoseController;
use OCA\MailArchiv\Lizenz\Gratis;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use PHPUnit\Framework\TestCase;

/**
 * Diagnose und Statistik: NUR echte Nextcloud-Admins (keine Delegation, kein normaler Nutzer, CSRF-Token Pflicht).
 * Einschalten der Statistik verlangt die Passwortbestätigung.
 */
class DiagnoseRoutenTest extends TestCase {
	private const VERBOTEN = ['NoAdminRequired', 'NoCSRFRequired', 'PublicPage', 'AnonRateLimit', 'SubAdminRequired', 'ExAppRequired', 'NoTwoFactorRequired', 'StrictCookiesRequired', 'CORS', 'BruteForceProtection', 'AuthorizedAdminSetting'];

	/** @return array<string, \ReflectionMethod> */
	private function routen(): array {
		$routen = [];
		foreach ((new \ReflectionClass(DiagnoseController::class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $m) {
			foreach ($m->getAttributes(FrontpageRoute::class) as $a) {
				$r = $a->newInstance();
				$routen[$r->getVerb() . ' ' . $r->getUrl()] = $m;
			}
		}
		return $routen;
	}

	public function testGenauDieGeplantenRouten(): void {
		$routen = array_keys($this->routen());
		sort($routen);
		$this->assertSame([
			'GET /diagnose/bericht',
			'GET /diagnose/statistik',
			'GET /diagnose/statistik/beispiel',
			'POST /diagnose/statistik/an',
			'POST /diagnose/statistik/aus',
			'POST /diagnose/statistik/kennung',
		], $routen);
	}

	public function testNurEchteAdminsKeineDelegation(): void {
		$klasse = new \ReflectionClass(DiagnoseController::class);
		$this->assertSame([], $klasse->getAttributes(AuthorizedAdminSetting::class));
		foreach ([$klasse, ...array_values($this->routen())] as $ziel) {
			foreach ($ziel->getAttributes() as $a) {
				$kurz = substr(strrchr('\\' . $a->getName(), '\\') ?: '', 1);
				$this->assertNotContains($kurz, self::VERBOTEN, $ziel->getName() . " hat #[$kurz]");
			}
			$doc = (string)$ziel->getDocComment();
			foreach (self::VERBOTEN as $v) {
				$this->assertStringNotContainsString('@' . $v, $doc, $ziel->getName());
			}
		}
	}

	public function testJedeRouteIstGratis(): void {
		foreach ($this->routen() as $route => $m) {
			$this->assertNotSame([], $m->getAttributes(Gratis::class), $route);
		}
	}

	public function testEinschaltenMitPasswortAusschaltenOhne(): void {
		$r = $this->routen();
		$this->assertNotSame([], $r['POST /diagnose/statistik/an']->getAttributes(PasswordConfirmationRequired::class));
		$this->assertNotSame([], $r['POST /diagnose/statistik/an']->getAttributes(UserRateLimit::class));
		// Ausschalten muss immer und sofort gehen
		$this->assertSame([], $r['POST /diagnose/statistik/aus']->getAttributes(PasswordConfirmationRequired::class));
		$this->assertSame([], $r['POST /diagnose/statistik/aus']->getAttributes(UserRateLimit::class));
		$this->assertNotSame([], $r['GET /diagnose/bericht']->getAttributes(UserRateLimit::class));
	}
}
