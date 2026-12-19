<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Tests\Unit\Plus;

use OCA\MailArchiv\Plus\Hinweise;
use PHPUnit\Framework\TestCase;

/**
 * Test- und Bewertungskarte (Beschluss Reichweite 19.12.): Die Zahlen im Satz „Im Test …“ müssen zum Lizenzserver
 * passen, und gezählt werden nur Tabellen, die es wirklich gibt.
 */
class HinweiseTest extends TestCase {
	private function appEintrag(): string {
		$datei = __DIR__ . '/../../../../../lizenz-server/src/config/lizenz.php';
		if (!is_file($datei)) {
			self::markTestSkipped('lizenz-server nicht im Arbeitsbaum');
		}
		$text = (string)file_get_contents($datei);
		$start = strpos($text, "\n        'mailarchiv' => [");
		self::assertNotFalse($start, 'App im Katalog');
		$ende = strpos($text, "\n        ],", $start);
		return substr($text, $start, ($ende === false ? strlen($text) : $ende) - $start);
	}

	public function testPlaetzeImTestWieLizenzserver(): void {
		self::assertSame(1, preg_match("/'stufen' => \\[[^\\]]*'test' => (\\d+)\\]/", $this->appEintrag(), $m));
		$quelle = (string)file_get_contents(__DIR__ . '/../../../lib/Plus/Funktionen.php');
		self::assertSame(1, preg_match("/'test' => (\\d+),/", $quelle, $app));
		self::assertSame((int)$m[1], (int)$app[1]);
	}

	public function testDateiarchivImTestWieLizenzserver(): void {
		self::assertSame(1, preg_match("/'zusaetze' => \\[[^\\]]*'test' => (\\d+)\\]/", $this->appEintrag(), $m));
		self::assertSame(Hinweise::TEST_GB, (int)$m[1]);
		self::assertSame(['gb' => Hinweise::TEST_GB], (new Hinweise())->imTestWerte());
	}

	public function testTabellenGibtEsInDenMigrationen(): void {
		$migrationen = '';
		foreach (glob(__DIR__ . '/../../../lib/Migration/*.php') ?: [] as $f) {
			$migrationen .= (string)file_get_contents($f);
		}
		$h = (new \ReflectionClass(Hinweise::class))->newInstanceWithoutConstructor();
		self::assertNotSame([], $h->nutzungsTabellen());
		foreach ($h->nutzungsTabellen() as $t) {
			self::assertStringContainsString("'" . $t . "'", $migrationen, $t);
		}
		self::assertGreaterThan(0, $h->schwelleTest());
		self::assertGreaterThan($h->schwelleTest(), $h->schwelleBewertung());
	}
}
