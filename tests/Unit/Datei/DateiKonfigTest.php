<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Tests\Unit\Datei;

use OCA\MailArchiv\Controller\DateiController;
use OCA\MailArchiv\Datei\DateiAuftrag;
use OCA\MailArchiv\Datei\DateiKonfig;
use PHPUnit\Framework\TestCase;

/**
 * Eingangsordner (Pfad und Nutzer aus der Eingabe), hochgeladene Dateien und leere Nutzer.
 */
class DateiKonfigTest extends TestCase {
	public function testPfad(): void {
		$this->assertSame('Buchhaltung/Eingang', DateiKonfig::pfad(' /Buchhaltung//Eingang/ '));
		$this->assertSame('Buchhaltung/Eingang', DateiKonfig::pfad('Buchhaltung\\Eingang'));
		$this->assertSame('a/b', DateiKonfig::pfad('./a/./b'));
		$this->assertNull(DateiKonfig::pfad('Buchhaltung/../../fremd'));
		$this->assertNull(DateiKonfig::pfad('..'));
		$this->assertNull(DateiKonfig::pfad('/'), 'alle Dateien des Nutzers ist zu breit');
		$this->assertNull(DateiKonfig::pfad(''));
		$this->assertNull(DateiKonfig::pfad("a\x00b"));
		$this->assertNull(DateiKonfig::pfad(str_repeat('a', 501)));
	}

	public function testOrdnerLesen(): void {
		$this->assertSame(['nutzer' => 'alex', 'pfad' => 'Belege', 'art' => 'beleg'], DateiKonfig::ordnerLesen(['nutzer' => ' alex ', 'pfad' => 'Belege/', 'art' => 'beleg']));
		$this->assertSame('auto', DateiKonfig::ordnerLesen(['nutzer' => 'alex', 'pfad' => 'Belege'])['art'] ?? null);
		$this->assertNull(DateiKonfig::ordnerLesen(['nutzer' => '', 'pfad' => 'Belege']));
		$this->assertNull(DateiKonfig::ordnerLesen(['nutzer' => 'a/b', 'pfad' => 'Belege']), 'Nutzer mit Schrägstrich');
		$this->assertNull(DateiKonfig::ordnerLesen(['nutzer' => 'alex', 'pfad' => '../x']));
		$this->assertNull(DateiKonfig::ordnerLesen(['nutzer' => 'alex', 'pfad' => 'Belege', 'art' => 'geheim']));
		$this->assertNull(DateiKonfig::ordnerLesen(['nutzer' => str_repeat('n', 65), 'pfad' => 'Belege']));
		$this->assertNull(DateiKonfig::ordnerLesen(['nutzer' => ['alex'], 'pfad' => 'Belege']));
	}

	public function testHochgeladenOhneEchtenUpload(): void {
		// Nur echte Uploads (is_uploaded_file) zählen: ein untergeschobener Pfad auf dem Server wird ignoriert
		$this->assertSame([], DateiController::hochgeladen(null));
		$this->assertSame([], DateiController::hochgeladen(['name' => 'x']));
		$this->assertSame([], DateiController::hochgeladen(['tmp_name' => '/etc/passwd', 'name' => 'p', 'error' => UPLOAD_ERR_OK]));
		$this->assertSame([], DateiController::hochgeladen(['tmp_name' => ['/etc/passwd', ''], 'name' => ['a', 'b'], 'error' => [0, 0]]));
		$this->assertSame([], DateiController::hochgeladen(['tmp_name' => '/tmp/x', 'error' => UPLOAD_ERR_PARTIAL]));
	}

	public function testLeer(): void {
		$this->assertTrue(DateiAuftrag::leer(null));
		$this->assertTrue(DateiAuftrag::leer(''));
		$this->assertFalse(DateiAuftrag::leer('alex'));
	}
}
