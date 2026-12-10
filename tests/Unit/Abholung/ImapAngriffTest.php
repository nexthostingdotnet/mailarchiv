<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Tests\Unit\Abholung;

use OCA\MailArchiv\Abholung\ImapFehler;
use OCA\MailArchiv\Abholung\ImapVerbindung;
use PHPUnit\Framework\TestCase;

/**
 * Sicherheit-2 Nr. 48, 49, 50: Angriffe eines bösartigen Servers gegen den IMAP-Client, nachgestellt mit einem echten
 * Socket-Server auf 127.0.0.1 (falscher-imap-server.php).
 */
class ImapAngriffTest extends TestCase {
	/** @var resource|null */
	private $prozess = null;

	protected function tearDown(): void {
		if (is_resource($this->prozess)) {
			proc_terminate($this->prozess);
			proc_close($this->prozess);
		}
	}

	private function server(string $szenario): int {
		$this->prozess = proc_open([PHP_BINARY, __DIR__ . '/falscher-imap-server.php', $szenario], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $rohre);
		$this->assertIsResource($this->prozess);
		$port = (int)trim((string)fgets($rohre[1]));
		$this->assertGreaterThan(0, $port);
		return $port;
	}

	private function fehlerCode(callable $f): ImapFehler {
		try {
			$f();
		} catch (ImapFehler $e) {
			return $e;
		}
		$this->fail('keine ImapFehler-Ausnahme');
	}

	/** Nr. 49: Antwort eines fremden Dienstes (Erkundung interner Dienste) wird nicht zurückgegeben. */
	public function testFremderDienstVerraetSeineAntwortNicht(): void {
		$port = $this->server('http');
		$e = $this->fehlerCode(fn () => (new ImapVerbindung('', 10))->verbinden('127.0.0.1', $port, 'starttls', '127.0.0.1'));
		$this->assertSame('gruss', $e->getMessage());
		$this->assertSame('', $e->serverText());
	}

	/** Nr. 48: Klartext, der nach „OK“ zu STARTTLS schon im Puffer liegt, führt zum Abbruch statt zum Einschleusen. */
	public function testStarttlsMitEingeschleustemKlartext(): void {
		$port = $this->server('starttls');
		$e = $this->fehlerCode(fn () => (new ImapVerbindung('', 10))->verbinden('127.0.0.1', $port, 'starttls', '127.0.0.1'));
		$this->assertSame('tls', $e->getMessage());
	}

	/** Nr. 50: Eine endlose Zeile füllt nicht den Speicher. */
	public function testEndloseZeile(): void {
		$port = $this->server('zeile');
		$e = $this->fehlerCode(fn () => (new ImapVerbindung('', 10))->verbinden('127.0.0.1', $port, 'starttls', '127.0.0.1'));
		$this->assertSame('zeile_zu_lang', $e->getMessage());
	}

	/** Nr. 50: Der Server schickt mehr, als die App annimmt – Abbruch vor dem Lesen, nicht erst nach 50 MB. */
	public function testLiteralGroesserAlsErlaubt(): void {
		$port = $this->server('literal');
		$v = new ImapVerbindung('', 10);
		$sock = stream_socket_client('tcp://127.0.0.1:' . $port, $nr, $text, 10);
		$this->assertIsResource($sock);
		(new \ReflectionProperty(ImapVerbindung::class, 'sock'))->setValue($v, $sock);
		$gelesen = 0;
		$e = $this->fehlerCode(fn () => $v->roh(1, function (string $t) use (&$gelesen): void {
			$gelesen += strlen($t);
		}, 1024 * 1024));
		$this->assertSame('zu_gross', $e->getMessage());
		$this->assertSame(0, $gelesen);
	}
}
