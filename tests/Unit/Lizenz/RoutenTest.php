<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.1.0 – erzeugt aus pakete/lizenz/tests/RoutenTest.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Tests\Unit\Lizenz;

use OCA\MailArchiv\Controller\LizenzController;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\Settings\ISettings;
use PHPUnit\Framework\TestCase;

/**
 * Rechte der Plus-Routen per Reflexion: Jede Route ist nur für Admins und für delegierte Admins der Einstellungsseite der
 * App und verlangt das CSRF-Token (Nextcloud-Vorgabe, solange keine Ausnahme-Attribute gesetzt sind). Schreibende Routen verlangen zusätzlich die Passwortbestätigung.
 * Ergänzt die Integrationstests (403 für normale Nutzer, 412 ohne CSRF-Token) in ops/wsl/lizenz-integration.sh.
 */
class RoutenTest extends TestCase {
	/** Attribute und Annotationen, die eine Prüfung abschalten würden – keines davon darf vorkommen. */
	private const VERBOTEN = ['NoAdminRequired', 'NoCSRFRequired', 'PublicPage', 'AnonRateLimit', 'SubAdminRequired', 'ExAppRequired', 'NoTwoFactorRequired', 'StrictCookiesRequired', 'CORS', 'BruteForceProtection'];

	/** Die Einstellungsseite der App; nur wer sie verwalten darf (Admin oder dafür delegiert), kommt an die Plus-Routen. */
	private function einstellungen(): string {
		return 'OCA\\' . explode('\\', LizenzController::class)[1] . '\\Settings\\AdminSettings';
	}

	/**
	 * Delegierte Admins (Strang C): Jede Route trägt genau ein #[AuthorizedAdminSetting] mit der Einstellungsseite der
	 * App – keine andere Klasse, keine Annotation mit mehreren Klassen, nicht an der Klasse. Lesen und Schreiben haben
	 * dieselbe Berechtigung: Wer die App-Einstellungen verwalten darf, darf den Schlüssel setzen und entfernen.
	 */
	public function testDelegationNurUeberDieEinstellungsseiteDerApp(): void {
		foreach ($this->routen() as $route => $m) {
			$attribute = $m->getAttributes(AuthorizedAdminSetting::class);
			$this->assertCount(1, $attribute, "$route braucht genau ein #[AuthorizedAdminSetting]");
			$this->assertSame($this->einstellungen(), $attribute[0]->newInstance()->getSettings(), $route);
			$this->assertStringNotContainsString('@AuthorizedAdminSetting', (string)$m->getDocComment(), $route);
		}
		$this->assertSame([], (new \ReflectionClass(LizenzController::class))->getAttributes(AuthorizedAdminSetting::class));
	}

	/** In der App-Kopie muss es die Einstellungsseite wirklich geben (sonst liefe die Delegation ins Leere). */
	public function testEinstellungsseiteGibtEsInDerApp(): void {
		$klasse = $this->einstellungen();
		if (!is_dir(__DIR__ . '/../../../lib/Settings')) {
			$this->assertTrue(true, 'Paketquelle: die Einstellungsseite gehört der App');
			return;
		}
		$this->assertTrue(class_exists($klasse), "$klasse fehlt");
		$this->assertTrue(is_subclass_of($klasse, ISettings::class), "$klasse ist keine Einstellungsseite");
	}

	/** @return array<string, \ReflectionMethod> url+verb => Methode */
	private function routen(): array {
		$routen = [];
		foreach ((new \ReflectionClass(LizenzController::class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $m) {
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
		$this->assertSame(
			['DELETE /lizenz/schluessel', 'GET /lizenz', 'POST /lizenz/inhalte', 'POST /lizenz/pruefen', 'POST /lizenz/schluessel', 'POST /lizenz/test', 'POST /lizenz/umzug'],
			$routen,
		);
	}

	public function testKeineRouteSchaltetRechteOderCsrfAb(): void {
		foreach ($this->routen() as $route => $m) {
			foreach ($m->getAttributes() as $a) {
				$kurz = substr(strrchr('\\' . $a->getName(), '\\') ?: '', 1);
				$this->assertNotContains($kurz, self::VERBOTEN, "$route hat #[$kurz]");
			}
			$doc = (string)$m->getDocComment();
			foreach (self::VERBOTEN as $v) {
				$this->assertStringNotContainsString('@' . $v, $doc, "$route hat die Annotation @$v");
			}
		}
		$klasse = new \ReflectionClass(LizenzController::class);
		foreach ($klasse->getAttributes() as $a) {
			$kurz = substr(strrchr('\\' . $a->getName(), '\\') ?: '', 1);
			$this->assertNotContains($kurz, self::VERBOTEN, "Klasse hat #[$kurz]");
		}
	}

	public function testSchreibendeRoutenVerlangenPasswortUndHabenDrossel(): void {
		foreach ($this->routen() as $route => $m) {
			$passwort = $m->getAttributes(PasswordConfirmationRequired::class) !== [];
			$drossel = $m->getAttributes(UserRateLimit::class) !== [];
			match ($route) {
				'GET /lizenz' => $this->assertFalse($passwort, $route),
				// Jetzt prüfen ändert nur den Stand vom Server, kein Schlüssel – ohne Passwort, aber 1/Minute
				'POST /lizenz/pruefen' => $this->assertTrue(!$passwort && $drossel, $route),
				// Inhalte holen ebenso: nur Pakete vom Server, kein Schlüssel – ohne Passwort, 2/Minute
				'POST /lizenz/inhalte' => $this->assertTrue(!$passwort && $drossel, $route),
				'DELETE /lizenz/schluessel' => $this->assertTrue($passwort, $route),
				default => $this->assertTrue($passwort && $drossel, $route),
			};
		}
	}

	public function testSchluesselParameterIstSensibel(): void {
		$p = (new \ReflectionMethod(LizenzController::class, 'schluesselSetzen'))->getParameters()[0];
		$this->assertSame('schluessel', $p->getName());
		$this->assertNotSame([], $p->getAttributes(\SensitiveParameter::class));
	}
}
