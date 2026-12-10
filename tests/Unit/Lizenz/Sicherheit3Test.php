<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.0.0 – erzeugt aus pakete/lizenz/tests/Sicherheit3Test.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Tests\Unit\Lizenz;

use OCA\MailArchiv\Lizenz\Instanz;
use OCA\MailArchiv\Lizenz\LizenzFehler;
use OCA\MailArchiv\Lizenz\Paket;
use OCA\MailArchiv\Lizenz\Speicher;
use OCA\MailArchiv\Lizenz\Zustand;

/**
 * Prüfung Sicherheit-3, App-Seite: jeder Test stellt einen Angriff aus PRUEFUNG-SICHERHEIT-3.md nach.
 */
class Sicherheit3Test extends LizenzTestCase {
	private const SECRET = 'geheimnis-aus-der-config-php-0123456789';

	/** Befund 60: Die Kennung hängt am Geheimnis der config.php. Wer nur die (öffentliche) instanceid kennt, rechnet daneben. */
	public function testKennungIstOhneGeheimnisNichtRechenbar(): void {
		$this->system['secret'] = self::SECRET;
		[$dienst] = $this->dienst();
		$w = $dienst->gesendeteWerte();
		$dritter = Instanz::berechnen('ocabc123def4', 'https://cloud.example.com', ['cloud.example.com']);
		$this->assertNotSame($dritter->kennung, $w['kennung']);
		$this->assertNotSame($dritter->instanz, $w['instanz']);
		$this->assertSame(Instanz::berechnen('ocabc123def4', 'https://cloud.example.com', [], self::SECRET)->kennung, $w['kennung']);
		$k = $this->kaufSchluessel();
		$dienst->schluesselSetzen($k);
		$f = $this->aufrufe[0]['felder'];
		foreach ($f as $wert) {
			$this->assertStringNotContainsString(self::SECRET, (string)$wert, 'das Geheimnis wird nie gesendet');
		}
		$this->assertArrayNotHasKey('kennung_v1', $f, 'neue Bindung: keine alte Kennung');
	}

	/**
	 * Befund 59 (Client): Eine Antwort, die ein Skript per curl für dieselbe Kennung geholt und per occ eingespielt hat,
	 * trägt eine Nonce, die diese App nie gesendet hat – sie schaltet nichts frei und macht die Prüfung sofort fällig.
	 */
	public function testEingespielteAntwortZaehltNicht(): void {
		[$dienst, $lizenz] = $this->dienst();
		$k = $this->kaufSchluessel();
		$dienst->schluesselSetzen($k);
		$this->assertSame(Zustand::Aktiv, $lizenz->zustand());
		$i = $dienst->aktuelleInstanz();
		// „Skript“: frische, echt signierte Antwort für dieselbe Kennung und Adresse, aber eigene Nonce
		$fremd = $this->umschlag($this->daten('pruefen', [
			'schluessel' => $k, 'kennung' => $i->kennung, 'instanz' => $i->instanz, 'adresse' => $i->adresse(), 'nonce' => Instanz::b64url(random_bytes(16)),
		]));
		$this->ablage[Speicher::UMSCHLAG] = [json_encode($fremd), true];
		$lizenz->vergessen();
		$this->assertSame(Zustand::Abgelaufen, $lizenz->zustand());
		$this->assertSame('speicher_ungueltig', $lizenz->hinweis());
		$this->assertTrue($dienst->faellig(), 'ohne prüfbare eigene Antwort sofort prüfen');
	}

	/**
	 * Befund 59 (Client): lizenz_letzter_erfolg ist unsigniert. Wer ihn per Cron hochhält, verhindert die tägliche
	 * Prüfung nicht – gezählt wird höchstens die Ausstellzeit der gespeicherten Antwort. Mit simulierter Uhr.
	 */
	public function testLetzterErfolgPerOccHaeltDiePruefungNichtAuf(): void {
		[$dienst, $lizenz] = $this->dienst();
		$dienst->schluesselSetzen($this->kaufSchluessel());
		$this->assertFalse($dienst->faellig());
		for ($tag = 2; $tag <= 13; $tag++) {
			$this->jetzt = self::START + $tag * 86400;
			$this->ablage[Speicher::LETZTER_ERFOLG] = [$this->jetzt, false]; // Cron: occ config:app:set … lizenz_letzter_erfolg
			$lizenz->vergessen();
			$this->assertTrue($dienst->faellig(), "Tag $tag: trotz hochgesetztem letzten Erfolg fällig");
			if ($tag >= 3) {
				$this->assertSame(Zustand::Kulanz, $lizenz->zustand(), "Tag $tag: nicht „aktiv“, nur Kulanz");
			}
		}
		$this->jetzt = self::START + 15 * 86400;
		$lizenz->vergessen();
		$this->assertSame(Zustand::Abgelaufen, $lizenz->zustand(), 'nach der Frist aus, egal was lizenz_letzter_erfolg sagt');
	}

	/** Befund 59 Gegenprobe: Viele erfolglose Versuche (Server weg) entwerten die gültige Antwort in der Kulanz nicht. */
	public function testVieleFehlversucheBehaltenDieAntwort(): void {
		[$dienst, $lizenz] = $this->dienst();
		$dienst->schluesselSetzen($this->kaufSchluessel());
		$this->serverWirft('netz');
		for ($i = 0; $i < 3 * Speicher::GESENDET_MAX; $i++) {
			$this->jetzt += 6 * 3600;
			try {
				$dienst->pruefen();
			} catch (LizenzFehler) {
			}
		}
		$lizenz->vergessen();
		$this->assertSame(Zustand::Kulanz, $lizenz->zustand());
		$this->assertLessThanOrEqual(Speicher::GESENDET_MAX + 1, count(json_decode((string)$this->ablage[Speicher::GESENDET][0], true)));
	}

	/**
	 * Befund 60, Umstellung: Eine vor dem Update gespeicherte Antwort (Kennung v1) gilt weiter. Die nächste Prüfung ist
	 * kein Umzug, sondern „pruefen“ mit der neuen Kennung plus kennung_v1 und der Kette; danach ist alles v2.
	 */
	public function testUmstellungBestehenderBindungAufV2(): void {
		$this->system['secret'] = self::SECRET;
		[$dienst, $lizenz] = $this->dienst();
		$k = $this->kaufSchluessel();
		$i = $dienst->aktuelleInstanz();
		$nonce = Instanz::b64url(random_bytes(16));
		$alt = $this->umschlag($this->daten('pruefen', [
			'schluessel' => $k, 'kennung' => $i->kennungV1, 'instanz' => $i->instanzV1, 'adresse' => $i->adresse(), 'nonce' => $nonce,
		]));
		// Stand einer App vor dem Update (dort gab es die Liste der gesendeten Nonces noch nicht)
		$this->ablage = [
			Speicher::SCHLUESSEL => [$k, true], Speicher::UMSCHLAG => [json_encode($alt), true], Speicher::INSTANZ => [$i->instanzV1, false],
			Speicher::LETZTER_ERFOLG => [self::START, false], Speicher::GESENDET => [json_encode([$nonce]), false],
		];
		$this->assertSame(Zustand::Aktiv, $lizenz->zustand(), 'Plus bleibt bis zur Umstellung an');
		$this->assertTrue($dienst->faellig(), 'Umstellung sofort');
		$dienst->pruefen();
		$f = $this->aufrufe[0]['felder'];
		$this->assertSame('pruefen', $this->aufrufe[0]['endpunkt'], 'kein Umzug');
		$this->assertSame($i->kennung, $f['kennung']);
		$this->assertSame($i->kennungV1, $f['kennung_v1']);
		$this->assertSame($nonce, $f['vorher']);
		$this->assertArrayNotHasKey('instanz_alt', $f);
		$this->assertSame($i->instanz, $this->ablage[Speicher::INSTANZ][0]);
		$this->assertSame(Zustand::Aktiv, $lizenz->zustand());
		$this->jetzt += 2 * 86400;
		$dienst->pruefen();
		$this->assertArrayNotHasKey('kennung_v1', $this->aufrufe[1]['felder'], 'nur einmal');
	}

	/** Befund 60: Adresswechsel im selben Zug wie das Update – Umzug mit instanz_alt UND kennung_v1 (Server stellt erst um). */
	public function testUmstellungMitAdresswechsel(): void {
		$this->system['secret'] = self::SECRET;
		[$dienst] = $this->dienst();
		$k = $this->kaufSchluessel();
		$i = $dienst->aktuelleInstanz();
		$nonce = Instanz::b64url(random_bytes(16));
		$altInstanzV1 = Instanz::berechnen('ocabc123def4', 'https://alt.example.com', [])->instanzV1;
		$alt = $this->umschlag($this->daten('pruefen', [
			'schluessel' => $k, 'kennung' => $i->kennungV1, 'instanz' => $altInstanzV1, 'adresse' => 'alt.example.com', 'nonce' => $nonce,
		]));
		$this->ablage = [
			Speicher::SCHLUESSEL => [$k, true], Speicher::UMSCHLAG => [json_encode($alt), true], Speicher::INSTANZ => [$altInstanzV1, false],
			Speicher::LETZTER_ERFOLG => [self::START, false], Speicher::GESENDET => [json_encode([$nonce]), false],
		];
		$dienst->pruefen();
		$f = $this->aufrufe[0]['felder'];
		$this->assertSame('umzug', $this->aufrufe[0]['endpunkt']);
		$this->assertSame($altInstanzV1, $f['instanz_alt']);
		$this->assertSame($i->kennungV1, $f['kennung_v1']);
	}

	/** Paket-Konstanten, auf die sich die Tests verlassen */
	public function testKonstanten(): void {
		$this->assertSame(48 * 3600, Paket::AKTIV_SEKUNDEN);
		$this->assertGreaterThanOrEqual(4, Speicher::GESENDET_MAX);
	}
}
