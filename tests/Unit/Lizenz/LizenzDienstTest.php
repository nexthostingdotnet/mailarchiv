<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.4.0 – erzeugt aus pakete/lizenz/tests/LizenzDienstTest.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Tests\Unit\Lizenz;

use OCA\MailArchiv\Controller\LizenzController;
use OCA\MailArchiv\Lizenz\Instanz;
use OCA\MailArchiv\Lizenz\LizenzFehler;
use OCA\MailArchiv\Lizenz\Paket;
use OCA\MailArchiv\Lizenz\Schluessel;
use OCA\MailArchiv\Lizenz\Sodium;
use OCA\MailArchiv\Lizenz\Speicher;
use OCA\MailArchiv\Lizenz\Zustand;

class LizenzDienstTest extends LizenzTestCase {
	private function fehlerVon(callable $f): LizenzFehler {
		try {
			$f();
		} catch (LizenzFehler $e) {
			return $e;
		}
		$this->fail('LizenzFehler erwartet');
	}

	/** @return array<string, mixed> Abbild des gespeicherten Lizenzstands (ohne Zeitstempel der Versuche) */
	private function stand(): array {
		$a = $this->ablage;
		// lizenz_gesendet merkt jeden Versuch (Sicherheit-3, Befund 59) – wie die Versuchszeit kein Lizenzstand
		unset($a[Speicher::LETZTER_VERSUCH], $a[Speicher::LETZTER_FEHLER], $a[Speicher::LETZTE_SOFORT], $a[Speicher::GESENDET]);
		return $a;
	}

	public function testSchluesselSetzenSendetGenauDieVereinbartenFelder(): void {
		[$dienst] = $this->dienst();
		$k = $this->kaufSchluessel();
		$a = $dienst->schluesselSetzen(strtolower(str_replace('-', ' ', $k)));
		$this->assertTrue($a->gueltig);
		$this->assertCount(1, $this->aufrufe);
		$this->assertSame('pruefen', $this->aufrufe[0]['endpunkt']);
		$f = $this->aufrufe[0]['felder'];
		$this->assertSame(['v', 'schluessel', 'kennung', 'instanz', 'adresse', 'app', 'app_version', 'nc_version', 'nonce'], array_keys($f));
		$this->assertSame($k, $f['schluessel'], 'normalisiert gesendet');
		$this->assertSame(Instanz::berechnen('ocabc123def4', 'https://cloud.example.com', [])->instanz, $f['instanz']);
		$this->assertSame('35.0.3', $f['nc_version']);
		$this->assertSame('0.1.0', $f['app_version']);
		$this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{22}$/', (string)$f['nonce']);
		$this->assertSame($k, $this->ablage[Speicher::SCHLUESSEL][0]);
		$this->assertSame(self::START, $this->ablage[Speicher::LETZTER_ERFOLG][0]);
		$this->assertKeinSchluesselImLog($k);
		$this->assertStringContainsString(Schluessel::fingerabdruck($k), $this->log->alles());
	}

	public function testGesendeteWerteFuerDieAnzeige(): void {
		[$dienst] = $this->dienst();
		$w = $dienst->gesendeteWerte();
		$this->assertSame('lizenz.nexthosting.net', $w['ziel']);
		$this->assertSame(Paket::APP_ID, $w['app']);
		$this->assertArrayNotHasKey('schluessel', $w);
	}

	public function testFalscheEingabenGehenNieZumServer(): void {
		[$dienst] = $this->dienst();
		$k = $this->kaufSchluessel();
		$falsch = substr($k, 0, -1) . ($k[-1] === 'A' ? 'B' : 'A');
		$this->assertSame('format', $this->fehlerVon(fn () => $dienst->schluesselSetzen('hallo'))->grund);
		$this->assertSame('pruefzeichen', $this->fehlerVon(fn () => $dienst->schluesselSetzen($falsch))->grund);
		$this->assertSame(0, count($this->aufrufe));
		$this->assertSame([], $this->ablage);
	}

	public function testSchluesselEinerAnderenAppWirdAbgelehnt(): void {
		[$dienst] = $this->dienst();
		$fremd = Paket::APP_ID === 'meldestelle' ? Schluessel::erzeugen('E') : Schluessel::erzeugen('M');
		$e = $this->fehlerVon(fn () => $dienst->schluesselSetzen($fremd));
		$this->assertSame('falsche_app', $e->grund);
		$this->assertSame(0, count($this->aufrufe));
	}

	public function testOhneSchluesselNieEinAufruf(): void {
		[$dienst, $lizenz] = $this->dienst();
		$this->assertSame(Zustand::Keine, $lizenz->zustand());
		$this->assertFalse($lizenz->hat('f1'));
		$this->assertSame('kein_schluessel', $this->fehlerVon(fn () => $dienst->pruefen())->grund);
		$this->assertSame('kein_schluessel', $this->fehlerVon(fn () => $dienst->pruefen(true))->grund);
		$this->assertSame('kein_schluessel', $this->fehlerVon(fn () => $dienst->umziehen())->grund);
		// Hintergrundjob über viele Tage
		for ($t = 0; $t < 40; $t++) {
			$this->jetzt = self::START + $t * 6 * 3600;
			$this->assertFalse($dienst->faellig());
			$this->assertNull($dienst->imHintergrund());
		}
		$dienst->entfernen();
		$this->assertSame(0, count($this->aufrufe), 'ohne Schlüssel darf der Client nie aufgerufen werden');
	}

	/** @return array<string, array{0: string}> */
	public static function stoerungen(): array {
		return ['timeout' => ['netz'], '500' => ['server_5xx'], '429' => ['server_429'], 'kaputte Antwort' => ['server_antwort']];
	}

	/** @dataProvider stoerungen */
	public function testFehlschlagAendertDenStandNicht(string $grund): void {
		[$dienst] = $this->dienst();
		$dienst->schluesselSetzen($this->kaufSchluessel());
		$vorher = $this->stand();
		$this->jetzt += 3 * 86400;
		$this->serverWirft($grund);
		[$dienst, $lizenz] = $this->dienst();
		$this->assertSame($grund, $this->fehlerVon(fn () => $dienst->pruefen())->grund);
		$this->assertSame($vorher, $this->stand());
		$this->assertSame($grund, $this->ablage[Speicher::LETZTER_FEHLER][0]);
		$this->assertSame($this->jetzt, $this->ablage[Speicher::LETZTER_VERSUCH][0]);
		$this->assertSame(Zustand::Kulanz, $lizenz->zustand(), 'Plus bleibt in der Kulanz an');
	}

	/** @return array<string, array{0: \Closure(LizenzTestCase): void, 1: string}> */
	public static function falscheAntworten(): array {
		return [
			'falsche Signatur' => [static function (LizenzTestCase $t): void {
				$t->antwortAenderung = [];
				$t->falscheSignatur = true;
			}, 'signatur'],
			'fremde Instanz' => [static function (LizenzTestCase $t): void {
				$t->antwortAenderung = ['instanz' => Instanz::berechnen('x', 'https://x.example', [])->instanz];
			}, 'instanz'],
			'fremde Kennung (Sicherheit-2, Befund 1)' => [static function (LizenzTestCase $t): void {
				$t->antwortAenderung = ['kennung' => Instanz::berechnen('x', 'https://cloud.example.com', [])->kennung];
			}, 'kennung'],
			'fremde Adresse' => [static function (LizenzTestCase $t): void {
				$t->antwortAenderung = ['adresse' => 'x.example'];
			}, 'adresse'],
			'fremde App' => [static function (LizenzTestCase $t): void {
				$t->antwortAenderung = ['app' => 'andere_app'];
			}, 'app'],
			'alte Antwort' => [static function (LizenzTestCase $t): void {
				$t->antwortAenderung = ['ausgestellt' => self::zeit(self::START - 3600)];
			}, 'veraltet'],
		];
	}

	/** @dataProvider falscheAntworten */
	public function testFalscheAntwortAendertDenStandNicht(\Closure $stoeren, string $detail): void {
		[$dienst] = $this->dienst();
		$k = $this->kaufSchluessel();
		$dienst->schluesselSetzen($k);
		$vorher = $this->stand();
		$this->jetzt += 3600;
		$stoeren($this);
		[$dienst, $lizenz] = $this->dienst();
		$e = $this->fehlerVon(fn () => $dienst->pruefen());
		$this->assertSame($detail, $e->grund === 'antwort_ungueltig' ? $e->detail : $e->grund);
		$this->assertSame($vorher, $this->stand());
		$this->assertSame(Zustand::Aktiv, $lizenz->zustand());
		$this->assertKeinSchluesselImLog($k);
		$this->assertStringContainsString('Lizenzprüfung ohne Ergebnis', $this->log->alles());
	}

	public function testErfolgErsetztDenStand(): void {
		[$dienst] = $this->dienst();
		$dienst->schluesselSetzen($this->kaufSchluessel());
		$alt = $this->ablage[Speicher::UMSCHLAG][0];
		$this->jetzt += 86400;
		$this->antwortAenderung = ['stufe' => 's2', 'plaetze' => 0];
		[$dienst, $lizenz] = $this->dienst();
		$dienst->pruefen();
		$this->assertNotSame($alt, $this->ablage[Speicher::UMSCHLAG][0]);
		$this->assertSame('s2', $lizenz->stufe());
		$this->assertSame(0, $lizenz->plaetze());
		$this->assertSame($this->jetzt, $this->ablage[Speicher::LETZTER_ERFOLG][0]);
	}

	public function testNeuerSchluesselNurMitGueltigerAntwort(): void {
		[$dienst] = $this->dienst();
		$alt = $this->kaufSchluessel();
		$dienst->schluesselSetzen($alt);
		$this->serverWirft('netz');
		[$dienst] = $this->dienst();
		$this->assertSame('netz', $this->fehlerVon(fn () => $dienst->schluesselSetzen($this->kaufSchluessel()))->grund);
		$this->assertSame($alt, $this->ablage[Speicher::SCHLUESSEL][0], 'alter Schlüssel bleibt');
	}

	public function testAutomatischerUmzugBeiGeaenderterKennung(): void {
		[$dienst] = $this->dienst();
		$dienst->schluesselSetzen($this->kaufSchluessel());
		$alt = $this->ablage[Speicher::INSTANZ][0];
		$this->system['overwrite.cli.url'] = 'https://neu.example.com';
		$this->jetzt += 86400;
		[$dienst, $lizenz] = $this->dienst();
		$dienst->pruefen();
		$letzter = end($this->aufrufe);
		$this->assertSame('umzug', $letzter['endpunkt']);
		$this->assertSame($alt, $letzter['felder']['instanz_alt']);
		$neu = Instanz::berechnen('ocabc123def4', 'https://neu.example.com', [])->instanz;
		$this->assertSame($neu, $letzter['felder']['instanz']);
		$this->assertSame($neu, $this->ablage[Speicher::INSTANZ][0]);
		$this->assertSame(Zustand::Aktiv, $lizenz->zustand());
		// danach wieder normal
		$this->jetzt += 86400;
		[$dienst] = $this->dienst();
		$dienst->pruefen();
		$this->assertSame('pruefen', end($this->aufrufe)['endpunkt']);
	}

	public function testUmzugVonHand(): void {
		[$dienst] = $this->dienst();
		$dienst->schluesselSetzen($this->kaufSchluessel());
		$this->serverLehntAb('instanz_belegt');
		$this->jetzt += 60;
		[$dienst, $lizenz] = $this->dienst();
		$dienst->pruefen();
		$this->assertSame(Zustand::Belegt, $lizenz->zustand());
		$this->server = fn (string $e, array $f): array => $this->standardAntwort($e, $f);
		$this->jetzt += 60;
		[$dienst, $lizenz] = $this->dienst();
		$dienst->umziehen();
		$this->assertSame('umzug', end($this->aufrufe)['endpunkt']);
		$this->assertArrayNotHasKey('instanz_alt', end($this->aufrufe)['felder']);
		$this->assertSame(Zustand::Aktiv, $lizenz->zustand());
	}

	public function testSofortpruefungGedrosselt(): void {
		[$dienst] = $this->dienst();
		$dienst->schluesselSetzen($this->kaufSchluessel());
		$n = count($this->aufrufe);
		$dienst->pruefen(true);
		$this->jetzt += 30;
		$this->assertSame('gedrosselt', $this->fehlerVon(fn () => $dienst->pruefen(true))->grund);
		$this->jetzt += 31;
		$dienst->pruefen(true);
		$this->assertSame($n + 2, count($this->aufrufe));
	}

	public function testHintergrundjobNurWennFaellig(): void {
		[$dienst] = $this->dienst();
		$dienst->schluesselSetzen($this->kaufSchluessel());
		$versatz = $dienst->versatz();
		$this->assertGreaterThanOrEqual(0, $versatz);
		$this->assertLessThanOrEqual(Paket::VERSATZ_MAX, $versatz);
		$n = count($this->aufrufe);
		$this->jetzt = self::START + Paket::PRUEF_ABSTAND + $versatz - 1;
		$this->assertNull($dienst->imHintergrund());
		$this->assertSame($n, count($this->aufrufe));
		$this->jetzt = self::START + Paket::PRUEF_ABSTAND + $versatz;
		$this->assertNotNull($dienst->imHintergrund());
		$this->assertSame($n + 1, count($this->aufrufe));
		// nach einem Fehlschlag beim nächsten Lauf (6 h später) wieder versuchen, ohne Ausnahme
		$this->jetzt += Paket::PRUEF_ABSTAND + Paket::VERSATZ_MAX;
		$this->serverWirft('netz');
		$this->assertNull($dienst->imHintergrund());
		$this->jetzt += 6 * 3600;
		$this->assertTrue($dienst->faellig());
	}

	public function testVersatzHaengtAnDerInstanz(): void {
		$werte = [];
		foreach (['a', 'b', 'c', 'd', 'e', 'f'] as $id) {
			$this->system['instanceid'] = 'oc' . $id;
			[$dienst] = $this->dienst();
			$werte[] = $dienst->versatz();
			$this->assertSame(end($werte), $dienst->versatz(), 'stabil');
		}
		$this->assertGreaterThan(1, count(array_unique($werte)));
	}

	public function testTestStarten(): void {
		[$dienst, $lizenz] = $this->dienst();
		$a = $dienst->testStarten();
		$this->assertSame('test', end($this->aufrufe)['endpunkt']);
		$f = end($this->aufrufe)['felder'];
		$this->assertArrayNotHasKey('schluessel', $f);
		$this->assertArrayHasKey('ort', $f);
		$this->assertNotNull($a->schluessel);
		$this->assertSame($a->schluessel, $this->ablage[Speicher::SCHLUESSEL][0]);
		$this->assertSame(Zustand::Test, $lizenz->zustand());
		$this->assertKeinSchluesselImLog($a->schluessel);
		// zweiter Start, solange ein Schlüssel da ist: lokal abgelehnt
		$this->assertSame('schluessel_vorhanden', $this->fehlerVon(fn () => $dienst->testStarten())->grund);
	}

	public function testTestVerbrauchtSpeichertNichts(): void {
		$this->serverLehntAb('test_verbraucht');
		[$dienst, $lizenz] = $this->dienst();
		$a = $dienst->testStarten();
		$this->assertFalse($a->gueltig);
		$this->assertSame('test_verbraucht', $a->grund);
		$k = array_keys($this->ablage);
		sort($k);
		$this->assertSame([Speicher::GESENDET, Speicher::TEST_GENUTZT], $k, 'nur die gesendete Nonce (Sicherheit-3, Befund 59) und der Test-Merker');
		$this->assertSame(Zustand::Keine, $lizenz->zustand());
	}

	/** Erik 18.12.: Grenze fürs Fortsetzen erreicht → das UI bekommt einen eigenen Grund; ohne Hinweis bleibt es „test_verbraucht“. */
	public function testFortsetzenGrenzeEigenerGrundFuersUi(): void {
		$this->server = function (string $endpunkt, array $felder): array {
			$d = $this->daten($endpunkt, $felder);
			$d['gueltig'] = false;
			$d['grund'] = 'test_verbraucht';
			$d['hinweis'] = 'fortsetzen_max';
			$d['schluessel'] = null;
			$d['schluessel_fp'] = null;
			return $this->umschlag($d);
		};
		[$dienst] = $this->dienst();
		$a = $dienst->testStarten();
		$this->assertSame('test_verbraucht', $a->grund);
		$this->assertSame('test_fortsetzen_max', LizenzController::ablehnung($a));
		$this->assertArrayHasKey(Speicher::TEST_GENUTZT, $this->ablage);

		$this->serverLehntAb('test_verbraucht');
		[$dienst] = $this->dienst();
		$this->assertSame('test_verbraucht', LizenzController::ablehnung($dienst->testStarten()));
	}

	/** Erik 18.12.: laufender Test entfernt → „fortsetzen bis“ gemerkt; neuer Start löscht die Merker. */
	public function testEntfernterTestLaesstSichFortsetzen(): void {
		[$dienst, $lizenz] = $this->dienst();
		$a = $dienst->testStarten();
		$bis = $lizenz->gueltigBis();
		$this->assertNotNull($bis);
		$dienst->entfernen();
		$this->assertSame('freigeben', end($this->aufrufe)['endpunkt']);
		$this->assertSame([Speicher::TEST_FORTSETZEN_BIS], array_keys($this->ablage));
		$this->assertSame($bis, $this->ablage[Speicher::TEST_FORTSETZEN_BIS][0]);
		[$dienst, $lizenz] = $this->dienst();
		$dienst->testStarten();
		$this->assertSame(Zustand::Test, $lizenz->zustand());
		$this->assertArrayNotHasKey(Speicher::TEST_FORTSETZEN_BIS, $this->ablage);
		$this->assertArrayNotHasKey(Speicher::TEST_GENUTZT, $this->ablage);
		$this->assertKeinSchluesselImLog($a->schluessel);
	}

	/** Freigabe nicht erreicht: Fortsetzen trotzdem (der Server löst die alte Bindung derselben Kennung selbst). */
	public function testEntfernterTestOhneServerTrotzdemFortsetzbar(): void {
		[$dienst] = $this->dienst();
		$dienst->testStarten();
		$this->serverWirft('netz');
		[$dienst] = $this->dienst();
		$dienst->entfernen();
		$this->assertSame([Speicher::TEST_FORTSETZEN_BIS], array_keys($this->ablage));
	}

	/** Abgelaufener Test entfernt: als genutzt merken, 7 Tage lang. */
	public function testAbgelaufenerTestGiltAlsGenutzt(): void {
		[$dienst] = $this->dienst();
		$dienst->testStarten();
		$this->jetzt += 31 * 86400;
		[$dienst] = $this->dienst();
		$dienst->entfernen();
		$this->assertSame([Speicher::TEST_GENUTZT], array_keys($this->ablage));
		$speicher = $this->speicher();
		$this->assertTrue($speicher->testGenutzt($this->jetzt));
		$this->assertFalse($speicher->testGenutzt($this->jetzt + 8 * 86400));
	}

	/** Kaufschlüssel entfernen setzt keinen Test-Merker. */
	public function testEntfernterKaufschluesselKeinFortsetzen(): void {
		[$dienst] = $this->dienst();
		$dienst->schluesselSetzen($this->kaufSchluessel());
		$dienst->entfernen();
		$this->assertSame([], $this->ablage);
	}

	public function testTestAntwortMitKaufschluesselAbgelehnt(): void {
		$this->server = function (string $e, array $f): array {
			$d = $this->daten($e, $f);
			$k = Schluessel::erzeugen('M');
			$d['schluessel'] = $k;
			$d['schluessel_fp'] = Schluessel::fingerabdruck($k);
			return $this->umschlag($d);
		};
		[$dienst] = $this->dienst();
		$e = $this->fehlerVon(fn () => $dienst->testStarten());
		$this->assertSame('antwort_ungueltig', $e->grund);
		$this->assertSame([Speicher::GESENDET], array_keys($this->ablage), 'nur die gesendete Nonce (Sicherheit-3, Befund 59)');
	}

	public function testEntfernenLoeschtAllesAuchWennServerFehlt(): void {
		[$dienst] = $this->dienst();
		$k = $this->kaufSchluessel();
		$dienst->schluesselSetzen($k);
		$dienst->pruefen(true);
		$this->serverWirft('netz');
		[$dienst, $lizenz] = $this->dienst();
		$dienst->entfernen();
		$this->assertSame('freigeben', end($this->aufrufe)['endpunkt']);
		$this->assertSame([], $this->ablage);
		$this->assertSame(Zustand::Keine, $lizenz->zustand());
		$this->assertKeinSchluesselImLog($k);
	}

	public function testOhneSodiumKeinAufrufUndVerstaendlicherFehler(): void {
		Sodium::$testAus = true;
		[$dienst, $lizenz] = $this->dienst();
		$this->assertSame('sodium_fehlt', $this->fehlerVon(fn () => $dienst->schluesselSetzen($this->kaufSchluessel()))->grund);
		$this->assertSame('sodium_fehlt', $this->fehlerVon(fn () => $dienst->testStarten())->grund);
		$this->assertSame(Zustand::Keine, $lizenz->zustand());
		$this->assertSame(0, count($this->aufrufe));
	}

	public function testNichtsImLogAusserFingerabdruck(): void {
		[$dienst] = $this->dienst();
		$k = $this->kaufSchluessel();
		$dienst->schluesselSetzen($k);
		$dienst->pruefen(true);
		$this->serverLehntAb('gesperrt');
		$this->jetzt += 61;
		[$dienst] = $this->dienst();
		$dienst->pruefen(true);
		$this->serverWirft('server_5xx');
		$this->jetzt += 61;
		[$dienst] = $this->dienst();
		$this->fehlerVon(fn () => $dienst->pruefen(true));
		$dienst->entfernen();
		$this->assertGreaterThanOrEqual(4, count($this->log->zeilen));
		$this->assertKeinSchluesselImLog($k);
		$this->assertStringNotContainsString(Schluessel::hash($k), $this->log->alles());
	}

	/** Befund 4: Kettenwert „vorher“ = Nonce der gespeicherten Antwort. */
	public function testKettenwertVorher(): void {
		[$dienst] = $this->dienst();
		$k = $this->kaufSchluessel();
		$dienst->schluesselSetzen($k);
		$this->assertArrayNotHasKey('vorher', $this->aufrufe[0]['felder'], 'erste Anfrage ohne Kette');
		$erste = $this->aufrufe[0]['felder']['nonce'];
		$this->jetzt += 61;
		$dienst->pruefen(true);
		$f = end($this->aufrufe)['felder'];
		$this->assertSame($erste, $f['vorher']);
		$this->assertSame(Instanz::berechnen('ocabc123def4', '', [])->kennung, $f['kennung'], 'Kennung hängt nur an der instanceid');
		$this->assertSame('cloud.example.com', $f['adresse']);
		$this->jetzt += 61;
		$dienst->pruefen(true);
		$this->assertSame($f['nonce'], end($this->aufrufe)['felder']['vorher']);
	}

	/** Befund 7: Ort-Prüfsumme nur bei echten Domainnamen, Test immer an die Kennung gebunden. */
	public function testTestOhneOrtBeiLocalhost(): void {
		$this->system['overwrite.cli.url'] = 'http://localhost:8080';
		$this->system['trusted_domains'] = ['localhost'];
		[$dienst] = $this->dienst();
		$dienst->testStarten();
		$f = end($this->aufrufe)['felder'];
		$this->assertArrayNotHasKey('ort', $f);
		$this->assertArrayNotHasKey('adresse', $f, 'Test sendet keine Adresse');
		$this->assertSame(Instanz::berechnen('ocabc123def4', '', [])->kennung, $f['kennung']);
		$this->assertFalse($dienst->gesendeteWerte()['ort_senden']);
	}
}
