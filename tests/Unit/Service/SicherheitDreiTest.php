<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Tests\Unit\Service;

use OCA\MailArchiv\Controller\VerwaltungController;
use OCA\MailArchiv\Datei\DateiKonfig;
use OCA\MailArchiv\Listener\KontoGeloeschtListener;
use OCA\MailArchiv\Lizenz\Lizenz;
use OCA\MailArchiv\Notification\Melder;
use OCA\MailArchiv\Service\Abgleich;
use OCA\MailArchiv\Service\GeheimnisService;
use OCA\MailArchiv\Service\HaltService;
use OCA\MailArchiv\Service\Konfig;
use OCA\MailArchiv\Service\PostfachService;
use OCA\MailArchiv\Service\ProtokollService;
use OCA\MailArchiv\Service\Umfang;
use OCA\MailArchiv\Service\ZugriffService;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Group\Events\GroupDeletedEvent;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IGroup;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use PHPUnit\Framework\TestCase;

/**
 * Sicherheitsprüfung 3: jeder Test stellt einen Angriff aus dem Bericht nach (Nummer im Testnamen).
 * Was die Datenbank braucht (ganze Kette täglich, Nachfolger-Prüfung beim Löschen, Übernahme des Altbestands,
 * Index-Wiederholung, abgebrochene Löschung, Hold über Eingang), prüft tests/Integration/imap-integration.sh im
 * Schritt „sicherheit-3“. Nr. 8 (nur echte Admins vergeben Zugriffe) steht in SicherheitZweiTest.
 */
class SicherheitDreiTest extends TestCase {
	private static function sha(string $z): string {
		return str_repeat($z, 64);
	}

	// ----- Nr. 78: Abgleich in Fenstern, wenig Speicher -----

	/** Nr. 78 (Angriff „Speicher sprengen“): viele Mails – ein Fenster belegt nur 41 Byte je ID, ein zu großes wird abgelehnt. */
	public function testNr78FensterBrauchtWenigSpeicher(): void {
		$vorher = memory_get_usage();
		$a = new Abgleich(500_000);
		$this->assertLessThan(25 * 1024 * 1024, memory_get_usage() - $vorher);
		$this->assertTrue($a->ergebnis()['ok']);
		$this->expectException(\InvalidArgumentException::class);
		new Abgleich(Abgleich::MAX_FENSTER + 10, 1);
	}

	public function testNr78FensterSiehtNurSeineIds(): void {
		$a = new Abgleich(20, 11);
		$a->eintrag('archiviert', self::sha('a'), ['mail' => 5, 'frist_bis' => null]);
		$a->eintrag('archiviert', self::sha('b'), ['mail' => 12, 'frist_bis' => 7]);
		$a->zeile(5, self::sha('x'), null, false);
		$a->zeile(12, self::sha('b'), 7, false);
		$r = $a->ergebnis();
		$this->assertTrue($r['ok'], json_encode($r['fehler']) ?: '');
		$this->assertSame([1, 1], [$r['angelegt'], $r['aktiv']]);
	}

	/** Nr. 78: dieselben Angriffe wie in Sicherheit-2 fallen auch im gepackten Fenster auf. */
	public function testNr78AngriffeImFensterFallenAuf(): void {
		$a = new Abgleich(1_000_010, 1_000_001);
		$a->eintrag('archiviert', self::sha('a'), ['mail' => 1_000_001, 'frist_bis' => 100]);
		$a->eintrag('archiviert', self::sha('b'), ['mail' => 1_000_002, 'frist_bis' => 100]);
		$a->eintrag('archiviert', self::sha('c'), ['mail' => 1_000_003, 'frist_bis' => 100]);
		$a->zeile(1_000_001, self::sha('a'), 5, false);
		$a->zeile(1_000_002, self::sha('f'), 100, false);
		$a->zeile(1_000_009, self::sha('e'), null, false);
		$arten = array_column($a->ergebnis()['fehler'], 'art');
		sort($arten);
		$this->assertSame(['frist', 'ohne_protokoll', 'pruefsumme', 'zeile_fehlt'], $arten);
	}

	// ----- Nr. 76: Altbestand -----

	/** Nr. 76: Altbestand mit älterem Klassenwechsel und älterer Löschung passt nach der Übernahme. */
	public function testNr76UebernommenerBestandIstSauber(): void {
		$a = new Abgleich(3);
		$a->eintrag('klasse', self::sha('a'), ['mail' => 1, 'frist_bis' => 50]);
		$a->eintrag('geloescht', self::sha('c'), ['mail' => 3]);
		$a->eintrag('bestand_uebernommen', self::sha('a'), ['mail' => 1, 'frist_bis' => 90, 'geloescht' => false]);
		$a->eintrag('bestand_uebernommen', self::sha('b'), ['mail' => 2, 'frist_bis' => null, 'geloescht' => true]);
		$a->eintrag('bestand_uebernommen', self::sha('c'), ['mail' => 3, 'frist_bis' => null, 'geloescht' => true]);
		$a->zeile(1, self::sha('a'), 90, false);
		$a->zeile(2, self::sha('b'), null, true);
		$a->zeile(3, self::sha('c'), null, true);
		$r = $a->ergebnis();
		$this->assertTrue($r['ok'], json_encode($r['fehler']) ?: '');
		$this->assertSame([3, 2, 1], [$r['angelegt'], $r['geloescht'], $r['aktiv']]);
	}

	/** Nr. 76 (Angriff): Löscheintrag vor einer neuen Anlage einschieben – nur Altbestand darf das. */
	public function testNr76LoeschungVorNeuerAnlageFaelltAuf(): void {
		$a = new Abgleich(2);
		$a->eintrag('geloescht', self::sha('a'), ['mail' => 1]);
		$a->eintrag('archiviert', self::sha('a'), ['mail' => 1, 'frist_bis' => null]);
		$a->eintrag('klasse', self::sha('b'), ['mail' => 2, 'frist_bis' => 5]);
		$a->zeile(1, self::sha('a'), null, false);
		$arten = array_column($a->ergebnis()['fehler'], 'art');
		$this->assertContains('loeschung_ohne_anlage', $arten);
		$this->assertContains('klasse_ohne_anlage', $arten);
	}

	// ----- Nr. 79: Löschung abgebrochen, Suchwörter, Schalter, Meldungen, Drossel -----

	/** Nr. 79: Löscheintrag steht, Grabstein fehlt (Abbruch) – Abweichung, bis nachgeholt oder zurückgenommen wird. */
	public function testNr79AbgebrocheneLoeschung(): void {
		$halb = new Abgleich(1);
		$halb->eintrag('archiviert', self::sha('a'), ['mail' => 1, 'frist_bis' => null]);
		$halb->eintrag('geloescht', self::sha('a'), ['mail' => 1]);
		$halb->zeile(1, self::sha('a'), null, false);
		$this->assertSame([['art' => 'loeschung_nicht_ausgefuehrt', 'mail' => 1]], $halb->ergebnis()['fehler']);

		$zurueck = new Abgleich(1);
		$zurueck->eintrag('archiviert', self::sha('a'), ['mail' => 1, 'frist_bis' => null]);
		$zurueck->eintrag('geloescht', self::sha('a'), ['mail' => 1]);
		$zurueck->eintrag('loeschung_abgebrochen', self::sha('a'), ['mail' => 1]);
		$zurueck->zeile(1, self::sha('a'), null, false);
		$this->assertTrue($zurueck->ergebnis()['ok']);

		// Angriff: „abgebrochen“ ohne Löschung eintragen, um eine echte Löschung zu verdecken
		$falsch = new Abgleich(1);
		$falsch->eintrag('archiviert', self::sha('a'), ['mail' => 1, 'frist_bis' => null]);
		$falsch->eintrag('loeschung_abgebrochen', self::sha('a'), ['mail' => 1]);
		$falsch->zeile(1, self::sha('a'), null, false);
		$this->assertContains('abbruch_ohne_loeschung', array_column($falsch->ergebnis()['fehler'], 'art'));
	}

	/** Nr. 79: Suchwörter, Adressen und Filter im Protokoll sehen delegierte Verwalter nicht. */
	public function testNr79SuchwoerterNurFuerEchteAdmins(): void {
		$d = ProtokollService::ohneFilter(['einsicht' => 4, 'filter' => ['q' => 'Kündigung Müller', 'adresse' => 'chef@example.test'], 'offset' => 0]);
		$this->assertSame(['einsicht' => 4, 'filter' => 'verborgen', 'offset' => 0], $d);
		$this->assertStringNotContainsString('Müller', (string)json_encode($d));
	}

	/** Nr. 79 (Angriff): delegierter Verwalter schaltet den Zeitanker ab. */
	public function testNr79ZeitankerIstSchutzeinstellung(): void {
		$this->assertTrue(VerwaltungController::schutzGeaendert(['anker_an' => false], ['anker_an' => true]));
		$this->assertFalse(VerwaltungController::schutzGeaendert(['anker_an' => true], ['anker_an' => true]));
	}

	/** Nr. 79 (Angriff „Meldungsflut“): Zuweisungen werden gedrosselt, und jede neue Meldung ersetzt die vorige. */
	public function testNr79ZuweisungenGedrosseltUndOhneFlut(): void {
		foreach (['zugriffeSetzen', 'kennungenSetzen'] as $m) {
			$a = (new \ReflectionMethod(VerwaltungController::class, $m))->getAttributes(UserRateLimit::class);
			$this->assertCount(1, $a, $m . ' ohne Drossel');
		}
		$nm = $this->createMock(IManager::class);
		$nm->method('createNotification')->willReturnCallback(function (): INotification {
			$n = $this->createMock(INotification::class);
			foreach (['setApp', 'setUser', 'setDateTime', 'setObject', 'setSubject'] as $s) {
				$n->method($s)->willReturnSelf();
			}
			return $n;
		});
		$folge = [];
		$nm->method('markProcessed')->willReturnCallback(function () use (&$folge): void {
			$folge[] = 'weg';
		});
		$nm->method('notify')->willReturnCallback(function () use (&$folge): void {
			$folge[] = 'neu';
		});
		$z = $this->createMock(ZugriffService::class);
		$z->method('verwalter')->willReturn(['admin']);
		(new Melder($nm, $z, $this->createMock(ITimeFactory::class)))->zuweisung(7, 'Anna', 'verwalter', []);
		$this->assertSame(['weg', 'neu'], $folge);
	}

	// ----- Nr. 10: Hold nach Zeitraum -----

	/** Nr. 10 (Angriff): Mail mit gefälschtem Date-Kopf außerhalb des Hold-Zeitraums – der Hold fasst auch Eingang und Archivierung. */
	public function testNr10HoldZeitraumIstWeit(): void {
		$this->assertTrue(HaltService::umfang(['von' => 100, 'bis' => 200])->zeitWeit);
		$this->assertFalse((new Umfang('pruefer', null, [], 100, 200))->zeitWeit, 'Prüfer und Einsicht bleiben beim Mail-Datum');
	}

	// ----- Nr. 22: gelöschte Revisor-Gruppe -----

	/** Nr. 22 (Angriff): Revisor-Gruppe löschen und gleichnamig neu anlegen – die Einstellung ist dann schon leer. */
	public function testNr22GeloeschteRevisorGruppeWirdGeleert(): void {
		$cfg = $this->createMock(IAppConfig::class);
		$cfg->method('getValueString')->willReturn('revision');
		$cfg->expects($this->once())->method('setValueString')->with('mailarchiv', 'revisor_gruppe', '');
		$p = $this->createMock(ProtokollService::class);
		$p->expects($this->once())->method('schreiben')->with('gruppe_entfernt');
		$g = $this->createMock(IGroup::class);
		$g->method('getGID')->willReturn('revision');
		(new KontoGeloeschtListener($this->createMock(ZugriffService::class), $p, $cfg, $this->createMock(DateiKonfig::class)))->handle(new GroupDeletedEvent($g));
	}

	// ----- Nr. 51: anderer Server, gleicher Benutzer -----

	/** Nr. 51 (Angriff „Umhängen“ über den Server): Benutzername bleibt, Server wechselt – das ist ein anderes Konto. */
	public function testNr51ServerwechselIstAnderesKonto(): void {
		$lizenz = $this->createMock(Lizenz::class);
		$db = $this->createMock(IDBConnection::class);
		$db->expects($this->never())->method('getQueryBuilder');
		$konfig = $this->createMock(Konfig::class);
		$konfig->method('erlaubtePorts')->willReturn([143, 993]);
		$p = $this->getMockBuilder(PostfachService::class)
			->setConstructorArgs([$db, $lizenz, $this->createMock(GeheimnisService::class), $this->createMock(ProtokollService::class),
				$this->createMock(ZugriffService::class), $konfig, $this->createMock(ITimeFactory::class)])
			->onlyMethods(['alleRoh', 'roh'])
			->getMock();
		$zeile = ['id' => 1, 'art' => 'imap', 'zustand' => 'aktiv', 'name' => 'Anna', 'adresse' => 'anna@example.test', 'host' => 'mail.example.test',
			'port' => 993, 'sicherheit' => 'ssl', 'auth_art' => 'passwort', 'benutzer' => 'anna@example.test', 'oauth_id' => null, 'takt_min' => 15,
			'mails' => 120, 'klasse_id' => null];
		$p->method('alleRoh')->willReturn([$zeile]);
		$p->method('roh')->willReturn($zeile);
		$this->expectExceptionMessage('identitaet');
		$p->aendern(1, ['host' => 'mail.andere-firma.example', 'passwort' => 'neu'], 'verwalter');
	}
}
