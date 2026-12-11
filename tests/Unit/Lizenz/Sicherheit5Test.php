<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.1.0 – erzeugt aus pakete/lizenz/tests/Sicherheit5Test.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Tests\Unit\Lizenz;

use OCA\MailArchiv\Lizenz\Speicher;
use OCA\MailArchiv\Lizenz\Zustand;

/**
 * Prüfung Sicherheit-5, App-Seite (Befund 119): Nach „instanz_belegt“ fragt die App einmal nach einer Stunde erneut,
 * statt Plus 24 bis 30 Stunden aus zu lassen. Höchstens einmal je 24 Stunden.
 */
class Sicherheit5Test extends LizenzTestCase {
	public function testNachInstanzBelegtEinmalNachEinerStundeErneut(): void {
		[$dienst] = $this->dienst();
		$dienst->schluesselSetzen($this->kaufSchluessel());
		// Tagesprüfung bekommt „instanz_belegt“ (eine verlorene Antwort zur falschen Zeit)
		$this->serverLehntAb('instanz_belegt');
		$this->jetzt += 31 * 3600;
		[$dienst] = $this->dienst();
		$dienst->stuendlich();
		$belegt = count($this->aufrufe);
		$this->assertSame('instanz_belegt', $this->lizenz()->grund());
		// der Job läuft jede Stunde: nach 30 Minuten nichts, nach einer Stunde genau eine Nachprüfung
		$this->server = fn (string $endpunkt, array $felder): array => $this->standardAntwort($endpunkt, $felder);
		$this->jetzt += 1800;
		[$dienst] = $this->dienst();
		$dienst->stuendlich();
		$this->assertSame($belegt, count($this->aufrufe), 'nicht vor einer Stunde');
		$this->jetzt += 1800;
		[$dienst, $lizenz] = $this->dienst();
		$dienst->stuendlich();
		$this->assertSame($belegt + 1, count($this->aufrufe), 'eine Nachprüfung nach einer Stunde');
		$this->assertSame(Zustand::Aktiv, $lizenz->zustand(), 'Plus wieder an');
		$this->assertArrayHasKey(Speicher::BELEGT_NACHGEPRUEFT, $this->ablage);
	}

	/** Eine gesperrte Kopie fragt dadurch nicht stündlich: nach der einen Nachprüfung wieder der Tagestakt. */
	public function testGesperrteKopieFragtNichtStuendlich(): void {
		[$dienst] = $this->dienst();
		$dienst->schluesselSetzen($this->kaufSchluessel());
		$this->serverLehntAb('instanz_belegt');
		$this->jetzt += 31 * 3600;
		[$dienst] = $this->dienst();
		$dienst->stuendlich();
		$start = count($this->aufrufe);
		for ($h = 1; $h <= 23; $h++) {
			$this->jetzt += 3600;
			[$dienst] = $this->dienst();
			$dienst->stuendlich();
		}
		$this->assertSame($start + 1, count($this->aufrufe), 'in 23 Stunden genau eine Nachprüfung');
	}

	/** Andere Gründe (abgelaufen, gesperrt) lösen keine Nachprüfung aus. */
	public function testNurBeiInstanzBelegt(): void {
		[$dienst] = $this->dienst();
		$dienst->schluesselSetzen($this->kaufSchluessel());
		$this->serverLehntAb('abgelaufen');
		$this->jetzt += 31 * 3600;
		[$dienst] = $this->dienst();
		$dienst->stuendlich();
		$start = count($this->aufrufe);
		$this->jetzt += 2 * 3600;
		[$dienst] = $this->dienst();
		$dienst->stuendlich();
		$this->assertSame($start, count($this->aufrufe));
	}

	/** Der Job läuft jetzt stündlich, ein gestörter Server bekommt trotzdem höchstens alle 6 Stunden eine Anfrage. */
	public function testNachFehlschlagWeiterHoechstensAlleSechsStunden(): void {
		[$dienst] = $this->dienst();
		$dienst->schluesselSetzen($this->kaufSchluessel());
		$this->serverWirft('netz');
		$this->jetzt += 31 * 3600;
		$start = count($this->aufrufe);
		for ($h = 0; $h < 12; $h++) {
			[$dienst] = $this->dienst();
			$dienst->stuendlich();
			$this->jetzt += 3600;
		}
		$this->assertSame($start + 2, count($this->aufrufe), 'in 12 Stunden zwei Versuche');
	}
}
