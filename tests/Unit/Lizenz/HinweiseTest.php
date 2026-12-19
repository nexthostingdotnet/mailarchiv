<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.4.0 – erzeugt aus pakete/lizenz/tests/HinweiseTest.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Tests\Unit\Lizenz;

use OCA\MailArchiv\Controller\HinweisController;
use OCA\MailArchiv\Lizenz\Aufraeumen;
use OCA\MailArchiv\Lizenz\FunktionenQuelle;
use OCA\MailArchiv\Lizenz\Hinweise;
use OCA\MailArchiv\Lizenz\HinweisQuelle;
use OCA\MailArchiv\Lizenz\Meldungen;
use OCA\MailArchiv\Lizenz\Speicher;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Services\IInitialState;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Migration\IOutput;

/**
 * Test- und Bewertungskarte (Beschluss Reichweite 19.12., 1.2–1.6): Bedingungen, Update-Fall und Rechte des Endpunkts.
 * Schwellen der Attrappe: Testkarte ab 1, Bewertungskarte ab 5 Zeilen.
 */
class HinweiseTest extends LizenzTestCase {
	private const T = Hinweise::TAG;
	private bool $admin = true;
	private int $nutzung = 10;

	private function quelleHinweise(): HinweisQuelle {
		return new class implements HinweisQuelle {
			public function nutzungsTabellen(): array {
				return ['tabelle'];
			}
			public function schwelleTest(): int {
				return 1;
			}
			public function schwelleBewertung(): int {
				return 5;
			}
			public function imTestWerte(): array {
				return ['gb' => 5];
			}
		};
	}

	private function hinweise(): Hinweise {
		$nutzer = $this->createMock(IUser::class);
		$nutzer->method('getUID')->willReturn('anna');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($nutzer);
		$gruppen = $this->createMock(IGroupManager::class);
		$gruppen->method('isAdmin')->willReturnCallback(fn (string $uid): bool => $uid === 'anna' && $this->admin);
		$zaehler = fn (): int => $this->nutzung;
		// nutzung() zählt in der App per COUNT(*); hier fest vorgegeben
		return new class($this->speicher(), $this->uhr(), $this->quelle(), null, $session, $gruppen, $this->quelleHinweise(), $zaehler) extends Hinweise {
			/** @param \Closure(): int $zaehler */
			public function __construct(
				Speicher $s,
				ITimeFactory $z,
				FunktionenQuelle $f,
				?IDBConnection $db,
				IUserSession $session,
				IGroupManager $g,
				HinweisQuelle $q,
				private \Closure $zaehler,
			) {
				parent::__construct($s, $z, $f, $db, $session, $g, $q);
			}
			public function nutzung(): int {
				return ($this->zaehler)();
			}
		};
	}

	/** Startdatum setzen (erster Aufruf der Startansicht) und $tage Tage später stehen. */
	private function seitTagen(int $tage): Hinweise {
		$h = $this->hinweise();
		$h->seitSichern(self::START);
		$this->jetzt = self::START + $tage * self::T;
		return $h;
	}

	public function testStartdatumWirdEinmalGesetztUndBleibt(): void {
		$h = $this->hinweise();
		$this->assertSame(self::START, $h->seitSichern(self::START));
		$this->assertSame(self::START, $h->seitSichern(self::START + 99 * self::T));
		$this->assertSame(self::START, $this->speicher()->hinweiseSeit());
	}

	public function testTag2KeineKarteTag3Testkarte(): void {
		$h = $this->seitTagen(2);
		$this->jetzt += self::T - 1;
		$this->assertNull($h->entscheiden($this->jetzt, 10), 'Tag 2 (fast 3 Tage): keine Karte');
		$this->jetzt += 1;
		$this->assertSame('test', $h->entscheiden($this->jetzt, 10), 'Tag 3: Testkarte');
	}

	public function testOhneNutzungKeineKarte(): void {
		$h = $this->seitTagen(30);
		$this->assertNull($h->entscheiden($this->jetzt, 0));
		$this->assertSame('test', $h->entscheiden($this->jetzt, 1));
	}

	public function testKeineTestkarteMitSchluesselOderGenutztemTest(): void {
		$h = $this->seitTagen(5);
		$this->ablage[Speicher::SCHLUESSEL] = [$this->kaufSchluessel(), true];
		$this->assertNull($h->entscheiden($this->jetzt, 10));
		unset($this->ablage[Speicher::SCHLUESSEL]);
		$this->ablage[Speicher::TEST_GENUTZT] = [self::START - 400 * self::T, false];
		$this->assertNull($h->entscheiden($this->jetzt, 10), 'auch nach Ablauf der 7-Tage-Frist von testGenutzt()');
		unset($this->ablage[Speicher::TEST_GENUTZT]);
		$this->ablage[Speicher::TEST_FORTSETZEN_BIS] = [$this->jetzt + self::T, false];
		$this->assertNull($h->entscheiden($this->jetzt, 10), 'pausierter Test');
	}

	public function testSpaeterBeiDerTestkarte14TageDannNie(): void {
		$this->nutzung = 2; // unter der Bewertungsschwelle: nur die Testkarte ist im Spiel
		$h = $this->seitTagen(3);
		$this->assertSame('test', $h->fuerStartansicht()['karte']);
		$h->melden('test', 'spaeter');
		$this->jetzt += 14 * self::T - 1;
		$this->assertNull($h->entscheiden($this->jetzt, 2), '13 Tage danach: noch nicht');
		$this->jetzt += 1;
		$this->assertSame('test', $h->entscheiden($this->jetzt, 10), '14 Tage danach wieder');
		$this->assertSame('test', $h->fuerStartansicht()['karte'], 'zeigen ändert die Frist nicht');
		$this->assertSame('test', $h->fuerStartansicht()['karte'], 'auch beim nächsten Aufruf');
		$h->melden('test', 'spaeter');
		$this->jetzt += 400 * self::T;
		$this->assertNotSame('test', $h->entscheiden($this->jetzt, 10), 'nach dem zweiten „Später“ nie mehr');
	}

	public function testNieUndGeklicktBeendenDieKarte(): void {
		foreach (['nie', 'geklickt'] as $aktion) {
			$this->ablage = [];
			$h = $this->seitTagen(3);
			$h->melden('test', $aktion);
			$this->assertTrue($this->speicher()->hinweis('test')['ende']);
			$this->jetzt += 400 * self::T;
			$this->assertNotSame('test', $h->entscheiden($this->jetzt, 10), $aktion);
		}
	}

	public function testBewertungErstAbTag14UndAbSchwelle(): void {
		$this->ablage[Speicher::TEST_GENUTZT] = [self::START, false];
		$h = $this->seitTagen(13);
		$this->assertNull($h->entscheiden($this->jetzt, 10));
		$this->jetzt += self::T;
		$this->assertNull($h->entscheiden($this->jetzt, 4), 'unter der Schwelle');
		$this->assertSame('bewertung', $h->entscheiden($this->jetzt, 5));
	}

	public function testHoechstensEineKarteUndSiebenTageAbstand(): void {
		$h = $this->seitTagen(20);
		$this->assertSame('test', $h->fuerStartansicht()['karte'], 'beide fällig: nur die Testkarte');
		$h->melden('test', 'nie');
		$this->assertNull($h->entscheiden($this->jetzt, 10), 'Testkarte heute gezeigt: keine Bewertungskarte');
		$this->jetzt += 7 * self::T - 1;
		$this->assertNull($h->entscheiden($this->jetzt, 10));
		$this->jetzt += 1;
		$this->assertSame('bewertung', $h->entscheiden($this->jetzt, 10), '7 Tage nach dem letzten Zeigen');
	}

	public function testSpaeterBeiDerBewertung60TageDannNie(): void {
		$this->ablage[Speicher::TEST_GENUTZT] = [self::START, false];
		$h = $this->seitTagen(14);
		$this->assertSame('bewertung', $h->fuerStartansicht()['karte']);
		$h->melden('bewertung', 'spaeter');
		$this->jetzt += 60 * self::T - 1;
		$this->assertNull($h->entscheiden($this->jetzt, 10));
		$this->jetzt += 1;
		$this->assertSame('bewertung', $h->entscheiden($this->jetzt, 10));
		$h->melden('bewertung', 'spaeter');
		$this->jetzt += 400 * self::T;
		$this->assertNull($h->entscheiden($this->jetzt, 10));
	}

	public function testHinweiseAusBlendetAllesAus(): void {
		$h = $this->seitTagen(30);
		$h->schalten(false);
		$this->assertSame('aus', $this->ablage[Speicher::HINWEISE][0]);
		$this->assertNull($h->entscheiden($this->jetzt, 100));
		$this->assertNull($h->fuerStartansicht()['karte']);
		// per occ gesetzt (Wert „aus“): ebenso
		$h->schalten(true);
		$this->ablage[Speicher::HINWEISE] = ['aus', false];
		$this->assertNull($h->entscheiden($this->jetzt, 100));
	}

	public function testNichtAdminSiehtNieEineKarte(): void {
		$this->admin = false;
		$h = $this->seitTagen(30);
		$s = $h->fuerStartansicht();
		$this->assertNull($s['karte']);
		$this->assertSame([], $s['werte']);
		$this->assertSame(0, $this->speicher()->hinweis('test')['gezeigt'], 'nichts als gezeigt gemerkt');
	}

	public function testInitialStateNurKarteTageUndWerte(): void {
		$h = $this->seitTagen(4);
		$state = $this->createMock(IInitialState::class);
		$state->expects($this->once())->method('provideInitialState')->with('hinweis', ['karte' => 'test', 'tage' => 4, 'werte' => ['n' => 3, 'gb' => 5]]);
		$h->bereitstellen($state);
	}

	/** Update-Fall: Zustand vor und nach einem Versionswechsel gleich; nichts setzt ihn zurück. */
	public function testUpdateUndSchluesselEntfernenAendernNichts(): void {
		$h = $this->seitTagen(3);
		$h->fuerStartansicht();
		$h->melden('test', 'nie');
		$h->melden('bewertung', 'spaeter');
		$vorher = array_intersect_key($this->ablage, array_flip(Speicher::HINWEIS_SCHLUESSEL));
		$this->assertCount(3, $vorher);

		// neue Version: neue Objekte, gleiche appconfig; Schlüssel entfernen löscht nur Speicher::ALLE
		$this->speicher()->allesLoeschen();
		$this->speicher()->testMerkerLoeschen();
		$neu = $this->hinweise();
		$this->assertSame(self::START, $neu->seitSichern($this->jetzt));
		$neu->fuerStartansicht();
		$nachher = array_intersect_key($this->ablage, array_flip(Speicher::HINWEIS_SCHLUESSEL));
		$this->assertSame($vorher, $nachher);
		$this->assertSame([], array_intersect(Speicher::HINWEIS_SCHLUESSEL, Speicher::ALLE));
		$this->assertSame([], array_intersect(Speicher::HINWEIS_SCHLUESSEL, Speicher::TEST_MERKER));
	}

	/** Deaktivieren und wieder Einschalten (Uninstall-Schritt) bringt keine Karte nach „Nicht mehr zeigen“ zurück. */
	public function testAufraeumenLaesstHinweiseStehen(): void {
		$h = $this->seitTagen(3);
		$h->melden('test', 'nie');
		$vorher = array_intersect_key($this->ablage, array_flip(Speicher::HINWEIS_SCHLUESSEL));
		$meldungen = $this->createMock(Meldungen::class);
		(new Aufraeumen($this->speicher(), $this->createMock(IJobList::class), $meldungen, $this->config(), $this->appConfig()))
			->run($this->createMock(IOutput::class));
		$this->assertSame($vorher, array_intersect_key($this->ablage, array_flip(Speicher::HINWEIS_SCHLUESSEL)));
	}

	public function testUnbekannteArtOderAktion(): void {
		$h = $this->hinweise();
		foreach ([['x', 'nie'], ['test', 'loeschen'], ['', '']] as [$art, $aktion]) {
			try {
				$h->melden($art, $aktion);
				$this->fail("$art/$aktion angenommen");
			} catch (\InvalidArgumentException) {
				$this->assertSame([], array_intersect_key($this->ablage, array_flip(Speicher::HINWEIS_SCHLUESSEL)));
			}
		}
	}

	public function testEndpunktVerweigertNichtAdmins(): void {
		$this->admin = false;
		$c = new HinweisController($this->createMock(IRequest::class), $this->hinweise());
		$r = $c->melden('test', 'nie');
		$this->assertSame(403, $r->getStatus());
		$this->assertArrayNotHasKey(Speicher::HINWEIS_TEST, $this->ablage);
		$this->admin = true;
		$this->assertSame(200, $c->melden('test', 'nie')->getStatus());
		$this->assertSame(400, $c->melden('test', 'weg')->getStatus());
	}

	/** Nextcloud selbst: ohne Ausnahme-Attribute nur Admins und nur mit CSRF-Token; keine Delegation für die Karte. */
	public function testEndpunktOhneAusnahmeAttribute(): void {
		$m = new \ReflectionMethod(HinweisController::class, 'melden');
		$this->assertSame('/hinweis/{art}/{aktion}', $m->getAttributes(FrontpageRoute::class)[0]->newInstance()->getUrl());
		$this->assertSame([], $m->getAttributes(AuthorizedAdminSetting::class));
		foreach ((new \ReflectionClass(HinweisController::class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $methode) {
			foreach ($methode->getAttributes() as $a) {
				$kurz = substr(strrchr('\\' . $a->getName(), '\\') ?: '', 1);
				$this->assertNotContains($kurz, ['NoAdminRequired', 'NoCSRFRequired', 'PublicPage', 'SubAdminRequired'], $methode->getName());
			}
		}
	}
}
