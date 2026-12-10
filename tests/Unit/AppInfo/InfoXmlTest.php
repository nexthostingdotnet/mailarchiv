<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Tests\Unit\AppInfo;

use OCA\MailArchiv\AppInfo\Application;
use PHPUnit\Framework\TestCase;

class InfoXmlTest extends TestCase {
	private \SimpleXMLElement $info;

	protected function setUp(): void {
		$xml = simplexml_load_file(__DIR__ . '/../../../appinfo/info.xml');
		$this->assertNotFalse($xml);
		$this->info = $xml;
	}

	public function testIdUndNamespacePassenZurKlasse(): void {
		$this->assertSame(Application::APP_ID, (string)$this->info->id);
		$this->assertSame('MailArchiv', (string)$this->info->namespace);
	}

	public function testZielversionen(): void {
		$nc = $this->info->dependencies->nextcloud;
		$this->assertSame('34', (string)$nc['min-version']);
		$this->assertSame('35', (string)$nc['max-version']);
		$this->assertSame('8.2', (string)$this->info->dependencies->php['min-version']);
	}

	public function testVersionGleichPackageJson(): void {
		$pkg = json_decode((string)file_get_contents(__DIR__ . '/../../../package.json'), true);
		$this->assertSame((string)$this->info->version, $pkg['version']);
	}

	public function testKeinNextcloudImNamen(): void {
		$this->assertStringNotContainsStringIgnoringCase('nextcloud', (string)$this->info->name);
	}

	public function testBeschreibungNenntDatenuebertragung(): void {
		$text = (string)$this->info->description;
		$this->assertStringContainsString('Without a key and without a trial this app sends nothing to us.', $text);
		$this->assertStringContainsString('lizenz.nexthosting.net', $text);
	}
}
