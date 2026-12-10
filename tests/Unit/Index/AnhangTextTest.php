<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Tests\Unit\Index;

use OCA\MailArchiv\Index\AnhangText;
use PHPUnit\Framework\TestCase;

/**
 * Text aus Anhängen für die Volltextsuche: Text/HTML direkt, Office-Dateien als ZIP mit XML, Grenzen und Fehler.
 */
class AnhangTextTest extends TestCase {
	private string $ordner;

	protected function setUp(): void {
		$this->ordner = sys_get_temp_dir() . '/ma-anhangtext-' . bin2hex(random_bytes(6));
		mkdir($this->ordner);
	}

	protected function tearDown(): void {
		foreach (glob($this->ordner . '/*') ?: [] as $f) {
			unlink($f);
		}
		rmdir($this->ordner);
	}

	/** @param array<string, string> $dateien */
	private function zip(array $dateien): string {
		$pfad = $this->ordner . '/bau.zip';
		$z = new \ZipArchive();
		$this->assertTrue($z->open($pfad, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
		foreach ($dateien as $name => $inhalt) {
			$z->addFromString($name, $inhalt);
		}
		$z->close();
		$daten = (string)file_get_contents($pfad);
		unlink($pfad);
		return $daten;
	}

	public function testLeerUndZuGross(): void {
		$this->assertNull(AnhangText::text('text/plain', 'a.txt', ''));
		$this->assertNull(AnhangText::text('text/plain', 'a.txt', str_repeat('a', AnhangText::MAX + 1)));
	}

	public function testText(): void {
		$this->assertSame('Grüße aus Köln', AnhangText::text('text/plain', 'a.txt', 'Grüße aus Köln'));
		$this->assertSame('a;b', AnhangText::text('application/octet-stream', 'liste.CSV', 'a;b'));
	}

	public function testTextWirdBereinigtUndGekuerzt(): void {
		$t = AnhangText::text('text/plain', 'a.txt', "ok \xff" . str_repeat('x', 3 * 1024 * 1024));
		$this->assertNotNull($t);
		$this->assertTrue(mb_check_encoding($t, 'UTF-8'));
		$this->assertLessThanOrEqual(2 * 1024 * 1024 + 4, strlen($t));
	}

	public function testHtml(): void {
		$this->assertSame("Titel\nText & mehr", AnhangText::text('text/html', 'seite.htm', '<h1>Titel</h1><p>Text &amp; mehr</p><script>x()</script>'));
	}

	public function testUnbekannterTyp(): void {
		$this->assertNull(AnhangText::text('application/octet-stream', 'programm.exe', 'MZ...'));
		$this->assertNull(AnhangText::text('image/png', 'bild.png', "\x89PNG"));
	}

	public function testDocx(): void {
		$daten = $this->zip([
			'[Content_Types].xml' => '<Types/>',
			'word/document.xml' => '<w:document><w:body><w:p><w:r><w:t>Rechnung Nr. 4711</w:t></w:r></w:p><w:p><w:r><w:t>Betrag &amp; Steuer</w:t></w:r></w:p></w:body></w:document>',
			'word/styles.xml' => '<w:styles><w:t>nicht indizieren</w:t></w:styles>',
		]);
		$t = AnhangText::text('application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'Brief.docx', $daten, $this->ordner);
		$this->assertNotNull($t);
		$this->assertStringContainsString('Rechnung Nr. 4711', $t);
		$this->assertStringContainsString('Betrag & Steuer', $t);
		$this->assertStringNotContainsString('nicht indizieren', $t);
		$this->assertSame([], glob($this->ordner . '/*'), 'Zwischendatei wird gelöscht');
	}

	public function testPptxNimmtAlleFolien(): void {
		$daten = $this->zip([
			'ppt/slides/slide1.xml' => '<p:sld><a:p><a:t>Folie eins</a:t></a:p></p:sld>',
			'ppt/slides/slide2.xml' => '<p:sld><a:p><a:t>Folie zwei</a:t></a:p></p:sld>',
			'ppt/slides/_rels/slide1.xml.rels' => '<Relationships>geheim</Relationships>',
		]);
		$t = (string)AnhangText::text('application/octet-stream', 'vortrag.pptx', $daten, $this->ordner);
		$this->assertStringContainsString('Folie eins', $t);
		$this->assertStringContainsString('Folie zwei', $t);
	}

	public function testOdt(): void {
		$daten = $this->zip(['content.xml' => '<office:document-content><text:h>Überschrift</text:h><text:p>Absatz</text:p></office:document-content>']);
		$t = (string)AnhangText::text('application/vnd.oasis.opendocument.text', 'notiz.odt', $daten, $this->ordner);
		$this->assertStringContainsString('Überschrift', $t);
		$this->assertStringContainsString('Absatz', $t);
	}

	public function testKaputtesZipErgibtNull(): void {
		$this->assertNull(AnhangText::text('application/octet-stream', 'kaputt.docx', 'PK kein zip', $this->ordner));
		$this->assertSame([], glob($this->ordner . '/*'));
	}

	public function testKaputtesPdfErgibtNull(): void {
		$this->assertNull(AnhangText::text('application/pdf', 'kaputt.pdf', '%PDF-1.4 abgeschnitten'));
		$this->assertNull(AnhangText::text('application/pdf', 'gross.pdf', str_repeat('a', AnhangText::MAX_PDF + 1)));
	}
}
