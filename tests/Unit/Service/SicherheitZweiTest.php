<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Tests\Unit\Service;

use OCA\MailArchiv\Abholung\ImapFabrik;
use OCA\MailArchiv\Abholung\ImapFehler;
use OCA\MailArchiv\Abholung\Serveradresse;
use OCA\MailArchiv\Anker\AnkerService;
use OCA\MailArchiv\Command\Export;
use OCA\MailArchiv\Export\ExportService;
use OCA\MailArchiv\Lizenz\Anker;
use OCA\MailArchiv\Lizenz\AnkerSchluessel;
use OCA\MailArchiv\Lizenz\Lizenz;
use OCA\MailArchiv\OAuth\OAuthService;
use OCA\MailArchiv\Service\Abgleich;
use OCA\MailArchiv\Service\GeheimnisService;
use OCA\MailArchiv\Service\Konfig;
use OCA\MailArchiv\Service\PlusNoetig;
use OCA\MailArchiv\Service\PostfachService;
use OCA\MailArchiv\Service\ProtokollService;
use OCA\MailArchiv\Service\Verboten;
use OCA\MailArchiv\Service\ZugriffService;
use OCA\MailArchiv\Speicher\AppDataSpeicher;
use OCA\MailArchiv\Speicher\SpeicherFehler;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\IAppData;
use OCP\Files\SimpleFS\ISimpleFile;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\ICertificateManager;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Settings\IManager as SettingsManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Sicherheitsprüfung 2: jeder Test stellt einen Angriff aus dem Bericht nach (Nummer im Testnamen bzw. Kommentar).
 * Was die Datenbank braucht (Abgleich in echt, Frist vor dem Löschen, Listener, Hold zu zweit), prüft zusätzlich
 * tests/Integration/imap-integration.sh im Schritt „sicherheit-2“.
 */
class SicherheitZweiTest extends TestCase {
	private const JETZT = 1_800_000_000;

	// ----- Nr. 7: Zugangsdaten gehen nie an einen neuen Server -----

	/** @param array<string, mixed> $zeile */
	private function postfaecher(array $zeile, bool $plus = false, ?int $plaetze = null, array $weitere = []): PostfachService {
		$lizenz = $this->createMock(Lizenz::class);
		$lizenz->method('hat')->willReturnCallback(fn (string $f): bool => $plus && $f === 'postfaecher');
		$lizenz->method('plaetze')->willReturn($plaetze);
		$db = $this->createMock(IDBConnection::class);
		// Jeder Angriff wird abgewiesen, bevor etwas geschrieben wird
		$db->expects($this->never())->method('getQueryBuilder');
		$konfig = $this->createMock(Konfig::class);
		$konfig->method('erlaubtePorts')->willReturn([143, 993]);
		$konfig->method('oauthHost')->willReturnCallback(fn (string $a): ?string => str_starts_with($a, 'ms_') ? 'outlook.office365.com' : null);
		$zeit = $this->createMock(ITimeFactory::class);
		$zeit->method('getTime')->willReturn(self::JETZT);
		$p = $this->getMockBuilder(PostfachService::class)
			->setConstructorArgs([$db, $lizenz, $this->createMock(GeheimnisService::class), $this->createMock(ProtokollService::class),
				$this->createMock(ZugriffService::class), $konfig, $zeit])
			->onlyMethods(['alleRoh', 'roh'])
			->getMock();
		$alle = array_merge([$zeile], $weitere);
		$p->method('alleRoh')->willReturn($alle);
		$p->method('roh')->willReturnCallback(function (int $id) use ($alle): ?array {
			foreach ($alle as $z) {
				if ($z['id'] === $id) {
					return $z;
				}
			}
			return null;
		});
		return $p;
	}

	/** @return array<string, mixed> */
	private static function imapZeile(int $mails = 0): array {
		return ['id' => 1, 'art' => 'imap', 'zustand' => 'aktiv', 'name' => 'Anna', 'adresse' => 'anna@example.test', 'host' => 'mail.example.test',
			'port' => 993, 'sicherheit' => 'ssl', 'auth_art' => 'passwort', 'benutzer' => 'anna@example.test', 'oauth_id' => null, 'takt_min' => 15,
			'mails' => $mails, 'klasse_id' => null];
	}

	/** @return list<array{array<string, mixed>}> */
	public static function zielAenderungen(): array {
		return [
			'Server' => [['host' => 'mail.angreifer.example']],
			'Port' => [['port' => 143]],
			'Verfahren' => [['sicherheit' => 'starttls']],
			'Benutzer' => [['benutzer' => 'chef@example.test']],
		];
	}

	/**
	 * Nr. 7 (Angriff): Ein delegierter Verwalter ändert per PUT nur den Server. Ohne neues Passwort wird das abgewiesen;
	 * das gespeicherte Passwort ginge sonst beim nächsten Abruf an den Server des Angreifers.
	 *
	 * @param array<string, mixed> $aenderung
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('zielAenderungen')]
	public function testNr7ZielAendernVerlangtNeuesPasswort(array $aenderung): void {
		try {
			$this->postfaecher(self::imapZeile())->aendern(1, $aenderung, 'verwalter');
			$this->fail('Zieländerung ohne Passwort wurde angenommen');
		} catch (\InvalidArgumentException $e) {
			$this->assertSame('passwort_neu', $e->getMessage());
		}
	}

	/** @return ImapFabrik */
	private function fabrik(array $zeile, array $geheimnis): ImapFabrik {
		$p = $this->createMock(PostfachService::class);
		$p->method('roh')->willReturn($zeile);
		$p->method('geheimnis')->willReturn($geheimnis);
		$konfig = $this->createMock(Konfig::class);
		$konfig->method('erlaubtePorts')->willReturn([143, 993]);
		$konfig->method('oauthHost')->willReturnCallback(fn (string $a): ?string => str_starts_with($a, 'ms_') ? 'outlook.office365.com' : null);
		$adresse = $this->createMock(Serveradresse::class);
		// Es wird gar nicht erst verbunden
		$adresse->expects($this->never())->method('pruefen');
		$oauth = $this->createMock(OAuthService::class);
		$oauth->expects($this->never())->method('token');
		return new ImapFabrik($this->createMock(ICertificateManager::class), $p, $oauth, $konfig, $adresse);
	}

	/** Nr. 7 (Angriff mit Datenbankzugriff): Server direkt in der Tabelle umgeschrieben – das Passwort gehört zum alten Ziel. */
	public function testNr7PasswortGehtNichtAnUmgeschriebenenServer(): void {
		$z = self::imapZeile();
		$geheim = ['passwort' => 'geheim', 'ziel' => PostfachService::ziel('mail.example.test', 993, 'ssl', 'anna@example.test')];
		$z['host'] = 'mail.angreifer.example';
		try {
			$this->fabrik($z, $geheim)->fuerPostfach(1);
			$this->fail('Verbindung zum fremden Server');
		} catch (ImapFehler $e) {
			$this->assertSame('kein_passwort', $e->getMessage());
		}
	}

	public function testNr7AltesPasswortOhneZielbindungGehtNichtRaus(): void {
		try {
			$this->fabrik(self::imapZeile(), ['passwort' => 'geheim'])->fuerPostfach(1);
			$this->fail('Passwort ohne Zielbindung verwendet');
		} catch (ImapFehler $e) {
			$this->assertSame('kein_passwort', $e->getMessage());
		}
	}

	/** Nr. 7 (Angriff): Microsoft-App-Token (ganzer Mandant) an einen eigenen Server schicken lassen. */
	public function testNr7OauthTokenNurAnDenAnbieter(): void {
		$z = ['auth_art' => 'ms_app', 'host' => 'imap.angreifer.example', 'oauth_id' => 3] + self::imapZeile();
		try {
			$this->fabrik($z, [])->fuerPostfach(1);
			$this->fail('Token an fremden Server');
		} catch (ImapFehler $e) {
			$this->assertSame('oauth_host', $e->getMessage());
		}
	}

	// ----- Nr. 51: Postfachgrenze -----

	/** Nr. 51 (Angriff „Umhängen“): ein Platz nacheinander für viele Konten, indem der Benutzer getauscht wird. */
	public function testNr51PostfachMitMailsWechseltDasKontoNicht(): void {
		try {
			$this->postfaecher(self::imapZeile(120))->aendern(1, ['benutzer' => 'zweites@example.test', 'adresse' => 'zweites@example.test', 'passwort' => 'neu'], 'verwalter');
			$this->fail('Konto getauscht');
		} catch (\InvalidArgumentException $e) {
			$this->assertSame('identitaet', $e->getMessage());
		}
	}

	/** Nr. 51 (Angriff „Rotieren“): stilllegen und ein anderes Postfach aufnehmen; der Platz bleibt 30 Tage belegt. */
	public function testNr51StilllegenGibtDenPlatzNichtSofortFrei(): void {
		$gerade = ['id' => 2, 'zustand' => 'stillgelegt', 'stillgelegt_am' => self::JETZT - 86400] + self::imapZeile();
		$alt = ['id' => 3, 'zustand' => 'stillgelegt', 'stillgelegt_am' => self::JETZT - 31 * 86400] + self::imapZeile();
		$p = $this->postfaecher(['zustand' => 'stillgelegt', 'stillgelegt_am' => self::JETZT - 40 * 86400] + self::imapZeile(), true, 1, [$gerade, $alt]);
		$this->assertSame(1, $p->genutzt(), 'gerade stillgelegtes Postfach belegt den Platz, alte nicht');
		$this->expectException(PlusNoetig::class);
		$p->zustandSetzen(1, 'aktiv', 'verwalter');
	}

	/** Nr. 51: occ mailarchiv:export --pruefung ohne Plus. */
	public function testNr51PruefungsexportPerOccBrauchtPlus(): void {
		$export = $this->createMock(ExportService::class);
		$export->expects($this->never())->method('export');
		$lizenz = $this->createMock(Lizenz::class);
		$lizenz->method('hat')->willReturn(false);
		$befehl = new Export($export, $lizenz);
		$aus = new BufferedOutput();
		$ziel = sys_get_temp_dir() . '/ma-test-' . bin2hex(random_bytes(4)) . '.zip';
		$this->assertSame(1, $befehl->run(new ArrayInput(['ziel' => $ziel, '--pruefung' => true]), $aus));
		$this->assertFileDoesNotExist($ziel);
	}

	// ----- Nr. 8 und 52: keine Selbstzuweisung, Vier-Augen-Regel mit echtem Admin -----

	private function zugriff(bool $admin, array $gruppen = []): ZugriffService {
		$gm = $this->createMock(IGroupManager::class);
		$gm->method('isAdmin')->willReturnCallback(fn (string $u): bool => $u === 'admin' || ($admin && $u === 'verwalter'));
		$gm->method('isInGroup')->willReturnCallback(fn (string $u, string $g): bool => $u === 'verwalter' && in_array($g, $gruppen, true));
		$gm->method('get')->willReturnCallback(function (string $g): IGroup {
			$grp = $this->createMock(IGroup::class);
			$grp->method('getGID')->willReturn($g);
			return $grp;
		});
		$um = $this->createMock(IUserManager::class);
		$um->method('get')->willReturn($this->createMock(IUser::class));
		return new ZugriffService($this->createMock(IDBConnection::class), $gm, $um, $this->createMock(SettingsManager::class),
			$this->createMock(Konfig::class), $this->createMock(ITimeFactory::class));
	}

	/**
	 * Nr. 8 (Angriff, auch Sicherheit-3): Ein delegierter Verwalter vergibt Lesezugriff – an sich, eine Gruppe, der er
	 * später beitritt, oder ein Zweitkonto. Seit Sicherheit-3 vergeben nur echte Admins Zugriffe (G.10).
	 */
	public function testNr8DelegierterVergibtKeinenZugriff(): void {
		try {
			$this->zugriff(false)->zuweisenErlaubt('verwalter');
			$this->fail('Zuweisung durch delegierten Verwalter angenommen');
		} catch (Verboten $e) {
			$this->assertSame('nur_admin', $e->getMessage());
		}
	}

	public function testNr8EchteAdminsVergebenZugriffe(): void {
		$this->zugriff(true)->zuweisenErlaubt('verwalter');
		$this->zugriff(false)->zuweisenErlaubt('admin');
		$this->addToAssertionCount(1);
	}

	/** Nr. 52 (Angriff „Zweitkonto“): Antrag mit Konto B, Freigabe mit Konto A – beide ohne Admin-Rechte. */
	public function testNr52ZweitkontoGibtSichNichtSelbstFrei(): void {
		try {
			$this->zugriff(false)->zweitePerson('zweitkonto', 'verwalter');
			$this->fail('Freigabe ohne Admin angenommen');
		} catch (Verboten $e) {
			$this->assertSame('admin_noetig', $e->getMessage());
		}
	}

	public function testNr52DieselbePersonGibtNichtFrei(): void {
		$this->expectException(Verboten::class);
		$this->expectExceptionMessage('selbst');
		$this->zugriff(true)->zweitePerson('admin', 'admin');
	}

	public function testNr52ZweiPersonenMitEinemAdminReichen(): void {
		$this->zugriff(false)->zweitePerson('verwalter', 'admin');
		$this->zugriff(false)->zweitePerson('admin', 'verwalter');
		$this->addToAssertionCount(1);
	}

	/** Nr. 52 (Wettlauf): Ein zweiter Lauf findet die halb geschriebene Datei des ersten und darf sie nicht löschen. */
	public function testNr52GleichzeitigesAblegenLoeschtNichtDieDateiDesAnderen(): void {
		$sha = hash('sha256', 'mail');
		$datei = $this->createMock(ISimpleFile::class);
		$datei->method('getSize')->willReturn(2);
		$datei->method('getMTime')->willReturn(time() - 5);
		$datei->method('read')->willReturn(fopen('php://memory', 'rb'));
		$datei->expects($this->never())->method('delete');
		$ordner = $this->createMock(ISimpleFolder::class);
		$ordner->method('fileExists')->willReturn(true);
		$ordner->method('getFile')->willReturn($datei);
		$ordner->expects($this->never())->method('newFile');
		$appData = $this->createMock(IAppData::class);
		$appData->method('getFolder')->willReturn($ordner);
		$strom = fopen('php://memory', 'w+b');
		$this->assertIsResource($strom);
		fwrite($strom, 'mail');
		rewind($strom);
		$this->expectException(SpeicherFehler::class);
		$this->expectExceptionMessage('belegt');
		(new AppDataSpeicher($appData))->schreiben($strom, $sha, 4);
	}

	// ----- Nr. 9: Abgleich Protokoll ↔ Mail-Tabelle -----

	/** Ein sauberer Bestand: drei Mails angelegt, eine mit Klassenwechsel, eine gelöscht. */
	private static function bestand(): Abgleich {
		$a = new Abgleich(3);
		$a->eintrag('archiviert', str_repeat('a', 64), ['mail' => 1, 'frist_bis' => 100]);
		$a->eintrag('importiert', str_repeat('b', 64), ['mail' => 2, 'frist_bis' => null]);
		$a->eintrag('archiviert', str_repeat('c', 64), ['mail' => 3, 'frist_bis' => 100]);
		$a->eintrag('klasse', str_repeat('a', 64), ['mail' => 1, 'frist_bis' => 200]);
		$a->eintrag('geloescht', str_repeat('c', 64), ['mail' => 3]);
		return $a;
	}

	public function testNr9SaubererBestandIstOk(): void {
		$a = self::bestand();
		$a->zeile(1, str_repeat('a', 64), 200, false);
		$a->zeile(2, str_repeat('b', 64), null, false);
		$a->zeile(3, str_repeat('c', 64), 100, true);
		$r = $a->ergebnis();
		$this->assertTrue($r['ok'], json_encode($r['fehler']) ?: '');
		$this->assertSame([3, 1, 2], [$r['angelegt'], $r['geloescht'], $r['aktiv']]);
	}

	/** Nr. 9 (Angriff): Zeile samt Datei gelöscht. */
	public function testNr9GeloeschteZeileFaelltAuf(): void {
		$a = self::bestand();
		$a->zeile(1, str_repeat('a', 64), 200, false);
		$a->zeile(3, str_repeat('c', 64), 100, true);
		$this->assertSame([['art' => 'zeile_fehlt', 'mail' => 2]], $a->ergebnis()['fehler']);
	}

	/** Nr. 9 (Angriff): eine Mail untergeschoben (Zeile ohne Anlage-Eintrag). */
	public function testNr9UntergeschobeneMailFaelltAuf(): void {
		$a = new Abgleich(5);
		$a->eintrag('archiviert', str_repeat('a', 64), ['mail' => 1, 'frist_bis' => null]);
		$a->zeile(1, str_repeat('a', 64), null, false);
		$a->zeile(5, str_repeat('e', 64), null, false);
		$this->assertSame([['art' => 'ohne_protokoll', 'mail' => 5]], $a->ergebnis()['fehler']);
	}

	/** Nr. 9 (Angriff): frist_bis in die Vergangenheit gesetzt, damit die App selbst löscht. */
	public function testNr9VerkuerzteFristFaelltAuf(): void {
		$a = self::bestand();
		$a->zeile(1, str_repeat('a', 64), 5, false);
		$a->zeile(2, str_repeat('b', 64), null, false);
		$a->zeile(3, str_repeat('c', 64), 100, true);
		$this->assertSame([['art' => 'frist', 'mail' => 1]], $a->ergebnis()['fehler']);
	}

	/** Nr. 9 (Angriff): Mail als gelöscht markiert (Grabstein) ohne Löscheintrag, oder Inhalt gegen andere Datei getauscht. */
	public function testNr9StilleLoeschungUndTauschFallenAuf(): void {
		$a = self::bestand();
		$a->zeile(1, str_repeat('f', 64), 200, false);
		$a->zeile(2, str_repeat('b', 64), null, true);
		$a->zeile(3, str_repeat('c', 64), 100, true);
		$arten = array_column($a->ergebnis()['fehler'], 'art');
		$this->assertContains('pruefsumme', $arten);
		$this->assertContains('geloescht_ohne_protokoll', $arten);
	}

	public function testNr9SpaeterAngelegteMailsZaehlenErstBeimNaechstenLauf(): void {
		$a = new Abgleich(1);
		$a->eintrag('archiviert', str_repeat('a', 64), ['mail' => 1, 'frist_bis' => null]);
		$a->eintrag('archiviert', str_repeat('b', 64), ['mail' => 2, 'frist_bis' => null]);
		$a->zeile(1, str_repeat('a', 64), null, false);
		$this->assertTrue($a->ergebnis()['ok']);
	}

	// ----- Nr. 9: Zeitanker-Beleg gegen die Kette (Signatur selbst: Lizenzpaket, Testvektoren) -----

	private function ankerDienst(?array $pruefung, bool $kidBekannt = true): AnkerService {
		$anker = $this->createMock(Anker::class);
		$anker->method('pruefen')->willReturnCallback(function (array $u, string $kette, string $tag, int $seq, string $kopf) use ($pruefung): ?array {
			$this->assertSame('', $kette, 'Mail-Archiv nutzt die Standardkette');
			return $kopf === str_repeat('1', 64) ? $pruefung : null;
		});
		$schluessel = $this->createMock(AnkerSchluessel::class);
		$schluessel->method('fuer')->willReturn($kidBekannt ? 'schluessel' : null);
		return new AnkerService($anker, $schluessel, $this->createMock(Konfig::class), $this->createMock(\OCP\IAppConfig::class), $this->createMock(ITimeFactory::class));
	}

	private const BELEG = '{"kid":"a1","daten":"x","signatur":"y"}';

	public function testNr9BelegPasstZurUnveraendertenKette(): void {
		$this->assertTrue($this->ankerDienst(['tag' => '2026-12-10'])->belegPasst('nexthosting', self::BELEG, '2026-12-10', 42, str_repeat('1', 64)));
	}

	/** Nr. 9 (Angriff): Kette neu gerechnet und Siegel-Zeile angepasst – der extern signierte Beleg passt nicht mehr. */
	public function testNr9NeuGerechneteKetteFaelltAmBelegAuf(): void {
		$this->assertFalse($this->ankerDienst(['tag' => '2026-12-10'])->belegPasst('nexthosting', self::BELEG, '2026-12-10', 42, str_repeat('2', 64)));
		$this->assertFalse($this->ankerDienst(['tag' => '2026-12-10'])->belegPasst('nexthosting', 'kein json', '2026-12-10', 42, str_repeat('1', 64)));
	}

	/** Nr. 9 (Angriff): Beleg entfernt, damit nichts zu prüfen ist. */
	public function testNr9EntfernterBelegFaelltAuf(): void {
		$d = $this->ankerDienst(null);
		$this->assertFalse($d->belegPasst('nexthosting', null, '2026-12-10', 42, str_repeat('1', 64)));
		$this->assertTrue($d->belegPasst(null, null, '2026-12-10', 42, str_repeat('1', 64)), 'ohne Anker gibt es nichts zu prüfen');
	}

	/** Prüfung Plus-Server, Befund 2: Beleg zu unbekanntem Schlüssel (oder erfundener kid) ist eine Abweichung. */
	public function testNr9UnbekannterSchluesselIstAbweichung(): void {
		$this->assertFalse($this->ankerDienst(null, false)->belegPasst('nexthosting', self::BELEG, '2026-12-10', 42, str_repeat('2', 64)));
	}

	public function testKonfigOauthHostIstFest(): void {
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValue')->willReturn('');
		$k = new Konfig($this->createMock(\OCP\IAppConfig::class), $config);
		$this->assertSame('outlook.office365.com', $k->oauthHost('ms_app'));
		$this->assertSame('imap.gmail.com', $k->oauthHost('google_nutzer'));
		$this->assertNull($k->oauthHost('passwort'));
	}
}
