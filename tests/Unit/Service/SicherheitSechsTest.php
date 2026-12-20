<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Tests\Unit\Service;

use OCA\MailArchiv\Abholung\Abholer;
use OCA\MailArchiv\Abholung\ImapFabrik;
use OCA\MailArchiv\Abholung\ImapVerbindung;
use OCA\MailArchiv\Abholung\Zeitbudget;
use OCA\MailArchiv\Command\ZugangsdatenEntfernen;
use OCA\MailArchiv\Controller\OAuthController;
use OCA\MailArchiv\Index\Indexer;
use OCA\MailArchiv\Mime\HtmlReiniger;
use OCA\MailArchiv\Mime\MailInhalt;
use OCA\MailArchiv\Mime\MimeLeser;
use OCA\MailArchiv\Service\Archivierer;
use OCA\MailArchiv\Service\Konfig;
use OCA\MailArchiv\Service\PostfachService;
use OCA\MailArchiv\Service\ProtokollService;
use OCA\MailArchiv\Speicher\SpeicherVerwaltung;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\ITempManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Sicherheitsprüfung 6: jeder Test stellt einen Befund aus dem Bericht nach (Nummer im Testnamen).
 */
class SicherheitSechsTest extends TestCase {
	private const EINGANG = 1_800_000_000;

	/** @var list<string> */
	private array $tempDateien = [];

	protected function tearDown(): void {
		foreach ($this->tempDateien as $d) {
			@unlink($d);
		}
	}

	// ----- Nr. 126: Zugangsdaten bleiben beim Deaktivieren und im Wartungsmodus -----

	/** Nextcloud führt <uninstall> schon beim Deaktivieren (auch beim Upgrade) aus: dort darf nichts Zugangsdaten löschen. */
	public function testNr126DeaktivierenLaesstZugangsdatenStehen(): void {
		$xml = simplexml_load_file(__DIR__ . '/../../../appinfo/info.xml');
		$this->assertNotFalse($xml);
		$schritte = array_map('strval', $xml->xpath('/info/repair-steps/uninstall/step') ?: []);
		$this->assertSame(['OCA\MailArchiv\Lizenz\Aufraeumen', 'OCA\MailArchiv\Repair\HintergrundJobsEntfernen'], $schritte);
		$this->assertFileDoesNotExist(__DIR__ . '/../../../lib/Repair/ZugangsdatenEntfernen.php');
		$befehle = array_map('strval', $xml->xpath('/info/commands/command') ?: []);
		$this->assertContains(ZugangsdatenEntfernen::class, $befehle);
		$beschreibung = (string)$xml->description;
		$this->assertStringContainsString('occ mailarchiv:zugangsdaten-entfernen --ja-wirklich', $beschreibung);
		$this->assertStringNotContainsString('Removing the app deletes the stored access data', $beschreibung);
	}

	/** Ohne Bestätigung entfernt der Befehl nichts. */
	public function testNr126BefehlNurMitBestaetigung(): void {
		$db = $this->createMock(IDBConnection::class);
		$db->expects($this->never())->method('getQueryBuilder');
		$protokoll = $this->createMock(ProtokollService::class);
		$protokoll->expects($this->never())->method('schreiben');
		$befehl = new ZugangsdatenEntfernen($db, $protokoll);
		$aus = new BufferedOutput();
		$this->assertSame(1, $befehl->run(new ArrayInput([]), $aus));
		$this->assertStringContainsString('--ja-wirklich', $aus->fetch());
	}

	/** Mit Bestätigung: Geheimnisse der Postfächer und Verbindungen auf NULL, Eintrag im Protokoll, Mails unberührt. */
	public function testNr126BefehlEntferntNurZugangsdaten(): void {
		/** @var list<array{string, string}> $gesetzt Tabelle, Spalte */
		$gesetzt = [];
		/** @var list<string> $tabellen */
		$tabellen = [];
		$db = $this->createMock(IDBConnection::class);
		$db->method('tableExists')->willReturn(true);
		$db->method('getQueryBuilder')->willReturnCallback(function () use (&$gesetzt, &$tabellen): IQueryBuilder {
			$qb = $this->createMock(IQueryBuilder::class);
			$tabelle = '';
			$qb->method('update')->willReturnCallback(function (string $t) use ($qb, &$tabelle, &$tabellen): IQueryBuilder {
				$tabelle = $t;
				$tabellen[] = $t;
				return $qb;
			});
			$qb->method('set')->willReturnCallback(function (string $spalte) use ($qb, &$tabelle, &$gesetzt): IQueryBuilder {
				$gesetzt[] = [$tabelle, $spalte];
				return $qb;
			});
			$qb->method('where')->willReturnSelf();
			$qb->method('expr')->willReturn($this->createMock(IExpressionBuilder::class));
			$qb->method('executeStatement')->willReturn(2);
			$qb->expects($this->never())->method('delete');
			return $qb;
		});
		$protokoll = $this->createMock(ProtokollService::class);
		$protokoll->expects($this->once())->method('schreiben')->with('zugangsdaten_entfernt', 'occ', null, ['postfaecher' => 2, 'verbindungen' => 2]);
		$befehl = new ZugangsdatenEntfernen($db, $protokoll);
		$this->assertSame(0, $befehl->run(new ArrayInput(['--ja-wirklich' => true]), new BufferedOutput()));
		$this->assertSame(['ma_postfach', 'ma_oauth'], $tabellen);
		$this->assertSame([
			['ma_postfach', 'geheimnis'],
			['ma_oauth', 'client_geheimnis'], ['ma_oauth', 'dienstkonto'], ['ma_oauth', 'token'], ['ma_oauth', 'token_ablauf'],
		], $gesetzt);
	}

	/** Nach dem Entfernen zeigt die Verwaltung die betroffenen Postfächer; Import-Postfächer brauchen nichts. */
	public function testNr126PostfaecherOhneZugangsdatenWerdenErkannt(): void {
		$p = fn (string $auth, ?string $geheimnis, string $art = 'imap'): array => ['art' => $art, 'auth_art' => $auth, 'geheimnis' => $geheimnis];
		$this->assertTrue(PostfachService::zugangFehltIn($p('passwort', null), null));
		$this->assertFalse(PostfachService::zugangFehltIn($p('passwort', 'verschluesselt'), null));
		$this->assertTrue(PostfachService::zugangFehltIn($p('ms_nutzer', null), ['client_geheimnis' => 'x']));
		$this->assertTrue(PostfachService::zugangFehltIn($p('google_nutzer', null), null));
		$this->assertFalse(PostfachService::zugangFehltIn($p('google_nutzer', 'token'), ['client_geheimnis' => null]));
		$this->assertTrue(PostfachService::zugangFehltIn($p('ms_app', null), ['client_geheimnis' => null, 'dienstkonto' => null]));
		$this->assertFalse(PostfachService::zugangFehltIn($p('ms_app', null), ['client_geheimnis' => 'x', 'dienstkonto' => null]));
		$this->assertTrue(PostfachService::zugangFehltIn($p('ms_app', null), null));
		$this->assertTrue(PostfachService::zugangFehltIn($p('google_dienst', null), ['client_geheimnis' => 'x', 'dienstkonto' => null]));
		$this->assertFalse(PostfachService::zugangFehltIn($p('google_dienst', null), ['client_geheimnis' => null, 'dienstkonto' => 'x']));
		$this->assertFalse(PostfachService::zugangFehltIn($p('passwort', null, 'import'), null));
		$this->assertSame(['kein_passwort', 'anmeldung_noetig', 'zugang_fehlt'], PostfachService::ZUGANG_FEHLER);
	}

	// ----- Nr. 127: Die Prüfsumme entscheidet, nicht der Vorab-Schlüssel -----

	/**
	 * Nr. 127 (Angriff): Zwei Mails mit gleicher Message-ID, gleicher Größe und Eingang in derselben Sekunde, aber anderem
	 * Inhalt. Beide werden geladen und beide archiviert; die Vorab-Abkürzung wird im normalen Lauf gar nicht gefragt.
	 */
	public function testNr127GleicheMessageIdGroesseUndSekundeAndererInhalt(): void {
		$a = "Message-ID: <rechnung@absender.example>\r\nSubject: Rechnung\r\n\r\nBetrag: 100 EUR\r\n";
		$b = "Message-ID: <rechnung@absender.example>\r\nSubject: Rechnung\r\n\r\nBetrag: 999 EUR\r\n";
		$this->assertSame(strlen($a), strlen($b));
		$f = $this->abholung([1 => $a, 2 => $b], 7, 7, alteVorkommen: 0);
		$this->assertSame(['neu' => 2, 'bekannt' => 0, 'uebersprungen' => 0, 'fertig' => true, 'fehler' => null], $f['ergebnis']);
		$this->assertSame([1, 2], $f['geladen']);
		$this->assertSame([hash('sha256', $a), hash('sha256', $b)], $f['archiviert']);
		$this->assertSame(0, $f['abkuerzung'], 'Vorab-Abkürzung im normalen Lauf gefragt');
	}

	/** Gleiche Bytes unter zwei UIDs: beide geladen, die Prüfsumme erkennt die zweite als bekannt (ein Archiveintrag). */
	public function testNr127GleicheBytesWerdenUeberDiePruefsummeErkannt(): void {
		$a = "Message-ID: <x@example>\r\n\r\nText\r\n";
		$f = $this->abholung([1 => $a, 2 => $a], 7, 7, alteVorkommen: 0);
		$this->assertSame(1, $f['ergebnis']['neu']);
		$this->assertSame(1, $f['ergebnis']['bekannt']);
		$this->assertSame([1, 2], $f['geladen']);
		$this->assertSame([hash('sha256', $a)], $f['archiviert']);
	}

	/**
	 * Nr. 127: Neudurchlauf nach UIDVALIDITY-Wechsel. Vorher war nur A im Ordner (ein altes Vorkommen). A wird über den
	 * Vorab-Schlüssel wiedererkannt, B mit demselben Schlüssel verbraucht kein zweites Mal das alte Vorkommen: B wird
	 * geladen und archiviert.
	 */
	public function testNr127NeudurchlaufJeAltemVorkommenHoechstensEinmal(): void {
		$a = "Message-ID: <rechnung@absender.example>\r\n\r\nBetrag: 100 EUR\r\n";
		$b = "Message-ID: <rechnung@absender.example>\r\n\r\nBetrag: 999 EUR\r\n";
		$f = $this->abholung([1 => $a, 2 => $b], 7, 8, alteVorkommen: 1);
		$this->assertTrue($f['gealtert'], 'alte Vorkommen nicht beiseitegelegt');
		$this->assertSame(['neu' => 1, 'bekannt' => 1, 'uebersprungen' => 0, 'fertig' => true, 'fehler' => null], $f['ergebnis']);
		$this->assertSame([2], $f['geladen']);
		$this->assertSame([hash('sha256', $b)], $f['archiviert']);
		$this->assertSame(2, $f['abkuerzung']);
	}

	/**
	 * Abholung eines Ordners „INBOX“ mit Attrappen. Der Archivierer merkt sich Prüfsummen wie die echte Tabelle (gleiche
	 * Prüfsumme = bekannt). $alteVorkommen: so viele Vorkommen aus der Zeit vor dem UIDVALIDITY-Wechsel liegen bereit.
	 *
	 * @param array<int, string> $mails UID => Inhalt
	 * @return array{ergebnis: array<string, mixed>, geladen: list<int>, archiviert: list<string>, abkuerzung: int, gealtert: bool}
	 */
	private function abholung(array $mails, int $uidvalidityAlt, int $uidvalidityNeu, int $alteVorkommen): array {
		$geladen = [];
		$archiviert = [];
		$abkuerzung = 0;
		$gealtert = false;

		$v = $this->createMock(ImapVerbindung::class);
		$v->method('ordner')->willReturn([['pfad' => 'INBOX', 'anzeige' => 'INBOX', 'attribute' => []]]);
		$v->method('oeffnen')->willReturn(['uidvalidity' => $uidvalidityNeu, 'exists' => count($mails)]);
		$v->method('uids')->willReturn(array_keys($mails));
		$v->method('kopfdaten')->willReturnCallback(fn (array $uids): array => array_combine($uids, array_map(
			fn (int $uid): array => ['groesse' => strlen($mails[$uid]), 'eingang' => self::EINGANG, 'msgid' => '<rechnung@absender.example>'], $uids)));
		$v->method('roh')->willReturnCallback(function (int $uid, callable $senke) use ($mails, &$geladen): bool {
			$geladen[] = $uid;
			$senke($mails[$uid]);
			return true;
		});
		$fabrik = $this->createMock(ImapFabrik::class);
		$fabrik->method('fuerPostfach')->willReturn($v);

		$postfaecher = $this->createMock(PostfachService::class);
		$postfaecher->method('sperren')->willReturn(true);
		$postfaecher->method('sperreVerlaengern')->willReturn(true);
		$postfaecher->method('anmeldungErlaubt')->willReturn(true);
		$postfaecher->method('roh')->willReturn(['id' => 3, 'zustand' => 'aktiv', 'art' => 'imap', 'adresse' => 'buchhaltung@firma.example',
			'klasse_id' => null, 'ordner_aus' => null, 'server_loeschen_tage' => null]);
		$postfaecher->method('ordner')->willReturn(['id' => 11, 'uidvalidity' => $uidvalidityAlt, 'letzte_uid' => $uidvalidityAlt === $uidvalidityNeu ? 0 : 2]);

		$bekannteSha = [];
		$alt = $alteVorkommen;
		$archivierer = $this->createMock(Archivierer::class);
		$archivierer->method('vorkommenAltern')->willReturnCallback(function (int $ordnerId) use (&$gealtert): void {
			$this->assertSame(11, $ordnerId);
			$gealtert = true;
		});
		$archivierer->method('hatAlteVorkommen')->willReturnCallback(function () use (&$alt): bool {
			return $alt > 0;
		});
		$archivierer->method('altesVorkommenUebernehmen')->willReturnCallback(function (int $postfachId, int $ordnerId, string $vorab) use (&$alt, &$abkuerzung): bool {
			$this->assertSame([3, 11], [$postfachId, $ordnerId]);
			$this->assertSame(64, strlen($vorab));
			$abkuerzung++;
			if ($alt <= 0) {
				return false;
			}
			$alt--;
			return true;
		});
		$archivierer->method('ablegen')->willReturnCallback(function (string $datei, string $sha, int $groesse) use (&$bekannteSha, &$archiviert): array {
			$this->assertSame($sha, hash('sha256', (string)file_get_contents($datei)));
			$this->assertSame($groesse, (int)filesize($datei));
			if (isset($bekannteSha[$sha])) {
				return ['id' => $bekannteSha[$sha], 'neu' => false, 'ausgeschlossen' => false];
			}
			$bekannteSha[$sha] = count($bekannteSha) + 1;
			$archiviert[] = $sha;
			return ['id' => $bekannteSha[$sha], 'neu' => true, 'ausgeschlossen' => false];
		});

		$konfig = $this->createMock(Konfig::class);
		$konfig->method('maxGroesse')->willReturn(50 * 1024 * 1024);
		$temp = $this->createMock(ITempManager::class);
		$temp->method('getTemporaryFile')->willReturnCallback(function (): string {
			$d = (string)tempnam(sys_get_temp_dir(), 'ma6');
			$this->tempDateien[] = $d;
			return $d;
		});

		$abholer = new Abholer($fabrik, $postfaecher, $archivierer, $this->createMock(ProtokollService::class), $this->createMock(SpeicherVerwaltung::class),
			$konfig, $temp, $this->createMock(ITimeFactory::class), $this->createMock(LoggerInterface::class));
		$ergebnis = $abholer->lauf(3, new Zeitbudget(60), false, 'system');
		return ['ergebnis' => $ergebnis, 'geladen' => $geladen, 'archiviert' => $archiviert, 'abkuerzung' => $abkuerzung, 'gealtert' => $gealtert];
	}

	// ----- Nr. 136: Datum, Betreff und Absender immer aus der Datei -----

	private static function inhalt(string $roh): MailInhalt {
		return MailInhalt::aus(MimeLeser::lesen($roh));
	}

	/**
	 * Nr. 136 (Angriff): Datum einer normalen Mail mit Betreff in der Datenbank verschoben (aus dem Hold-Zeitraum heraus).
	 * Der Index setzt Datum, Betreff und Absender aus der Datei zurück und meldet die Abweichung.
	 */
	public function testNr136DatumUndBetreffKommenAusDerDatei(): void {
		$roh = "From: Anna <anna@firma.example>\r\nTo: ben@firma.example\r\nSubject: Vertrag 2019\r\nDate: Tue, 05 Mar 2019 10:00:00 +0000\r\n\r\nText\r\n";
		$echt = (int)strtotime('2019-03-05 10:00:00 UTC');
		$zeile = ['betreff' => 'Vertrag 2019', 'absender' => 'anna@firma.example', 'datum' => 1_700_000_000, 'eingang' => self::EINGANG,
			'archiviert_am' => self::EINGANG + 5, 'index_stand' => 2, 'journal' => 0];
		$k = Indexer::kopfAusDatei($zeile, self::inhalt($roh));
		$this->assertSame($echt, $k['datum']);
		$this->assertSame('Vertrag 2019', $k['betreff']);
		$this->assertSame('anna@firma.example', $k['absender']);
		$this->assertSame('Anna', $k['absender_name']);
		$this->assertSame('ben@firma.example', $k['empfaenger_kurz']);
		$this->assertTrue(Indexer::kopfAbweichung($zeile, self::inhalt($roh)), 'verschobenes Datum nicht erkannt');
		$this->assertTrue(Indexer::kopfAbweichung(['datum' => $echt, 'betreff' => 'Harmlos'] + $zeile, self::inhalt($roh)), 'geänderter Betreff nicht erkannt');
		$this->assertFalse(Indexer::kopfAbweichung(['datum' => $echt] + $zeile, self::inhalt($roh)));
	}

	/** Ohne lesbaren Date-Kopf: wie beim Archivieren der Server-Eingang, sonst die Archivierungszeit; keine Fehlmeldung. */
	public function testNr136OhneDateKopfGiltDerEingang(): void {
		$roh = "From: anna@firma.example\r\nSubject: Ohne Datum\r\n\r\nText\r\n";
		$zeile = ['betreff' => 'Ohne Datum', 'datum' => 42, 'eingang' => self::EINGANG, 'archiviert_am' => self::EINGANG + 5, 'index_stand' => 2];
		$this->assertSame(self::EINGANG, Indexer::kopfAusDatei($zeile, self::inhalt($roh))['datum']);
		$this->assertSame(self::EINGANG + 5, Indexer::kopfAusDatei(['eingang' => null] + $zeile, self::inhalt($roh))['datum']);
		$this->assertFalse(Indexer::kopfAbweichung($zeile, self::inhalt($roh)));
	}

	// ----- Nr. 151: @import-Filter bis stabil -----

	public function testNr151VerschachteltesImport(): void {
		$b = 0;
		foreach ([
			'@im@import a;port url(https://t.example.test/x.css); p{color:red}',
			'@im@im@import a;port b;port "https://t.example.test/x.css"; p{color:red}',
			'@IM@import a;PORT "https://t.example.test/x.css"; p{color:red}',
			'@font-@font-face{x:y}face{src:local(x)} p{color:red}',
		] as $css) {
			$aus = HtmlReiniger::css($css, $b);
			$this->assertDoesNotMatchRegularExpression('/@import|@font-face/i', $aus, $css);
			$this->assertStringContainsString('p{color:red}', $aus, $css);
		}
		$html = HtmlReiniger::reinigen('<p style="color:red">Hallo</p><style>@im@import a;port "https://t.example.test/x.css";</style>', static fn (string $id): ?string => null)['html'];
		$this->assertStringNotContainsStringIgnoringCase('@import', $html);
	}

	// ----- Nr. 153: OAuth-Start nur per POST mit Requesttoken -----

	public function testNr153OAuthStartIstPostMitRequesttoken(): void {
		$m = new \ReflectionMethod(OAuthController::class, 'start');
		$routen = $m->getAttributes(FrontpageRoute::class);
		$this->assertCount(1, $routen);
		$this->assertSame('POST', $routen[0]->newInstance()->getVerb());
		$this->assertSame([], $m->getAttributes(NoCSRFRequired::class), 'start darf keine CSRF-Ausnahme haben');
		// Die Rückkehr vom Anbieter bleibt GET ohne Token (Schutz über state)
		$r = new \ReflectionMethod(OAuthController::class, 'rueckkehr');
		$this->assertSame('GET', $r->getAttributes(FrontpageRoute::class)[0]->newInstance()->getVerb());
	}
}
