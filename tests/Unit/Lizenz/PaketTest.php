<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.5.1 – erzeugt aus pakete/lizenz/tests/PaketTest.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Tests\Unit\Lizenz;

use OCA\MailArchiv\Lizenz\Paket;
use PHPUnit\Framework\TestCase;

/** Erik 18.12.: „Plus kaufen“ zeigte bei vier Apps auf eine 404-Seite (/apps/<app-id> statt der Shop-Adresse). */
class PaketTest extends TestCase {
	public function testShopSeiteJeApp(): void {
		$erwartet = [
			'meldestelle' => 'https://nexthosting.net/apps/meldestelle',
			'erechnung' => 'https://nexthosting.net/apps/e-rechnung',
			'mailarchiv' => 'https://nexthosting.net/apps/mail-archiv',
			'nis2cockpit' => 'https://nexthosting.net/apps/nis2-cockpit',
			'unterweisung' => 'https://nexthosting.net/apps/unterweisungen',
		];
		$this->assertSame($erwartet[Paket::APP_ID] ?? 'https://nexthosting.net/apps/' . Paket::APP_ID, Paket::shopSeite());
	}
}
