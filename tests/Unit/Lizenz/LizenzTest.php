<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.0.0 – erzeugt aus pakete/lizenz/tests/LizenzTest.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Tests\Unit\Lizenz;

use OCA\MailArchiv\Lizenz\Instanz;
use OCA\MailArchiv\Lizenz\PlusNoetig;
use OCA\MailArchiv\Lizenz\Sodium;
use OCA\MailArchiv\Lizenz\Speicher;
use OCA\MailArchiv\Lizenz\Zustand;

/** Zustandstabelle aus docs/SCHNITTSTELLE.md 3.6 über die Zeit. */
class LizenzTest extends LizenzTestCase {
	private const TAG = 86400;

	/** Schlüssel setzen (Kontakt zur Zeit START) und eine frische Lizenz zum Lesen liefern. */
	private function mitAbo(): void {
		[$dienst] = $this->dienst();
		$dienst->schluesselSetzen($this->kaufSchluessel());
	}

	private function zustandAm(int $sekundenNachStart): Zustand {
		$this->jetzt = self::START + $sekundenNachStart;
		return $this->lizenz()->zustand();
	}

	public function testOhneSchluesselKeine(): void {
		$l = $this->lizenz();
		$this->assertSame(Zustand::Keine, $l->zustand());
		$this->assertFalse($l->hat('f1'));
		$this->assertNull($l->plaetze());
		$this->assertSame([], $l->funktionen());
	}

	public function testAboUeberDieZeitOhneKontakt(): void {
		$this->mitAbo();
		$this->assertSame(Zustand::Aktiv, $this->zustandAm(0));
		$this->assertSame(Zustand::Aktiv, $this->zustandAm(47 * 3600));
		$this->assertSame(Zustand::Kulanz, $this->zustandAm(2 * self::TAG));
		$this->assertSame(Zustand::Kulanz, $this->zustandAm(13 * self::TAG));
		$this->assertSame(Zustand::Kulanz, $this->zustandAm(14 * self::TAG - 60));
		$this->assertSame(Zustand::Abgelaufen, $this->zustandAm(14 * self::TAG + 60));
		$this->assertSame(Zustand::Abgelaufen, $this->zustandAm(15 * self::TAG));
	}

	public function testPlusFunktionenNurWennAn(): void {
		$this->mitAbo();
		$this->jetzt = self::START + 13 * self::TAG;
		$l = $this->lizenz();
		$this->assertTrue($l->hat('f1'));
		$this->assertTrue($l->hat('f2'));
		$this->assertFalse($l->hat('f3'), 'nicht in der Antwort');
		$this->assertSame(5, $l->plaetze());
		$this->assertSame('s1', $l->stufe());
		$this->jetzt = self::START + 15 * self::TAG;
		$l = $this->lizenz();
		$this->assertFalse($l->hat('f1'));
		$this->assertNull($l->plaetze());
		$this->assertNull($l->stufe());
		$this->assertSame('abo', $l->art(), 'Art bleibt für die Anzeige lesbar');
	}

	public function testPlaetzeAusStufeWennAntwortKeineNennt(): void {
		$this->antwortAenderung = ['plaetze' => null, 'stufe' => 's2'];
		$this->mitAbo();
		$this->assertSame(0, $this->lizenz()->plaetze(), 's2 = unbegrenzt laut FunktionenQuelle');
	}

	public function testTestUeberDreissigTage(): void {
		[$dienst] = $this->dienst();
		$ende = self::START + 30 * self::TAG;
		// Server-Regel: gueltig_bis = Start + 30 Tage, frist_bis = min(ausgestellt + 14 Tage, gueltig_bis)
		$this->server = function (string $endpunkt, array $felder) use ($ende): array {
			$d = $this->daten($endpunkt === 'test' ? 'test' : 'pruefen', $felder);
			$d['art'] = 'test';
			$d['stufe'] = 'test';
			$d['gueltig_bis'] = self::zeit($ende);
			$d['frist_bis'] = self::zeit(min($this->jetzt + 14 * self::TAG, $ende));
			return $this->umschlag($d);
		};
		$dienst->testStarten();
		$this->assertSame(Zustand::Test, $this->zustandAm(0));
		$this->assertSame(Zustand::Test, $this->zustandAm(13 * self::TAG));
		// Job prüft am Tag 29
		$this->jetzt = self::START + 29 * self::TAG;
		[$dienst] = $this->dienst();
		$dienst->pruefen();
		$this->assertSame(Zustand::Test, $this->zustandAm(29 * self::TAG));
		$this->assertSame(Zustand::Test, $this->zustandAm(30 * self::TAG - 3600));
		$this->assertSame(Zustand::Abgelaufen, $this->zustandAm(30 * self::TAG + 3600));
		$this->assertSame(Zustand::Abgelaufen, $this->zustandAm(31 * self::TAG));
	}

	public function testGekuendigtMitEndetAm(): void {
		$ende = self::START + 5 * self::TAG;
		$this->antwortAenderung = ['endet_am' => self::zeit($ende), 'frist_bis' => self::zeit($ende)];
		$this->mitAbo();
		$this->assertSame(Zustand::Aktiv, $this->zustandAm(self::TAG));
		$this->assertSame(Zustand::Kulanz, $this->zustandAm(4 * self::TAG));
		$this->assertSame(Zustand::Abgelaufen, $this->zustandAm(5 * self::TAG + 1));
		$this->assertSame($ende, $this->lizenz()->endetAm());
	}

	public function testGesperrtUndBelegt(): void {
		[$dienst] = $this->dienst();
		$k = $this->kaufSchluessel();
		$dienst->schluesselSetzen($k);
		$this->assertSame(Zustand::Aktiv, $this->lizenz()->zustand());
		foreach (['gesperrt' => Zustand::Gesperrt, 'instanz_belegt' => Zustand::Belegt, 'umzug_limit' => Zustand::Belegt, 'abgelaufen' => Zustand::Abgelaufen, 'unbekannt' => Zustand::Abgelaufen] as $grund => $zustand) {
			$this->jetzt += 120;
			$this->serverLehntAb($grund);
			[$dienst] = $this->dienst();
			$dienst->pruefen();
			$l = $this->lizenz();
			$this->assertSame($zustand, $l->zustand(), $grund);
			$this->assertFalse($l->hat('f1'));
			$this->assertSame($grund, $l->grund());
		}
		// nach dem Entsperren wieder an
		$this->jetzt += 120;
		$this->server = fn (string $e, array $f): array => $this->standardAntwort($e, $f);
		[$dienst] = $this->dienst();
		$dienst->pruefen();
		$this->assertSame(Zustand::Aktiv, $this->lizenz()->zustand());
	}

	public function testUhrZurueckgestellt(): void {
		$this->mitAbo();
		$this->assertSame(Zustand::Aktiv, $this->zustandAm(-self::TAG), 'innerhalb der 48 h Toleranz');
		$this->assertSame(Zustand::Abgelaufen, $this->zustandAm(-3 * self::TAG));
		$this->assertSame('systemzeit', $this->lizenz()->hinweis());
	}

	public function testVeraenderterSpeicherZaehltNicht(): void {
		$this->mitAbo();
		$u = json_decode((string)$this->ablage[Speicher::UMSCHLAG][0], true);
		$d = json_decode((string)base64_decode(strtr($u['daten'], '-_', '+/')), true);
		$d['plaetze'] = 0;
		$u['daten'] = Instanz::b64url(json_encode($d));
		$this->ablage[Speicher::UMSCHLAG][0] = json_encode($u);
		$l = $this->lizenz();
		$this->assertSame(Zustand::Abgelaufen, $l->zustand());
		$this->assertFalse($l->hat('f1'));
		$this->assertSame('speicher_ungueltig', $l->hinweis());
	}

	public function testGespeicherterUmschlagGehoertZumSchluessel(): void {
		$this->mitAbo();
		// jemand tauscht in der DB nur den Schlüssel aus
		$this->ablage[Speicher::SCHLUESSEL][0] = $this->kaufSchluessel();
		$this->assertSame(Zustand::Abgelaufen, $this->lizenz()->zustand());
	}

	public function testOhneTestUeberschreibungGiltDerGespeicherteTestStandNicht(): void {
		$this->mitAbo();
		unset($this->system['nh_lizenz']);
		$this->assertFalse($this->lizenz()->hat('f1'), 'eingebaute kids sind Platzhalter');
	}

	public function testOhneSodiumKeineUndKeinAbsturz(): void {
		$this->mitAbo();
		Sodium::$testAus = true;
		$l = $this->lizenz();
		$this->assertSame(Zustand::Keine, $l->zustand());
		$this->assertFalse($l->hat('f1'));
		$this->assertFalse($l->sodiumVorhanden());
	}

	public function testSpeicherwerteSindLazyUndSchluesselSensitive(): void {
		$this->mitAbo();
		$this->assertTrue($this->ablage[Speicher::SCHLUESSEL][1], 'Schlüssel sensitive');
		$this->assertTrue($this->ablage[Speicher::UMSCHLAG][1], 'Umschlag sensitive');
		$this->assertFalse($this->ablage[Speicher::INSTANZ][1]);
	}

	public function testZustandPlusAn(): void {
		$an = array_filter(Zustand::cases(), static fn (Zustand $z): bool => $z->plusAn());
		$this->assertEqualsCanonicalizing([Zustand::Test, Zustand::Aktiv, Zustand::Kulanz], array_values($an));
	}

	/** Befund 1: Datenbank (oc_appconfig) in eine andere Nextcloud kopiert – dort darf nichts freigeschaltet sein. */
	public function testDatenbankKopieAufAndererNextcloudSchaltetNichtsFrei(): void {
		$this->mitAbo();
		$this->assertSame(Zustand::Aktiv, $this->zustandAm(60));
		$this->system['instanceid'] = 'ocandere0001';
		$l = $this->lizenz();
		$this->assertSame(Zustand::Abgelaufen, $l->zustand());
		$this->assertFalse($l->hat('f1'));
		$this->assertSame('instanz_geaendert', $l->hinweis());
		// gleiche instanceid, andere Adresse: ebenso
		$this->system['instanceid'] = 'ocabc123def4';
		$this->system['overwrite.cli.url'] = 'https://kopie.example.com';
		$this->assertSame(Zustand::Abgelaufen, $this->lizenz()->zustand());
		[$dienst] = $this->dienst();
		$this->assertTrue($dienst->faellig(), 'geänderte Kennung wird sofort gemeldet');
	}

	/**
	 * Prüfung Sicherheit-2, Befund 1 – der curl-Angriff: Der Käufer fordert mit seinem Schlüssel, der Kennung und
	 * Adresse seiner Nextcloud A und der instanz der fremden Nextcloud B eine Antwort an (echt signiert, instanz = B).
	 * Auf B werden Schlüssel, Umschlag, lizenz_instanz und letzter Erfolg per occ config:app:set eingespielt.
	 * B rechnet Kennung und Adresse selbst und schaltet nichts frei.
	 */
	public function testCurlAngriffAntwortFuerFremdeKennung(): void {
		$b = Instanz::berechnen('ocabc123def4', 'https://cloud.example.com', []); // diese Nextcloud (B)
		$a = Instanz::berechnen('ockaeufer001', 'https://cloud.kaeufer.example', []);
		$k = $this->kaufSchluessel();
		foreach ([
			'Adresse von A' => $a->adresse(),
			'Adresse von B' => $b->adresse(), // auch wenn der Käufer B's Adresse mitschickt: die Kennung bleibt A
		] as $fall => $adresse) {
			$nonce = Instanz::b64url(random_bytes(16));
			$antwort = $this->umschlag($this->daten('pruefen', [
				'schluessel' => $k, 'kennung' => $a->kennung, 'instanz' => $b->instanz, 'adresse' => $adresse, 'nonce' => $nonce,
			]));
			$this->ablage = [
				Speicher::SCHLUESSEL => [$k, true],
				Speicher::UMSCHLAG => [json_encode($antwort), true],
				Speicher::INSTANZ => [$b->instanz, false],
				Speicher::LETZTER_ERFOLG => [$this->jetzt, false],
			];
			$l = $this->lizenz();
			$this->assertSame(Zustand::Abgelaufen, $l->zustand(), $fall);
			$this->assertFalse($l->hat('f1'), $fall);
			$this->assertSame('speicher_ungueltig', $l->hinweis(), $fall);
		}
		// Gegenprobe: dieselbe Antwort mit der eigenen Kennung wäre gültig – es liegt wirklich an der Kennung (die Nonce
		// muss dafür eine selbst gesendete sein, Sicherheit-3, Befund 59)
		$nonce = Instanz::b64url(random_bytes(16));
		$antwort = $this->umschlag($this->daten('pruefen', [
			'schluessel' => $k, 'kennung' => $b->kennung, 'instanz' => $b->instanz, 'adresse' => $b->adresse(), 'nonce' => $nonce,
		]));
		$this->ablage[Speicher::UMSCHLAG] = [json_encode($antwort), true];
		$this->ablage[Speicher::GESENDET] = [json_encode([$nonce]), false];
		$this->assertSame(Zustand::Aktiv, $this->lizenz()->zustand());
	}

	/** Befund 9: Uhr zurückdrehen hilft auch nicht, wenn der Job die höchste gesehene Zeit nachzieht. */
	public function testZeitMaxGegenZurueckgedrehteUhr(): void {
		$this->mitAbo();
		[$dienst] = $this->dienst();
		$this->jetzt = self::START + 10 * self::TAG;
		$dienst->imHintergrund();
		$this->assertSame(Zustand::Abgelaufen, $this->zustandAm(5 * self::TAG));
		$this->assertSame('systemzeit', $this->lizenz()->hinweis());
	}

	public function testInhaberAusDerSigniertenAntwort(): void {
		$this->mitAbo();
		$this->assertSame('Muster GmbH', $this->lizenz()->inhaber());
	}

	public function testVerlangeWirftOhneFunktion(): void {
		$this->mitAbo();
		$this->lizenz()->verlange('f1');
		$this->expectException(PlusNoetig::class);
		$this->lizenz()->verlange('gibtsnicht');
	}
}
