<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Tests\Unit\Service;

use OCA\MailArchiv\Service\AuftragService;
use PHPUnit\Framework\TestCase;

/**
 * Import-Aufträge in der Oberfläche (Prüfbericht 20.12., W10): `fortschritt` zählt Nachrichten, die Spalte `gesamt`
 * hält die Dateigröße in Byte. Beides darf nicht als Bruch erscheinen, sonst steht „erledigt (0 %)“.
 */
class AuftragAnzeigeTest extends TestCase {
	public function testGesamtIstNichtDieDateigroesse(): void {
		$a = AuftragService::ausZeile([
			'id' => '7', 'art' => 'import', 'zustand' => 'fertig', 'fortschritt' => '1', 'gesamt' => '338',
			'parameter' => '{"postfach":2,"pfad":"/Muster.eml","name":"Muster.eml"}', 'ergebnis' => '{"neu":1,"bekannt":0,"uebersprungen":0}',
			'von' => 'kim', 'erstellt' => '100', 'fertig' => '120',
		]);
		// Nachrichtenzahl unbekannt: kein Wert, mit dem sich ein Prozentwert ausrechnen ließe
		$this->assertNull($a['gesamt']);
		$this->assertSame(338, $a['bytes']);
		$this->assertSame(1, $a['fortschritt']);
		$this->assertSame('Muster.eml', $a['name']);
		$this->assertSame(['neu' => 1, 'bekannt' => 0, 'uebersprungen' => 0], $a['ergebnis']);
	}

	public function testErgebnisDerAbschnitteWirdZusammengezaehlt(): void {
		$erst = AuftragService::summiere([], ['neu' => 3, 'bekannt' => 1, 'uebersprungen' => 0]);
		$this->assertSame(['neu' => 3, 'bekannt' => 1, 'uebersprungen' => 0], $erst);
		$zweit = AuftragService::summiere($erst, ['neu' => 2, 'bekannt' => 0, 'uebersprungen' => 4]);
		$this->assertSame(['neu' => 5, 'bekannt' => 1, 'uebersprungen' => 4], $zweit);
	}
}
