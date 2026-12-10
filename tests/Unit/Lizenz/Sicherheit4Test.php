<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.0.0 – erzeugt aus pakete/lizenz/tests/Sicherheit4Test.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Tests\Unit\Lizenz;

use OCA\MailArchiv\Lizenz\Speicher;
use OCA\MailArchiv\Lizenz\Uebersicht;
use OCA\MailArchiv\Lizenz\Zustand;

/**
 * Prüfung Sicherheit-4, App-Seite: Schlüsseltausch führt die Kette fort (Befund 89), Übergang nach dem Update
 * zeigt „wird geprüft“ und prüft sofort (Gesamtprüfung Runde 3).
 */
class Sicherheit4Test extends LizenzTestCase {
	private function uebersicht(\OCA\MailArchiv\Lizenz\LizenzDienst $dienst): Uebersicht {
		return new Uebersicht($this->lizenz(), $this->speicher(), $dienst, $this->quelle(), $this->schluessel(), $this->uhr());
	}

	/**
	 * Befund 89: Der neue Schlüssel übernimmt die Lizenz samt Kette. Die Nextcloud sendet mit ihm die letzte verbuchte
	 * Nonce – auch wenn zwischendurch der alte Schlüssel „unbekannt“ bekam. Sonst begänne beim Server eine neue Linie.
	 */
	public function testNeuerSchluesselFuehrtDieKetteFort(): void {
		[$dienst] = $this->dienst();
		$alt = $this->kaufSchluessel();
		$dienst->schluesselSetzen($alt);
		$verbucht = $this->aufrufe[0]['felder']['nonce'];
		$this->assertSame($verbucht, $this->ablage[Speicher::KETTE][0]);
		// Shop hat getauscht: die Hintergrundprüfung mit dem alten Schlüssel bekommt „unbekannt“
		$this->serverLehntAb('unbekannt');
		$this->jetzt += 61;
		[$dienst] = $this->dienst();
		$dienst->pruefen(true);
		$this->assertSame($verbucht, $this->ablage[Speicher::KETTE][0], '„unbekannt“ ändert den Kettenwert nicht');
		// Admin trägt den neuen Schlüssel ein
		$this->server = fn (string $endpunkt, array $felder): array => $this->standardAntwort($endpunkt, $felder);
		$neu = $this->kaufSchluessel();
		$this->assertNotSame($alt, $neu);
		$this->jetzt += 61;
		[$dienst, $lizenz] = $this->dienst();
		$dienst->schluesselSetzen($neu);
		$f = end($this->aufrufe)['felder'];
		$this->assertSame($neu, $f['schluessel']);
		$this->assertSame($verbucht, $f['vorher'], 'neuer Schlüssel, alte Kette');
		$this->assertSame(Zustand::Aktiv, $lizenz->zustand());
		$this->assertSame($f['nonce'], $this->ablage[Speicher::KETTE][0]);
	}

	/** Entfernen löscht auch den Kettenwert: Ein danach eingetragener Schlüssel beginnt ohne Kette. */
	public function testEntfernenLoeschtDenKettenwert(): void {
		[$dienst] = $this->dienst();
		$dienst->schluesselSetzen($this->kaufSchluessel());
		$dienst->entfernen();
		$this->assertArrayNotHasKey(Speicher::KETTE, $this->ablage);
		[$dienst] = $this->dienst();
		$dienst->schluesselSetzen($this->kaufSchluessel());
		$this->assertArrayNotHasKey('vorher', end($this->aufrufe)['felder']);
	}

	/**
	 * Nach dem Update von einem Stand ohne Nonce-Liste: Plus bleibt aus (eine eingespielte Antwort schaltet nichts frei),
	 * aber die Seite zeigt „wird geprüft“ und stößt die Prüfung sofort an – nicht erst der Job nach bis zu 6 Stunden.
	 */
	public function testNachDemUpdateWirdGeprueftUndSofortGeprueft(): void {
		[$dienst] = $this->dienst();
		$dienst->schluesselSetzen($this->kaufSchluessel());
		unset($this->ablage[Speicher::GESENDET], $this->ablage[Speicher::KETTE]); // Stand der alten App-Version
		$this->jetzt += 3600;
		$lizenz = $this->lizenz();
		$this->assertSame(Zustand::Abgelaufen, $lizenz->zustand());
		$this->assertSame('wird_geprueft', $lizenz->hinweis());
		$aufrufe = count($this->aufrufe);
		[$dienst] = $this->dienst();
		$admin = $this->uebersicht($dienst)->fuerAdmin();
		$this->assertSame($aufrufe + 1, count($this->aufrufe), 'eine Prüfung beim Seitenaufruf');
		$this->assertSame('aktiv', $admin['zustand']);
		$this->assertNull($admin['hinweis']);
		$this->assertSame('aktiv', $this->uebersicht($dienst)->fuerAlle()['zustand']);
		$this->assertSame($aufrufe + 1, count($this->aufrufe), 'danach keine weitere');
	}

	/** Server nicht erreichbar: höchstens eine Prüfung je Minute aus Seitenaufrufen, nie eine Ausnahme. */
	public function testNachDemUpdateServerWegHoechstensEinmalJeMinute(): void {
		[$dienst] = $this->dienst();
		$dienst->schluesselSetzen($this->kaufSchluessel());
		unset($this->ablage[Speicher::GESENDET], $this->ablage[Speicher::KETTE]);
		$this->serverWirft('netz');
		$this->jetzt += 3600;
		$aufrufe = count($this->aufrufe);
		[$dienst] = $this->dienst();
		for ($i = 0; $i < 5; $i++) {
			$this->assertSame('abgelaufen', $this->uebersicht($dienst)->fuerAlle()['zustand']);
			$this->jetzt += 10;
		}
		$this->assertSame($aufrufe + 1, count($this->aufrufe));
		$this->jetzt += 61;
		$this->uebersicht($dienst)->fuerAdmin();
		$this->assertSame($aufrufe + 2, count($this->aufrufe));
	}

	/** Eine von außen eingespielte Antwort (Nonce-Liste vorhanden, Nonce fremd) bleibt „speicher_ungueltig“, ohne Sofortprüfung. */
	public function testFremdeAntwortBleibtUngueltig(): void {
		[$dienst] = $this->dienst();
		$dienst->schluesselSetzen($this->kaufSchluessel());
		$this->ablage[Speicher::GESENDET] = [json_encode(['AAAAAAAAAAAAAAAAAAAAAA'])];
		$lizenz = $this->lizenz();
		$this->assertSame('speicher_ungueltig', $lizenz->hinweis());
		$aufrufe = count($this->aufrufe);
		[$dienst] = $this->dienst();
		$this->uebersicht($dienst)->fuerAdmin();
		$this->assertSame($aufrufe, count($this->aufrufe));
	}
}
