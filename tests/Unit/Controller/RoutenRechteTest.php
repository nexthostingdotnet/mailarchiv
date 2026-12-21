<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Tests\Unit\Controller;

use OCA\MailArchiv\Controller\ArchivApiController;
use OCA\MailArchiv\Controller\DateiController;
use OCA\MailArchiv\Controller\DateiVerwaltungController;
use OCA\MailArchiv\Controller\DownloadController;
use OCA\MailArchiv\Controller\OAuthController;
use OCA\MailArchiv\Controller\PrueferController;
use OCA\MailArchiv\Controller\SeiteController;
use OCA\MailArchiv\Controller\VerwaltungController;
use OCA\MailArchiv\Controller\VerwaltungDownloadController;
use OCA\MailArchiv\Settings\AdminSettings;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use PHPUnit\Framework\TestCase;

/**
 * Rechte jeder Route per Reflexion (die Lizenz-Routen prüft tests/Unit/Lizenz/RoutenTest.php):
 * - Verwaltung nur für Admins und delegierte Verwalter (AuthorizedAdminSetting auf AdminSettings), nie NoAdminRequired.
 * - Archiv für angemeldete Nutzer (NoAdminRequired); welche Mails sie sehen, entscheidet ZugriffService.
 * - Öffentlich (PublicPage) nur der Prüferzugang, dort überall Drossel; Anmeldung mit Brute-Force-Schutz.
 * - CSRF-Ausnahmen nur für lesende GET-Routen. Schreibende Verwaltungsaktionen mit Tragweite verlangen das Passwort.
 * Eine neue Route ohne Eintrag hier lässt den Test scheitern – so wird jede Route bewusst eingeordnet.
 */
class RoutenRechteTest extends TestCase {
	private const ROLLEN = [
		VerwaltungController::class => 'verwaltung',
		VerwaltungDownloadController::class => 'verwaltung',
		DateiVerwaltungController::class => 'verwaltung',
		DateiController::class => 'nutzer',
		OAuthController::class => 'verwaltung',
		ArchivApiController::class => 'nutzer',
		DownloadController::class => 'nutzer',
		SeiteController::class => 'nutzer',
		PrueferController::class => 'oeffentlich',
	];

	/** Diese Aktionen ändern Löschung, Zugänge oder Geheimnisse – nur nach erneuter Passworteingabe. */
	private const PASSWORT = [
		'VerwaltungController::oauthSpeichern', 'VerwaltungController::oauthLoeschen', 'VerwaltungController::loeschen',
		'VerwaltungController::loeschantragEntscheiden', 'VerwaltungController::haltAufheben', 'VerwaltungController::haltAufhebungEntscheiden',
		'VerwaltungController::prueferAnlegen', 'VerwaltungController::einsichtEntscheiden',
		// Zeitstempelstelle und ihre Wurzel bestimmen, wem die Prüfung vertraut
		'VerwaltungController::zeitstempelSetzen',
		'DateiVerwaltungController::loeschentscheid',
		'DateiVerwaltungController::speichern',
	];

	/**
	 * Erlaubte CSRF-Ausnahmen: nur GET (Downloads per Link, Seiten, Rückkehr vom OAuth-Anbieter mit state-Prüfung).
	 * Der OAuth-Start ist seit Sicherheit-6 Nr. 153 ein POST mit Requesttoken.
	 */
	private const OHNE_CSRF = [
		'DownloadController::original', 'DownloadController::anhang', 'SeiteController::index',
		'OAuthController::rueckkehr',
		'PrueferController::seite', 'PrueferController::liste', 'PrueferController::mail',
		'PrueferController::original', 'PrueferController::anhang',
		'DateiController::original', 'PrueferController::dateien', 'PrueferController::datei', 'PrueferController::dateiOriginal',
	];

	/** @return list<array{string, \ReflectionMethod, string}> Name, Methode, Verb */
	private function routen(): array {
		$liste = [];
		foreach (array_keys(self::ROLLEN) as $klasse) {
			foreach ((new \ReflectionClass($klasse))->getMethods(\ReflectionMethod::IS_PUBLIC) as $m) {
				foreach ([...$m->getAttributes(ApiRoute::class), ...$m->getAttributes(FrontpageRoute::class)] as $a) {
					$r = $a->newInstance();
					$liste[] = [substr(strrchr($klasse, '\\') ?: '', 1) . '::' . $m->getName(), $m, $r->getVerb()];
				}
			}
		}
		return $liste;
	}

	/** @return list<string> Kurznamen der Attribute */
	private static function attribute(\ReflectionMethod|\ReflectionClass $r): array {
		return array_map(static fn (\ReflectionAttribute $a): string => substr(strrchr('\\' . $a->getName(), '\\') ?: '', 1), $r->getAttributes());
	}

	public function testAlleControllerSindEingeordnet(): void {
		foreach (glob(__DIR__ . '/../../../lib/Controller/*Controller.php') ?: [] as $datei) {
			$klasse = 'OCA\\MailArchiv\\Controller\\' . basename($datei, '.php');
			// aus dem Lizenzpaket, eigene Rechte-Tests dort (RoutenTest, DiagnoseRoutenTest, HinweiseTest)
			if (in_array($klasse, ['OCA\\MailArchiv\\Controller\\LizenzController', 'OCA\\MailArchiv\\Controller\\DiagnoseController', 'OCA\\MailArchiv\\Controller\\HinweisController'], true)) {
				continue;
			}
			$this->assertArrayHasKey($klasse, self::ROLLEN, "$klasse ist keiner Rolle zugeordnet");
		}
		$this->assertGreaterThan(50, count($this->routen()));
	}

	public function testKlassenHabenKeineRechteAttribute(): void {
		foreach (array_keys(self::ROLLEN) as $klasse) {
			$this->assertSame([], self::attribute(new \ReflectionClass($klasse)), $klasse);
		}
	}

	public function testRollen(): void {
		foreach ($this->routen() as [$name, $m, $verb]) {
			$a = self::attribute($m);
			$rolle = self::ROLLEN[$m->class];
			$this->assertNotContains('SubAdminRequired', $a, $name);
			$this->assertNotContains('CORS', $a, $name);
			$this->assertNotContains('ExAppRequired', $a, $name);
			$this->assertNotContains('NoTwoFactorRequired', $a, $name);
			foreach (['@NoAdminRequired', '@PublicPage', '@NoCSRFRequired', '@AdminRequired'] as $annotation) {
				$this->assertStringNotContainsString($annotation, (string)$m->getDocComment(), "$name nutzt Annotationen statt Attributen");
			}
			switch ($rolle) {
				case 'verwaltung':
					$this->assertContains('AuthorizedAdminSetting', $a, $name);
					$this->assertNotContains('NoAdminRequired', $a, $name);
					$this->assertNotContains('PublicPage', $a, $name);
					$einstellung = $m->getAttributes(AuthorizedAdminSetting::class)[0]->newInstance();
					$this->assertSame(AdminSettings::class, $einstellung->getSettings(), $name);
					break;
				case 'nutzer':
					$this->assertContains('NoAdminRequired', $a, $name);
					$this->assertNotContains('PublicPage', $a, $name);
					break;
				case 'oeffentlich':
					$this->assertContains('PublicPage', $a, $name);
					$this->assertContains('AnonRateLimit', $a, "$name ohne Drossel");
					break;
			}
			if (in_array('NoCSRFRequired', $a, true)) {
				$this->assertSame('GET', $verb, "$name: CSRF-Ausnahme nur für GET");
				$this->assertContains($name, self::OHNE_CSRF, "$name: neue CSRF-Ausnahme");
			}
		}
	}

	public function testPasswortBestaetigung(): void {
		$gefunden = [];
		foreach ($this->routen() as [$name, $m]) {
			if (in_array('PasswordConfirmationRequired', self::attribute($m), true)) {
				$gefunden[] = $name;
			}
		}
		sort($gefunden);
		$soll = self::PASSWORT;
		sort($soll);
		$this->assertSame($soll, $gefunden);
	}

	public function testPrueferAnmeldungMitBruteForceSchutz(): void {
		foreach (['seite', 'anmelden'] as $methode) {
			$a = self::attribute(new \ReflectionMethod(PrueferController::class, $methode));
			$this->assertContains('BruteForceProtection', $a, $methode);
		}
	}

	/** Teure oder folgenreiche Aktionen sind gedrosselt. */
	public function testDrosselAufTeurenAktionen(): void {
		$soll = [
			'VerwaltungController::postfachAnlegen', 'VerwaltungController::postfaecherMehrere', 'VerwaltungController::postfachAbholen',
			'VerwaltungController::postfachTesten', 'VerwaltungController::loeschen', 'VerwaltungController::prueferAnlegen',
			'VerwaltungController::importStarten', 'VerwaltungController::integritaetPruefen', 'VerwaltungController::siegelJetzt',
			'VerwaltungDownloadController::vorlage', 'VerwaltungDownloadController::protokollCsv',
			'ArchivApiController::pruefsumme', 'ArchivApiController::loeschantrag', 'ArchivApiController::einsichtBeantragen',
			'DownloadController::export', 'OAuthController::start', 'OAuthController::rueckkehr',
			'DateiController::hochladen', 'DateiController::export', 'DateiController::pruefsumme',
			'DateiVerwaltungController::verankern', 'DateiVerwaltungController::pruefen', 'DateiVerwaltungController::einlesen',
		];
		$routen = [];
		foreach ($this->routen() as [$name, $m]) {
			$routen[$name] = self::attribute($m);
		}
		foreach ($soll as $name) {
			$this->assertArrayHasKey($name, $routen);
			$this->assertContains('UserRateLimit', $routen[$name], "$name ohne Drossel");
		}
	}

	/** Passwörter und Geheimnisse landen nie in Stacktraces/Logs. */
	public function testGeheimeParameterSindSensibel(): void {
		foreach ([
			[VerwaltungController::class, 'postfachTesten', 'passwort'],
			[VerwaltungController::class, 'oauthSpeichern', 'verbindung'],
			[VerwaltungController::class, 'postfaecherMehrere', 'csv'],
			[VerwaltungController::class, 'postfachAnlegen', 'postfach'],
			[VerwaltungController::class, 'postfachAendern', 'postfach'],
			[PrueferController::class, 'anmelden', 'passwort'],
		] as [$klasse, $methode, $parameter]) {
			$p = array_values(array_filter((new \ReflectionMethod($klasse, $methode))->getParameters(), static fn (\ReflectionParameter $p): bool => $p->getName() === $parameter));
			$this->assertCount(1, $p, "$methode/$parameter");
			$this->assertNotSame([], $p[0]->getAttributes(\SensitiveParameter::class), "$methode/$parameter ist nicht #[\\SensitiveParameter]");
		}
	}
}
