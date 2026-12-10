<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.0.0 – erzeugt aus pakete/lizenz/tests/ClientTest.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Tests\Unit\Lizenz;

use OCA\MailArchiv\Lizenz\Client;
use OCA\MailArchiv\Lizenz\LizenzFehler;
use OCA\MailArchiv\Lizenz\Paket;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;

class ClientTest extends LizenzTestCase {
	/** @var list<array{url: string, optionen: array<string, mixed>}> */
	private array $posts = [];
	private int $status = 200;
	private mixed $koerper = '{"kid":"a","daten":"b","signatur":"c"}';
	private ?\Throwable $wurf = null;

	private function echterClient(): Client {
		$antwort = $this->createMock(IResponse::class);
		$antwort->method('getStatusCode')->willReturnCallback(fn (): int => $this->status);
		$antwort->method('getBody')->willReturnCallback(fn (): mixed => $this->koerper);
		$http = $this->createMock(IClient::class);
		$http->method('post')->willReturnCallback(function (string $url, array $optionen) use ($antwort): IResponse {
			$this->posts[] = ['url' => $url, 'optionen' => $optionen];
			if ($this->wurf !== null) {
				throw $this->wurf;
			}
			return $antwort;
		});
		$dienst = $this->createMock(IClientService::class);
		$dienst->method('newClient')->willReturn($http);
		return new Client($dienst, $this->config());
	}

	private function fehler(Client $c): string {
		try {
			$c->senden('pruefen', ['v' => 1]);
		} catch (LizenzFehler $e) {
			return $e->grund . ($e->detail !== '' ? ':' . $e->detail : '');
		}
		return 'kein Fehler';
	}

	public function testStandardOptionen(): void {
		unset($this->system['nh_lizenz']);
		$c = $this->echterClient();
		$this->assertSame(['kid' => 'a', 'daten' => 'b', 'signatur' => 'c'], $c->senden('pruefen', ['v' => 1, 'app' => 'x']));
		$p = $this->posts[0];
		$this->assertSame(Paket::SERVER . 'pruefen', $p['url']);
		$this->assertStringStartsWith('https://lizenz.nexthosting.net/', $p['url']);
		$this->assertFalse($p['optionen']['allow_redirects']);
		$this->assertFalse($p['optionen']['http_errors']);
		$this->assertSame(10, $p['optionen']['timeout']);
		$this->assertSame('{"v":1,"app":"x"}', $p['optionen']['body']);
		$this->assertArrayNotHasKey('nextcloud', $p['optionen'], 'lokale Adressen nur im Testmodus');
		$this->assertArrayNotHasKey('verify', $p['optionen'], 'TLS-Prüfung bleibt an');
		$this->assertSame('lizenz.nexthosting.net', $c->zielHost());
	}

	public function testNurBekannteEndpunkte(): void {
		$c = $this->echterClient();
		$this->expectException(\InvalidArgumentException::class);
		$c->senden('../intern/lizenz-setzen', []);
	}

	public function testTestAdresseNurAusConfigPhp(): void {
		$this->system['nh_lizenz'] = ['test_url' => 'http://127.0.0.1:8110/'];
		$c = $this->echterClient();
		$c->senden('test', ['v' => 1]);
		$this->assertSame('http://127.0.0.1:8110/api/v1/test', $this->posts[0]['url']);
		$this->assertSame(['allow_local_address' => true], $this->posts[0]['optionen']['nextcloud']);
		$this->system['nh_lizenz'] = ['test_url' => 'javascript:alert(1)'];
		$this->assertSame(Paket::SERVER, $this->echterClient()->basis());
		$this->system['nh_lizenz'] = ['test_url' => 'http://a.example/?x=1'];
		$this->assertSame(Paket::SERVER, $this->echterClient()->basis());
	}

	public function testStatuscodes(): void {
		$c = $this->echterClient();
		$this->status = 429;
		$this->assertSame('server_429', $this->fehler($c));
		$this->status = 503;
		$this->assertSame('server_5xx:503', $this->fehler($c));
		$this->status = 302;
		$this->assertSame('server_antwort:HTTP 302', $this->fehler($c));
		$this->status = 404;
		$this->assertSame('server_antwort:HTTP 404', $this->fehler($c));
	}

	public function testNetzfehler(): void {
		$c = $this->echterClient();
		$this->wurf = new \RuntimeException('cURL error 28: Operation timed out https://lizenz.nexthosting.net');
		$this->assertSame('netz:RuntimeException', $this->fehler($c), 'keine Fehlermeldung mit Adresse oder Inhalt weitergeben');
	}

	public function testGroesseUndInhalt(): void {
		$c = $this->echterClient();
		$this->koerper = str_repeat('x', Paket::MAX_ANTWORT_BYTES + 1);
		$this->assertSame('server_antwort:zu groß', $this->fehler($c));
		$strom = fopen('php://memory', 'r+');
		fwrite($strom, '{"a":' . str_repeat(' ', 20000) . '1}');
		rewind($strom);
		$this->koerper = $strom;
		$this->assertSame('server_antwort:zu groß', $this->fehler($c));
		$strom = fopen('php://memory', 'r+');
		fwrite($strom, '{"kid":"k"}');
		rewind($strom);
		$this->koerper = $strom;
		$this->assertSame(['kid' => 'k'], $c->senden('pruefen', []));
		$this->koerper = 'kein json';
		$this->assertSame('server_antwort:kein JSON', $this->fehler($c));
		$this->koerper = '"text"';
		$this->assertSame('server_antwort:kein Objekt', $this->fehler($c));
		$this->koerper = str_repeat('[', 20) . str_repeat(']', 20);
		$this->assertSame('server_antwort:kein JSON', $this->fehler($c), 'zu tief verschachtelt');
	}
}
