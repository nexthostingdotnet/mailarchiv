<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Tests\Unit\Controller;

use OCA\MailArchiv\Controller\ArchivApiController;
use OCA\MailArchiv\Controller\DateiController;
use OCA\MailArchiv\Controller\DateiVerwaltungController;
use OCA\MailArchiv\Controller\DownloadController;
use OCA\MailArchiv\Controller\VerwaltungController;
use OCA\MailArchiv\Controller\VerwaltungDownloadController;
use OCA\MailArchiv\Lizenz\Lizenz;
use OCA\MailArchiv\Lizenz\Plus;
use OCA\MailArchiv\Lizenz\PlusMiddleware;
use OCA\MailArchiv\Lizenz\PlusNoetig as LizenzPlusNoetig;
use OCA\MailArchiv\Service\Konfig;
use OCA\MailArchiv\Service\PlusNoetig;
use OCA\MailArchiv\Service\PostfachService;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\OCSController;
use OCP\IAppConfig;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Jede Plus-Route ohne Plus → 403 {fehler: plus_noetig, funktion}, und zwar BEVOR ein Dienst etwas tut
 * (alle Dienst-Attrappen verbieten jeden Aufruf). Dazu: Paket voll → 403 paket_voll.
 * Die Prüfung sitzt im Controller (ohnePlus) bzw. im Dienst (PlusNoetig); beides wird hier abgedeckt.
 */
class PlusRoutenTest extends TestCase {
	/** Dienst-Attrappen nach Klasse – für Tests, die einen Dienst doch antworten lassen. */
	private array $attrappen = [];

	/** Lizenz ohne jede Plus-Funktion (bzw. nur mit den genannten). */
	private function lizenz(array $an = []): Lizenz&MockObject {
		$l = $this->createMock(Lizenz::class);
		$l->method('hat')->willReturnCallback(fn (string $f): bool => in_array($f, $an, true));
		$l->method('verlange')->willReturnCallback(function (string $f) use ($an): void {
			if (!in_array($f, $an, true)) {
				throw new LizenzPlusNoetig($f);
			}
		});
		return $l;
	}

	/**
	 * Controller mit Attrappen für alle Abhängigkeiten. Dienste dürfen nicht aufgerufen werden, außer sie stehen
	 * in $erlaubt (dann liegen sie in $this->attrappen zum Konfigurieren).
	 *
	 * @template T of object
	 * @param class-string<T> $klasse
	 * @param list<class-string> $erlaubt
	 * @return T
	 */
	private function controller(string $klasse, Lizenz $lizenz, array $erlaubt = []): object {
		$frei = [IRequest::class, IUserSession::class, IAppConfig::class, IURLGenerator::class, Konfig::class, \OCP\IGroupManager::class];
		$args = [];
		$ctor = (new \ReflectionClass($klasse))->getConstructor();
		$this->assertNotNull($ctor);
		foreach ($ctor->getParameters() as $p) {
			$typ = $p->getType();
			$this->assertInstanceOf(\ReflectionNamedType::class, $typ);
			$name = $typ->getName();
			if ($name === Lizenz::class) {
				$args[] = $lizenz;
				continue;
			}
			/** @var class-string $name */
			$m = $this->createMock($name);
			if (!in_array($name, $frei, true) && !in_array($name, $erlaubt, true)) {
				$m->expects($this->never())->method($this->anything());
			}
			$this->attrappen[$name] = $m;
			$args[] = $m;
		}
		return new $klasse(...$args);
	}

	private function assertPlusNoetig(DataResponse|JSONResponse $r, string $funktion, string $route): void {
		$this->assertSame(403, $r->getStatus(), $route);
		$this->assertSame(['fehler' => 'plus_noetig', 'funktion' => $funktion], $r->getData(), $route);
	}

	/** @return array<string, array{string, string, array<array-key, mixed>, string}> Methode, Argumente, Funktion */
	public static function verwaltungsRouten(): array {
		return [
			'POST postfaecher (Journal)' => ['postfachAnlegen', [['art' => 'journal']], 'journal'],
			'POST postfaecher (Import)' => ['postfachAnlegen', [['art' => 'import', 'name' => 'Alt']], 'postfaecher'],
			'POST postfaecher (Google-Dienstkonto)' => ['postfachAnlegen', [['art' => 'imap', 'auth_art' => 'google_dienst']], 'google_dienstkonto'],
			'POST postfaecher (Google-Anmeldung)' => ['postfachAnlegen', [['art' => 'imap', 'auth_art' => 'google_nutzer']], 'konto_anmeldung'],
			'POST postfaecher (Microsoft-Anmeldung)' => ['postfachAnlegen', [['art' => 'imap', 'auth_art' => 'ms_nutzer']], 'konto_anmeldung'],
			'POST postfaecher (Microsoft-App-Zugang)' => ['postfachAnlegen', [['art' => 'journal', 'auth_art' => 'ms_app']], 'journal'],
			'POST postfaecher (Microsoft-App-Zugang, IMAP)' => ['postfachAnlegen', [['art' => 'imap', 'auth_art' => 'ms_app']], 'konto_anmeldung'],
			'POST postfaecher/mehrere' => ['postfaecherMehrere', ["a@example.test;nutzer\n"], 'postfaecher'],
			'POST oauth (Google-Dienstkonto)' => ['oauthSpeichern', [['anbieter' => 'google', 'dienstkonto' => '{}']], 'google_dienstkonto'],
			'PUT kennungen' => ['kennungenSetzen', [[['adresse' => 'a@example.test', 'nutzer' => 'x']]], 'journal'],
			'POST klassen/vorschlag' => ['klassenVorschlag', [], 'fristen'],
			'POST klassen' => ['klasseSpeichern', ['Verträge', 120], 'fristen'],
			'PUT regeln' => ['regelnSetzen', [[['feld' => 'absender', 'wert' => 'x', 'aktion' => 'ignorieren']]], 'fristen'],
			'POST halt' => ['haltAnlegen', ['Fall 1', 'Rechtsstreit', ['adressen' => ['a@example.test']]], 'halt'],
			'POST pruefer' => ['prueferAnlegen', ['Prüfung 2027', 30, []], 'pruefer'],
			'POST pruefer (mit Export)' => ['prueferAnlegen', ['Prüfung 2027', 30, [], true], 'pruefer'],
			'PUT pruefer/{id}/ausnahmen' => ['prueferAusnahmen', [1, [5]], 'pruefer'],
			'POST einsicht/{id} freigeben' => ['einsichtEntscheiden', [1, true], 'revision'],
			'PUT einstellungen (Zeitanker an)' => ['einstellungen', [['anker_an' => true]], 'anker'],
			'PUT zeitstempel (an)' => ['zeitstempelSetzen', [['an' => true]], 'zeitstempel'],
			'PUT zeitstempel (eigene Stelle)' => ['zeitstempelSetzen', [['an' => false, 'eigen' => true, 'url' => 'https://tsa.example.com/']], 'zeitstempel'],
		];
	}

	/** @dataProvider verwaltungsRouten */
	#[\PHPUnit\Framework\Attributes\DataProvider('verwaltungsRouten')]
	public function testVerwaltungOhnePlus(string $methode, array $args, string $funktion): void {
		$c = $this->controller(VerwaltungController::class, $this->lizenz());
		$this->assertPlusNoetig($c->$methode(...$args), $funktion, $methode);
	}

	public function testPrueferMitExportBrauchtAuchPruefexport(): void {
		$c = $this->controller(VerwaltungController::class, $this->lizenz(['pruefer']));
		$this->assertPlusNoetig($c->prueferAnlegen('Prüfung', 30, [], true), 'pruefexport', 'prueferAnlegen');
	}

	/** @return array<string, array{string, array<array-key, mixed>, string}> */
	public static function archivRouten(): array {
		return [
			'POST mails/{id}/loeschantrag' => ['loeschantrag', [1, 'Grund'], 'fristen'],
			'POST suchen' => ['sucheSpeichern', ['Rechnungen', ['q' => 'rechnung']], 'anhang_volltext'],
			'POST einsicht' => ['einsichtBeantragen', ['Verdacht', ['adressen' => ['a@example.test']], 7], 'revision'],
		];
	}

	/** @dataProvider archivRouten */
	#[\PHPUnit\Framework\Attributes\DataProvider('archivRouten')]
	public function testArchivOhnePlus(string $methode, array $args, string $funktion): void {
		$c = $this->controller(ArchivApiController::class, $this->lizenz());
		$this->assertPlusNoetig($c->$methode(...$args), $funktion, $methode);
	}

	public function testPruefexportOhnePlus(): void {
		$c = $this->controller(DownloadController::class, $this->lizenz());
		$r = $c->export('{}', true);
		$this->assertInstanceOf(JSONResponse::class, $r);
		$this->assertPlusNoetig($r, 'pruefexport', 'POST /export pruefung');
	}

	/** Protokollauszug verrät Zugriffe von Revision und Prüfern: normale Nutzer bekommen ihn nicht, auch nicht mit Plus */
	public function testPruefexportNurFuerVerwalter(): void {
		$c = $this->controller(DownloadController::class, $this->lizenz(['pruefexport']), [\OCA\MailArchiv\Service\ZugriffService::class]);
		/** @var \OCA\MailArchiv\Service\ZugriffService&MockObject $z */
		$z = $this->attrappen[\OCA\MailArchiv\Service\ZugriffService::class];
		$z->method('nutzerUmfang')->willReturn(new \OCA\MailArchiv\Service\Umfang('ben', [1]));
		$z->method('istVerwalter')->willReturn(false);
		$r = $c->export('{}', true);
		$this->assertInstanceOf(JSONResponse::class, $r);
		$this->assertSame(403, $r->getStatus());
		$this->assertSame(['fehler' => 'nur_verwalter'], $r->getData());
	}

	public function testVorlageOhnePlus(): void {
		$c = $this->controller(VerwaltungDownloadController::class, $this->lizenz());
		$r = $c->vorlage('verfahrensdoku');
		$this->assertInstanceOf(JSONResponse::class, $r);
		$this->assertPlusNoetig($r, 'vorlagen', 'POST /verwaltung/vorlage');
	}

	/**
	 * Über die registrierte PlusMiddleware: jede mit #[Plus('…')] markierte Route wird ohne Funktion abgewiesen,
	 * bevor der Controller läuft – auch Routen, die nur über die API erreichbar sind.
	 */
	public function testMiddlewareSperrtJedePlusRoute(): void {
		$geprueft = 0;
		foreach ([VerwaltungController::class, ArchivApiController::class, DownloadController::class, VerwaltungDownloadController::class,
			DateiController::class, DateiVerwaltungController::class] as $klasse) {
			$c = $this->controller($klasse, $this->lizenz());
			$mw = new PlusMiddleware($this->lizenz(), $this->createMock(IRequest::class));
			foreach ((new \ReflectionClass($klasse))->getMethods(\ReflectionMethod::IS_PUBLIC) as $m) {
				$a = $m->getAttributes(Plus::class);
				if ($a === []) {
					continue;
				}
				$funktion = $a[0]->newInstance()->funktion;
				try {
					$mw->beforeController($c, $m->getName());
					$this->fail($m->getName() . ' ohne Plus durchgelassen');
				} catch (LizenzPlusNoetig $e) {
					$this->assertSame($funktion, $e->funktion, $m->getName());
					// Antwortform: OCS-Routen baut das Paket über buildResponse (OC-Klassen fehlen hier; geprüft im
					// Pakettest und in imap-integration.sh gegen die echte Instanz), sonst JSONResponse 403
					if (!$c instanceof OCSController) {
						$r = $mw->afterException($c, $m->getName(), $e);
						$this->assertInstanceOf(JSONResponse::class, $r);
						$this->assertPlusNoetig($r, $funktion, $m->getName());
					}
				}
				// mit der Funktion lässt die Middleware durch
				(new PlusMiddleware($this->lizenz([$funktion]), $this->createMock(IRequest::class)))->beforeController($c, $m->getName());
				$geprueft++;
			}
		}
		$this->assertSame(15, $geprueft);
	}

	/** Dateiarchiv: Hochladen, Verankern und Einlesen ohne Zusatzbaustein → 403, bevor ein Dienst etwas tut */
	public function testDateiarchivOhnePlus(): void {
		$c = $this->controller(DateiController::class, $this->lizenz());
		$this->assertPlusNoetig($c->hochladen(), 'dateiarchiv', 'hochladen');
		$v = $this->controller(DateiVerwaltungController::class, $this->lizenz());
		$this->assertPlusNoetig($v->verankern(), 'dateiarchiv', 'verankern');
		$this->assertPlusNoetig($v->einlesen(0), 'dateiarchiv', 'einlesen');
	}

	/** Zeitanker ausschalten und andere Einstellungen gehen ohne Plus (Plus aus sperrt nur Neues). */
	public function testZeitankerAusschaltenGehtOhnePlus(): void {
		$c = $this->controller(VerwaltungController::class, $this->lizenz(), [\OCA\MailArchiv\Service\ZugriffService::class, \OCA\MailArchiv\Service\ProtokollService::class]);
		$r = $c->einstellungen(['anker_an' => false]);
		$this->assertNotSame(403, $r->getStatus());
	}

	/** Der Zeitanker ist ab Werk an und die Seite schickt immer alle Felder: ohne Plus muss sich der Rest speichern lassen. */
	public function testAndereEinstellungenGehenOhnePlusTrotzZeitankerAn(): void {
		$c = $this->controller(VerwaltungController::class, $this->lizenz(), [\OCA\MailArchiv\Service\ZugriffService::class, \OCA\MailArchiv\Service\ProtokollService::class]);
		/** @var \OCP\IGroupManager&MockObject $g */
		$g = $this->attrappen[\OCP\IGroupManager::class];
		$g->method('isAdmin')->willReturn(true);
		/** @var Konfig&MockObject $k */
		$k = $this->attrappen[Konfig::class];
		$k->method('ankerAn')->willReturn(true);
		$k->method('alle')->willReturn(['anker_an' => true]);
		$k->expects($this->once())->method('setzen');
		$this->assertSame(200, $c->einstellungen(['anker_an' => true, 'max_groesse_mb' => 100])->getStatus());
	}

	/** Prüfung im Dienst (z. B. Frist-Klasse beim Ändern, Postfach anlegen über dem Paket) wird zu 403 plus_noetig. */
	public function testPlusNoetigAusDemDienst(): void {
		$c = $this->controller(VerwaltungController::class, $this->lizenz(), [PostfachService::class]);
		/** @var PostfachService&MockObject $p */
		$p = $this->attrappen[PostfachService::class];
		$p->method('roh')->willReturn(['id' => 1]);
		$p->method('aendern')->willThrowException(new PlusNoetig('fristen'));
		$this->assertPlusNoetig($c->postfachAendern(1, ['klasse_id' => 3]), 'fristen', 'postfachAendern');
	}

	/** Paket voll: Plus ist an, aber alle Plätze sind belegt → 403 paket_voll (nicht plus_noetig). */
	public function testPaketVollWirdAbgewiesen(): void {
		$c = $this->controller(VerwaltungController::class, $this->lizenz(['postfaecher']), [PostfachService::class]);
		/** @var PostfachService&MockObject $p */
		$p = $this->attrappen[PostfachService::class];
		$p->method('anlegen')->willThrowException(new PlusNoetig('postfaecher'));
		$r = $c->postfachAnlegen(['art' => 'imap', 'name' => 'Neu']);
		$this->assertSame(403, $r->getStatus());
		$this->assertSame(['fehler' => 'paket_voll', 'funktion' => 'postfaecher'], $r->getData());
	}

	/** Ohne Plus und das eine freie Postfach belegt → plus_noetig (Hinweis auf Plus statt „Paket voll“). */
	public function testGratisPlatzBelegtIstPlusNoetig(): void {
		$c = $this->controller(VerwaltungController::class, $this->lizenz(), [PostfachService::class]);
		/** @var PostfachService&MockObject $p */
		$p = $this->attrappen[PostfachService::class];
		$p->method('anlegen')->willThrowException(new PlusNoetig('postfaecher'));
		$this->assertPlusNoetig($c->postfachAnlegen(['art' => 'imap', 'name' => 'Neu']), 'postfaecher', 'postfachAnlegen');
	}

	/** Sammelanlage bricht beim vollen Paket ab und meldet es. */
	public function testSammelanlageStopptBeiVollemPaket(): void {
		$c = $this->controller(VerwaltungController::class, $this->lizenz(['postfaecher']), [PostfachService::class, \OCA\MailArchiv\Service\ZugriffService::class]);
		/** @var PostfachService&MockObject $p */
		$p = $this->attrappen[PostfachService::class];
		$p->expects($this->once())->method('anlegen')->willThrowException(new PlusNoetig('postfaecher'));
		$r = $c->postfaecherMehrere("a@example.test;nutzer1\nb@example.test;nutzer2\n", ['host' => 'imap.example.test']);
		$this->assertSame(['angelegt' => [], 'fehler' => [['zeile' => 1, 'fehler' => 'paket_voll']]], $r->getData());
	}
}
