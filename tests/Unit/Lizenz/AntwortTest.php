<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.1.0 – erzeugt aus pakete/lizenz/tests/AntwortTest.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Tests\Unit\Lizenz;

use OCA\MailArchiv\Lizenz\Antwort;
use OCA\MailArchiv\Lizenz\Instanz;
use OCA\MailArchiv\Lizenz\LizenzFehler;
use OCA\MailArchiv\Lizenz\OeffentlicheSchluessel;
use OCA\MailArchiv\Lizenz\Paket;
use OCA\MailArchiv\Lizenz\Schluessel;
use OCA\MailArchiv\Lizenz\Sodium;
use OCP\IConfig;

class AntwortTest extends LizenzTestCase {
	private Instanz $inst;
	private string $instanz;
	private string $nonce;
	private string $key;

	protected function setUp(): void {
		parent::setUp();
		$this->inst = Instanz::berechnen('ocabc123def4', 'https://cloud.example.com', []);
		$this->instanz = $this->inst->instanz;
		$this->nonce = Instanz::b64url(random_bytes(16));
		$this->key = $this->kaufSchluessel();
	}

	private function felder(): array {
		return ['schluessel' => $this->key, 'instanz' => $this->instanz, 'kennung' => $this->inst->kennung, 'adresse' => $this->inst->adresse(), 'nonce' => $this->nonce];
	}

	private function gueltigeDaten(): array {
		return $this->daten('pruefen', $this->felder());
	}

	private function pruefe(mixed $umschlag, ?string $nonce = 'standard', ?string $fp = 'standard'): Antwort {
		return Antwort::pruefen(
			$umschlag,
			$this->schluessel(),
			$this->inst,
			$nonce === 'standard' ? $this->nonce : $nonce,
			$fp === 'standard' ? Schluessel::fingerabdruck($this->key) : $fp,
		);
	}

	private function abgelehnt(mixed $umschlag, string $detail, ?string $nonce = 'standard', ?string $fp = 'standard'): void {
		try {
			$this->pruefe($umschlag, $nonce, $fp);
			$this->fail("hätte abgelehnt werden müssen ($detail)");
		} catch (LizenzFehler $e) {
			$this->assertSame('antwort_ungueltig', $e->grund);
			$this->assertSame($detail, $e->detail);
		}
	}

	public function testGueltigeAntwort(): void {
		$a = $this->pruefe($this->umschlag($this->gueltigeDaten()));
		$this->assertTrue($a->gueltig);
		$this->assertSame('abo', $a->art);
		$this->assertSame('s1', $a->stufe);
		$this->assertSame(['f1', 'f2'], $a->funktionen);
		$this->assertSame(5, $a->plaetze);
		$this->assertSame($this->jetzt, $a->ausgestellt);
		$this->assertSame($this->jetzt + 14 * 86400, $a->fristBis);
		$this->assertSame($this->nonce, $a->nonce);
	}

	public function testFalscheSignatur(): void {
		$u = $this->umschlag($this->gueltigeDaten());
		$sig = Antwort::b64urlDekodieren($u['signatur']);
		$sig[10] = chr(ord($sig[10]) ^ 1);
		$u['signatur'] = Instanz::b64url($sig);
		$this->abgelehnt($u, 'signatur');
	}

	public function testFremderSchluesselSigniert(): void {
		$fremd = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
		$this->abgelehnt($this->umschlag($this->gueltigeDaten(), Paket::ZWECK_ANTWORT, self::KID, $fremd), 'signatur');
	}

	public function testUnbekannteKid(): void {
		$this->abgelehnt($this->umschlag($this->gueltigeDaten(), Paket::ZWECK_ANTWORT, 'gibtsnicht'), 'kid_unbekannt');
	}

	public function testEingebauteSchluesselNehmenFremdeSignaturNichtAn(): void {
		foreach (array_keys(OeffentlicheSchluessel::EINGEBAUT) as $kid) {
			$wert = OeffentlicheSchluessel::EINGEBAUT[$kid];
			$this->abgelehnt($this->umschlag($this->gueltigeDaten(), Paket::ZWECK_ANTWORT, $kid), $wert === null ? 'kid_unbekannt' : 'signatur');
		}
	}

	public function testTestSchluesselDarfEingebauteKidNichtUeberschreiben(): void {
		$this->system['nh_lizenz'] = ['test_pubkeys' => ['2026a' => base64_encode($this->pk)]];
		$erwartet = OeffentlicheSchluessel::EINGEBAUT['2026a'] === null ? 'kid_unbekannt' : 'signatur';
		$this->abgelehnt($this->umschlag($this->gueltigeDaten(), Paket::ZWECK_ANTWORT, '2026a'), $erwartet);
	}

	public function testOhneTestmodusGeltenTestSchluesselNicht(): void {
		Paket::$phpunitTestmodus = false;
		$this->abgelehnt($this->umschlag($this->gueltigeDaten()), 'kid_unbekannt');
	}

	public function testInhaberUndUeberlappung(): void {
		$d = $this->gueltigeDaten();
		$d['inhaber'] = "  Muster\nGmbH ";
		$d['ueberlappung_bis'] = gmdate('Y-m-d\TH:i:s\Z', $this->jetzt + 7 * 86400);
		$a = $this->pruefe($this->umschlag($d));
		$this->assertSame('Muster GmbH', $a->inhaber);
		$this->assertSame($this->jetzt + 7 * 86400, $a->ueberlappungBis);
		$this->assertSame($this->jetzt + 7 * 86400, $a->fristBis, 'Überlappung deckelt die Kulanz (7 statt 14 Tage)');
		$d['inhaber'] = str_repeat('x', 81);
		$this->abgelehnt($this->umschlag($d), 'feld_inhaber');
		$d['inhaber'] = '';
		$this->abgelehnt($this->umschlag($d), 'feld_inhaber');
	}

	public function testAntwortAusDerZukunftAbgelehnt(): void {
		$u = $this->umschlag($this->gueltigeDaten());
		$fp = Schluessel::fingerabdruck($this->key);
		// 10 Minuten Spielraum für Uhren, danach nicht mehr (Befund 9)
		Antwort::pruefen($u, $this->schluessel(), $this->inst, $this->nonce, $fp, $this->jetzt - 600);
		try {
			Antwort::pruefen($u, $this->schluessel(), $this->inst, $this->nonce, $fp, $this->jetzt - 601);
			$this->fail('Antwort aus der Zukunft angenommen');
		} catch (LizenzFehler $e) {
			$this->assertSame('zukunft', $e->detail);
		}
	}

	public function testOhneTestUeberschreibungKeineTestKid(): void {
		unset($this->system['nh_lizenz']);
		$this->abgelehnt($this->umschlag($this->gueltigeDaten()), 'kid_unbekannt');
	}

	public function testFremdeApp(): void {
		$d = $this->gueltigeDaten();
		$d['app'] = Paket::APP_ID === 'erechnung' ? 'mailarchiv' : 'erechnung';
		$this->abgelehnt($this->umschlag($d), 'app');
	}

	public function testFremdeInstanz(): void {
		$d = $this->gueltigeDaten();
		$d['instanz'] = Instanz::berechnen('anders', 'https://cloud.example.com', [])->instanz;
		$this->abgelehnt($this->umschlag($d), 'instanz');
	}

	/** Sicherheit-2, Befund 1: Antwort für die Kennung einer anderen Nextcloud, aber mit unserer instanz angefordert. */
	public function testFremdeKennung(): void {
		$d = $this->gueltigeDaten();
		$d['kennung'] = Instanz::berechnen('ocandere0001', 'https://cloud.example.com', [])->kennung;
		$this->abgelehnt($this->umschlag($d), 'kennung');
		unset($d['kennung']);
		$this->abgelehnt($this->umschlag($d), 'kennung');
	}

	public function testFremdeAdresse(): void {
		$d = $this->gueltigeDaten();
		$d['adresse'] = 'andere.example.com';
		$this->abgelehnt($this->umschlag($d), 'adresse');
		$d['adresse'] = 42;
		$this->abgelehnt($this->umschlag($d), 'adresse');
		// gültiges Abo ohne Adresse: nur die Antwort auf „test“ darf das
		$d['adresse'] = null;
		$this->abgelehnt($this->umschlag($d), 'adresse');
	}

	public function testFalscheNonce(): void {
		$this->abgelehnt($this->umschlag($this->gueltigeDaten()), 'nonce', Instanz::b64url(random_bytes(16)));
	}

	public function testFalscherFingerabdruck(): void {
		$this->abgelehnt($this->umschlag($this->gueltigeDaten()), 'schluessel_fp', 'standard', Schluessel::fingerabdruck($this->kaufSchluessel()));
	}

	public function testVeraenderteDatenMitAlterSignatur(): void {
		$u = $this->umschlag($this->gueltigeDaten());
		$d = $this->gueltigeDaten();
		$d['plaetze'] = 0;
		$u['daten'] = $this->umschlag($d)['daten'];
		$this->abgelehnt($u, 'signatur');
	}

	public function testSignaturUeberAnderenZweck(): void {
		$this->abgelehnt($this->umschlag($this->gueltigeDaten(), 'nh-lizenz-anker-v1'), 'signatur');
	}

	public function testFehlendePflichtfelder(): void {
		foreach (['v' => 'version', 'gueltig' => 'feld_gueltig', 'app' => 'app', 'instanz' => 'instanz', 'kennung' => 'kennung', 'adresse' => 'adresse', 'nonce' => 'feld_nonce', 'ausgestellt' => 'feld_ausgestellt', 'frist_bis' => 'feld_frist_bis', 'art' => 'feld_art', 'funktionen' => 'feld_funktionen', 'schluessel_fp' => 'schluessel_fp'] as $feld => $detail) {
			$d = $this->gueltigeDaten();
			unset($d[$feld]);
			$this->abgelehnt($this->umschlag($d), $detail);
		}
	}

	public function testZusaetzlichesFeldWirdIgnoriert(): void {
		$d = $this->gueltigeDaten();
		$d['neu_in_v1_1'] = ['irgendwas'];
		$this->assertTrue($this->pruefe($this->umschlag($d))->gueltig);
	}

	public function testVersion2Abgelehnt(): void {
		$d = $this->gueltigeDaten();
		$d['v'] = 2;
		$this->abgelehnt($this->umschlag($d), 'version');
		$d['v'] = '1';
		$this->abgelehnt($this->umschlag($d), 'version');
	}

	public function testFalscheTypen(): void {
		$faelle = [
			['gueltig', 'ja', 'feld_gueltig'],
			['plaetze', -1, 'feld_plaetze'],
			['plaetze', '5', 'feld_plaetze'],
			['frist_bis', '2026-12-23 10:15:00', 'feld_frist_bis'],
			['ausgestellt', '2026-02-30T10:00:00Z', 'feld_ausgestellt'],
			['funktionen', 'f1', 'feld_funktionen'],
			['funktionen', ['a' => 'f1'], 'feld_funktionen'],
			['art', 'gratis', 'feld_art'],
			['stufe', 'M2;DROP', 'feld_stufe'],
		];
		foreach ($faelle as [$feld, $wert, $detail]) {
			$d = $this->gueltigeDaten();
			$d[$feld] = $wert;
			$this->abgelehnt($this->umschlag($d), $detail);
		}
	}

	public function testUnbekannteFunktionsnamenWerdenIgnoriert(): void {
		$d = $this->gueltigeDaten();
		$d['funktionen'] = ['f1', 'Böse Funktion', 'x', 'f2'];
		$this->assertSame(['f1', 'f2'], $this->pruefe($this->umschlag($d))->funktionen);
	}

	public function testKulanzNieLaengerAls14Tage(): void {
		$d = $this->gueltigeDaten();
		$d['frist_bis'] = self::zeit($this->jetzt + 365 * 86400);
		$this->assertSame($this->jetzt + 14 * 86400, $this->pruefe($this->umschlag($d))->fristBis);
	}

	public function testKaputteUmschlaege(): void {
		$gut = $this->umschlag($this->gueltigeDaten());
		$this->abgelehnt(null, 'umschlag');
		$this->abgelehnt('text', 'umschlag');
		$this->abgelehnt(['kid' => self::KID, 'daten' => $gut['daten']], 'umschlag');
		$this->abgelehnt(['kid' => 'A B', 'daten' => $gut['daten'], 'signatur' => $gut['signatur']], 'kid_format');
		$this->abgelehnt(['kid' => self::KID, 'daten' => 'a+b/', 'signatur' => $gut['signatur']], 'daten_format');
		$this->abgelehnt(['kid' => self::KID, 'daten' => $gut['daten'], 'signatur' => 'abc'], 'signatur_format');
		$this->abgelehnt(['kid' => self::KID, 'daten' => str_repeat('A', 13000), 'signatur' => $gut['signatur']], 'daten_format');
	}

	public function testTestAntwortMitSchluessel(): void {
		$d = $this->daten('test', ['instanz' => $this->instanz, 'kennung' => $this->inst->kennung, 'nonce' => $this->nonce]);
		$a = $this->pruefe($this->umschlag($d), 'standard', null);
		$this->assertSame('test', $a->art);
		$this->assertNotNull($a->schluessel);
		$this->assertSame('T', Schluessel::art($a->schluessel));
	}

	public function testTestAntwortMitFalschemFingerabdruck(): void {
		$d = $this->daten('test', ['instanz' => $this->instanz, 'kennung' => $this->inst->kennung, 'nonce' => $this->nonce]);
		$d['schluessel_fp'] = Schluessel::fingerabdruck(Schluessel::erzeugen('T'));
		$this->abgelehnt($this->umschlag($d), 'schluessel_fp', 'standard', null);
	}

	public function testPositiveTestAntwortOhneSchluesselAbgelehnt(): void {
		$d = $this->daten('test', ['instanz' => $this->instanz, 'kennung' => $this->inst->kennung, 'nonce' => $this->nonce]);
		$d['schluessel'] = null;
		$d['schluessel_fp'] = null;
		$this->abgelehnt($this->umschlag($d), 'schluessel_fp', 'standard', null);
	}

	public function testTestVerbrauchtOhneSchluessel(): void {
		$d = $this->daten('test', ['instanz' => $this->instanz, 'kennung' => $this->inst->kennung, 'nonce' => $this->nonce]);
		$d = array_merge($d, ['gueltig' => false, 'grund' => 'test_verbraucht', 'schluessel' => null, 'schluessel_fp' => null, 'art' => null, 'frist_bis' => null]);
		$a = $this->pruefe($this->umschlag($d), 'standard', null);
		$this->assertFalse($a->gueltig);
		$this->assertSame('test_verbraucht', $a->grund);
	}

	public function testAblehnungBrauchtGrund(): void {
		$d = $this->gueltigeDaten();
		$d['gueltig'] = false;
		$this->abgelehnt($this->umschlag($d), 'feld_grund');
	}

	public function testOhneSodium(): void {
		Sodium::$testAus = true;
		try {
			$this->pruefe($this->umschlag($this->gueltigeDaten()));
			$this->fail('ohne sodium darf nichts angenommen werden');
		} catch (LizenzFehler $e) {
			$this->assertSame('sodium_fehlt', $e->grund);
		}
	}

	public function testGemeinsameTestvektoren(): void {
		$v = self::vektoren()['antworten'];
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValue')->willReturn(['test_pubkeys' => [$v['test_oeffentlicher_schluessel']['kid'] => $v['test_oeffentlicher_schluessel']['base64']]]);
		$schluessel = new OeffentlicheSchluessel($config);
		$geprueft = 0;
		foreach ($v['faelle'] as $fall) {
			if ($fall['app'] !== Paket::APP_ID) {
				continue;
			}
			$geprueft++;
			try {
				$inst = Instanz::berechnen($fall['instanceid'], $fall['overwrite_cli_url'], [], $fall['secret']);
				$this->assertSame($fall['instanz'], $inst->instanz, 'Vektor passt zur Instanz-Berechnung');
				$a = Antwort::pruefen($fall['umschlag'], $schluessel, $inst, $fall['nonce'], $fall['schluessel_fp']);
				$this->assertSame('angenommen', $fall['erwartet'], $fall['name']);
				if (isset($fall['stufe'])) {
					$this->assertSame($fall['stufe'], $a->stufe);
				}
				if (isset($fall['schluessel'])) {
					$this->assertSame($fall['schluessel'], $a->schluessel);
				}
				if (isset($fall['grund'])) {
					$this->assertSame($fall['grund'], $a->grund);
				}
				if (isset($fall['inhaber'])) {
					$this->assertSame($fall['inhaber'], $a->inhaber);
				}
				if (isset($fall['frist_bis'])) {
					$this->assertSame(strtotime($fall['frist_bis']), $a->fristBis, $fall['name']);
				}
			} catch (LizenzFehler $e) {
				$this->assertSame('abgelehnt', $fall['erwartet'], $fall['name'] . ': ' . $e->getMessage());
			}
		}
		// In der Quelle (mailarchiv) gibt es keine passenden Fälle, in jeder App genau vierzehn (Sicherheit-3: +kennung_v1, +anderes_geheimnis).
		$this->assertSame('__' . 'appid__' === Paket::APP_ID ? 0 : 14, $geprueft);
	}
}
