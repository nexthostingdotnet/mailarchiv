<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Tests\Unit\Zeitstempel;

use OCA\MailArchiv\Lizenz\Lizenz;
use OCA\MailArchiv\Service\Konfig;
use OCA\MailArchiv\Service\ProtokollService;
use OCA\MailArchiv\Zeitstempel\ZeitstempelService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IAppConfig;
use OCP\IDBConnection;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Einstellungen und Abruf ohne Datenbank: Was geht hinaus, wann wird nichts gespeichert. Der gelungene Weg bis in die
 * Datenbank braucht eine Stelle mit Schlüssel und läuft im Ende-zu-Ende-Test.
 */
final class ZeitstempelServiceTest extends TestCase {
	/** @var array<string, mixed> */
	private array $werte = [];
	/** @var list<array{string, array<string, mixed>}> */
	private array $posts = [];
	private IDBConnection&MockObject $db;
	private ProtokollService&MockObject $protokoll;

	private function service(bool $plus = true, ?\Closure $antwort = null, bool $lokal = false): ZeitstempelService {
		$c = $this->createMock(IAppConfig::class);
		$c->method('getValueBool')->willReturnCallback(fn (string $a, string $k, bool $d = false): bool => (bool)($this->werte[$k] ?? $d));
		$c->method('getValueString')->willReturnCallback(fn (string $a, string $k, string $d = ''): string => (string)($this->werte[$k] ?? $d));
		$c->method('getValueInt')->willReturnCallback(fn (string $a, string $k, int $d = 0): int => (int)($this->werte[$k] ?? $d));
		$c->method('setValueBool')->willReturnCallback(function (string $a, string $k, bool $v): bool {
			$this->werte[$k] = $v;
			return true;
		});
		$c->method('setValueString')->willReturnCallback(function (string $a, string $k, string $v): bool {
			$this->werte[$k] = $v;
			return true;
		});
		$c->method('setValueInt')->willReturnCallback(function (string $a, string $k, int $v): bool {
			$this->werte[$k] = $v;
			return true;
		});
		$c->method('deleteKey')->willReturnCallback(function (string $a, string $k): void {
			unset($this->werte[$k]);
		});
		$lizenz = $this->createMock(Lizenz::class);
		$lizenz->method('hat')->willReturnCallback(fn (string $f): bool => $plus && $f === 'zeitstempel');
		$konfig = $this->createMock(Konfig::class);
		$konfig->method('lokaleServerErlaubt')->willReturn($lokal);
		$client = $this->createMock(IClient::class);
		$client->method('post')->willReturnCallback(function (string $url, array $o) use ($antwort): IResponse {
			$this->posts[] = [$url, $o];
			if ($antwort === null) {
				throw new \RuntimeException('kein Netz');
			}
			return $antwort($o);
		});
		$clients = $this->createMock(IClientService::class);
		$clients->method('newClient')->willReturn($client);
		$zeit = $this->createMock(ITimeFactory::class);
		$zeit->method('getTime')->willReturn(1797882016);
		$this->db = $this->createMock(IDBConnection::class);
		$this->protokoll = $this->createMock(ProtokollService::class);
		return new ZeitstempelService($this->db, $c, $clients, $lizenz, $konfig, $this->protokoll, $zeit);
	}

	private static function datei(string $name): string {
		return (string)file_get_contents(__DIR__ . '/daten/' . $name);
	}

	private static function antwort(int $status, string $text): \Closure {
		return function () use ($status, $text): IResponse {
			return new class($status, $text) implements IResponse {
				public function __construct(
					private int $s,
					private string $t,
				) {
				}
				public function getBody() {
					return $this->t;
				}
				public function getStatusCode(): int {
					return $this->s;
				}
				public function getHeader(string $key): string {
					return '';
				}
				public function getHeaders(): array {
					return [];
				}
			};
		};
	}

	private function eigeneStelle(): void {
		$this->werte['zeitstempel_url'] = 'https://tsa.example.com/tsr';
		$this->werte['zeitstempel_wurzel'] = self::datei('wurzel.pem.txt');
	}

	public function testOhnePlusGehtNichtsHinaus(): void {
		$s = $this->service(false, self::antwort(200, 'x'));
		$this->eigeneStelle();
		$this->assertFalse($s->moeglich());
		$this->assertNull($s->stempeln('2026-12-21', 5, hash('sha256', 'a')));
		$this->assertSame(0, $s->nachholen());
		$this->assertSame([], $this->posts);
	}

	public function testAusGehtNichtsHinaus(): void {
		$s = $this->service(true, self::antwort(200, 'x'));
		$this->eigeneStelle();
		$this->werte['zeitstempel_an'] = false;
		$this->assertNull($s->stempeln('2026-12-21', 5, hash('sha256', 'a')));
		$this->assertSame([], $this->posts);
	}

	public function testEingebauteStelleIstBereit(): void {
		$s = $this->service(true, self::antwort(200, 'x'));
		$a = $s->anzeige();
		$this->assertSame('timestamp.nexthosting.net', $a['standard']);
		$this->assertSame('timestamp.nexthosting.net', $a['stelle']);
		$this->assertTrue($a['an']);
		$this->assertFalse($a['eigen']);
		$this->assertTrue($a['standard_bereit']);
		$this->assertTrue($s->moeglich());
		$this->assertSame('https://timestamp.nexthosting.net/', $s->stelle()['url']);
	}

	public function testAnfrageEnthaeltNurHashUndNonce(): void {
		$s = $this->service(true, self::antwort(200, self::datei('stempel.tsr')));
		$this->eigeneStelle();
		$kopf = hash('sha256', 'mailarchiv-test');
		$this->db->expects($this->never())->method('getQueryBuilder');
		$this->protokoll->expects($this->never())->method('schreiben');
		// alte Antwort zu anderer Nonce: wird nicht gespeichert (Schutz gegen wiederholte oder fremde Antworten)
		$this->assertNull($s->stempeln('2026-12-21', 5, $kopf));
		$this->assertSame('nonce', $s->letzterFehler());
		$this->assertCount(1, $this->posts);
		[$url, $o] = $this->posts[0];
		$this->assertSame('https://tsa.example.com/tsr', $url);
		$this->assertSame('application/timestamp-query', $o['headers']['Content-Type']);
		$this->assertFalse($o['allow_redirects']);
		$this->assertArrayNotHasKey('nextcloud', $o);
		$body = $o['body'];
		$this->assertIsString($body);
		// SEQ{1, Imprint{sha256, Kopf}, Nonce, certReq}: 32 Byte Hash + Rahmen, sonst nichts
		$this->assertLessThan(80, strlen($body));
		$this->assertStringContainsString((string)hex2bin($kopf), $body);
	}

	public function testLokaleAdresseNurMitFreigabe(): void {
		$s = $this->service(true, self::antwort(200, ''), true);
		$this->eigeneStelle();
		$s->stempeln('2026-12-21', 5, hash('sha256', 'a'));
		$this->assertSame(['allow_local_address' => true], $this->posts[0][1]['nextcloud']);
	}

	public function testFehlerGruende(): void {
		$s = $this->service(true, self::antwort(500, ''));
		$this->eigeneStelle();
		$this->assertNull($s->stempeln('2026-12-21', 5, hash('sha256', 'a')));
		$this->assertSame('http', $s->letzterFehler());

		$s = $this->service(true, null);
		$this->eigeneStelle();
		$this->assertNull($s->stempeln('2026-12-21', 5, hash('sha256', 'a')));
		$this->assertSame('netz', $s->letzterFehler());

		$s = $this->service(true, self::antwort(200, str_repeat('x', 70000)));
		$this->eigeneStelle();
		$this->assertNull($s->stempeln('2026-12-21', 5, hash('sha256', 'a')));
		$this->assertSame('groesse', $s->letzterFehler());
	}

	public function testHoechstensAchtAnfragenAmTag(): void {
		$s = $this->service(true, self::antwort(500, ''));
		$this->eigeneStelle();
		for ($i = 0; $i < 10; $i++) {
			$s->stempeln('2026-12-21', 5, hash('sha256', 'a'));
		}
		$this->assertCount(8, $this->posts);
		$this->assertSame('limit', $s->letzterFehler());
	}

	/** @return array<string, array{bool, ?array<string, string>, bool}> Zeile da, Änderungen am signierten Eintrag (null = keiner), in Ordnung */
	public static function nachpruefung(): array {
		return [
			'unverändert' => [true, [], true],
			'Stempel gelöscht' => [false, [], false],
			'Zeile ohne signierten Eintrag (Token und Wurzel gemeinsam gefälscht)' => [true, null, false],
			'anderer Token als protokolliert' => [true, ['tsr_sha256' => 'x'], false],
			'weder Zeile noch Eintrag' => [false, null, true],
		];
	}

	/** @dataProvider nachpruefung */
	#[\PHPUnit\Framework\Attributes\DataProvider('nachpruefung')]
	public function testNachpruefungGegenDasProtokoll(bool $zeile, ?array $eintrag, bool $ok): void {
		$s = $this->service();
		$kopf = hash('sha256', 'mailarchiv-test');
		$tsr = self::datei('stempel.tsr');
		$zeilen = $zeile ? [['tag' => '2026-12-21', 'kopf_hash' => $kopf, 'stelle' => 'https://tsa.example.com/', 'token' => base64_encode($tsr),
			'wurzel' => self::datei('wurzel.pem.txt'), 'zeit' => 1797882016, 'serien' => '5']] : [];
		$r = $this->createMock(IResult::class);
		$r->method('fetch')->willReturnCallback(function () use (&$zeilen): array|false {
			return array_shift($zeilen) ?? false;
		});
		$qb = $this->createMock(IQueryBuilder::class);
		foreach (['select', 'from', 'orderBy', 'setMaxResults'] as $m) {
			$qb->method($m)->willReturnSelf();
		}
		$qb->method('executeQuery')->willReturn($r);
		$this->db->method('getQueryBuilder')->willReturn($qb);
		$this->protokoll->method('letzteEchte')->willReturn($eintrag === null ? [] : [['seq' => 6, 'zeit' => 1, 'daten' => $eintrag
			+ ['tag' => '2026-12-21', 'kopf_hash' => $kopf, 'tsr_sha256' => hash('sha256', $tsr)]]]);
		// Das Siegel des Tages wurde danach neu gemacht: der Stempel des früheren bleibt ein gültiger Beleg
		$this->assertSame($ok ? [] : ['2026-12-21'], $s->pruefen(['2026-12-21' => hash('sha256', 'neues Siegel')]));
	}

	public function testSetzenPrueftUrlUndWurzel(): void {
		$s = $this->service();
		$this->assertSame(['url'], $s->setzen(['an' => true, 'eigen' => true, 'url' => 'ftp://x', 'wurzel' => self::datei('wurzel.pem.txt')], 'admin'));
		$this->assertSame(['wurzel'], $s->setzen(['an' => true, 'eigen' => true, 'url' => 'https://tsa.example.com/', 'wurzel' => 'kein PEM'], 'admin'));
		$this->assertSame(['wurzel'], $s->setzen(['an' => true, 'eigen' => true, 'url' => 'https://tsa.example.com/'], 'admin'));
		$this->assertSame(['an'], $s->setzen(['an' => 'ja'], 'admin'));
		$this->assertArrayNotHasKey('zeitstempel_url', $this->werte);

		$this->protokoll->expects($this->exactly(2))->method('schreiben')->with('zeitstempel_einstellung', 'admin');
		$this->assertSame([], $s->setzen(['an' => true, 'eigen' => true, 'url' => ' https://tsa.example.com/ ', 'wurzel' => self::datei('wurzel.pem.txt')], 'admin'));
		$this->assertSame('https://tsa.example.com/', $this->werte['zeitstempel_url']);
		$a = $s->anzeige();
		$this->assertTrue($a['eigen']);
		$this->assertSame('tsa.example.com', $a['stelle']);
		$this->assertSame('Test Timestamp Root CA', $a['wurzel_name']);
		// Wurzel leer lassen = unverändert
		$this->assertSame([], $s->setzen(['an' => true, 'eigen' => true, 'url' => 'https://tsa.example.com/', 'wurzel' => ''], 'admin'));
		// zurück zur eingebauten Stelle: eigene Angaben weg
		$this->assertSame([], $s->setzen(['an' => true, 'eigen' => false], 'admin'));
		$this->assertArrayNotHasKey('zeitstempel_url', $this->werte);
		$this->assertArrayNotHasKey('zeitstempel_wurzel', $this->werte);
	}
}
