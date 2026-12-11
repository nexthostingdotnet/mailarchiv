<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.1.0 – erzeugt aus pakete/lizenz/tests/LizenzTestCase.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Tests\Unit\Lizenz;

use OCA\MailArchiv\Lizenz\Client;
use OCA\MailArchiv\Lizenz\FunktionenQuelle;
use OCA\MailArchiv\Lizenz\Instanz;
use OCA\MailArchiv\Lizenz\InstanzQuelle;
use OCA\MailArchiv\Lizenz\Lizenz;
use OCA\MailArchiv\Lizenz\LizenzDienst;
use OCA\MailArchiv\Lizenz\LizenzFehler;
use OCA\MailArchiv\Lizenz\OeffentlicheSchluessel;
use OCA\MailArchiv\Lizenz\Paket;
use OCA\MailArchiv\Lizenz\Schluessel;
use OCA\MailArchiv\Lizenz\Sodium;
use OCA\MailArchiv\Lizenz\Speicher;
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/**
 * Gemeinsame Attrappen für die Lizenz-Tests: IAppConfig im Speicher, Uhr zum Stellen, ein Test-Lizenzserver,
 * der mit einem bei jedem Lauf neu erzeugten Ed25519-Paar signiert (nie gespeichert), und ein Log-Spion.
 */
abstract class LizenzTestCase extends TestCase {
	public const KID = 'testkid';
	public const START = 1797000000; // 2026-12-12

	/** @var array<string, array{0: string|int, 1: bool}> Wert, sensitive */
	protected array $ablage = [];
	/** @var array<string, mixed> */
	protected array $system = [];
	protected int $jetzt = self::START;
	protected string $sk = '';
	protected string $pk = '';
	/** @var list<array{endpunkt: string, felder: array<string, int|string>}> */
	protected array $aufrufe = [];
	/** @var \Closure(string, array<string, int|string>): array<array-key, mixed> */
	protected \Closure $server;
	/** @var array<string, mixed> wird über jede Antwort des Test-Servers gelegt */
	public array $antwortAenderung = [];
	/** Test-Server verfälscht die Signatur */
	public bool $falscheSignatur = false;
	protected LogSpion $log;

	protected function setUp(): void {
		parent::setUp();
		Sodium::$testAus = false;
		// Test-Überschreibungen (test_pubkeys/test_url) gelten nur im Testmodus; in Releases ist er aus (Befund 3)
		Paket::$phpunitTestmodus = true;
		$paar = sodium_crypto_sign_keypair();
		$this->sk = sodium_crypto_sign_secretkey($paar);
		$this->pk = sodium_crypto_sign_publickey($paar);
		$this->system = [
			'instanceid' => 'ocabc123def4',
			'overwrite.cli.url' => 'https://cloud.example.com',
			'trusted_domains' => ['cloud.example.com'],
			'version' => '35.0.3.2',
			'nh_lizenz' => ['test_pubkeys' => [self::KID => base64_encode($this->pk)]],
		];
		$this->log = new LogSpion();
		$this->server = fn (string $endpunkt, array $felder): array => $this->standardAntwort($endpunkt, $felder);
	}

	protected function tearDown(): void {
		Sodium::$testAus = false;
		Paket::$phpunitTestmodus = false;
		parent::tearDown();
	}

	// ---------- Test-Server ----------

	public static function zeit(int $t): string {
		return gmdate('Y-m-d\TH:i:s\Z', $t);
	}

	/** @param array<string, mixed> $daten */
	protected function umschlag(array $daten, string $zweck = Paket::ZWECK_ANTWORT, string $kid = self::KID, ?string $sk = null): array {
		$d = Instanz::b64url(json_encode($daten, JSON_THROW_ON_ERROR));
		$sig = sodium_crypto_sign_detached($zweck . "\n" . $kid . "\n" . $d, $sk ?? $this->sk);
		return ['kid' => $kid, 'daten' => $d, 'signatur' => Instanz::b64url($sig)];
	}

	/** @param array<string, int|string> $felder */
	protected function daten(string $endpunkt, array $felder): array {
		$schluessel = isset($felder['schluessel']) ? (string)$felder['schluessel'] : null;
		$test = $endpunkt === 'test';
		if ($test) {
			$schluessel = Schluessel::erzeugen('T');
		}
		return [
			'v' => 1,
			'gueltig' => true,
			'grund' => null,
			'art' => $test ? 'test' : 'abo',
			'app' => Paket::APP_ID,
			'stufe' => $test ? 'test' : 's1',
			'funktionen' => ['f1', 'f2'],
			'plaetze' => 5,
			'gueltig_bis' => self::zeit($this->jetzt + 30 * 86400),
			'frist_bis' => self::zeit($this->jetzt + 14 * 86400),
			'endet_am' => null,
			'instanz' => $felder['instanz'],
			// wie der Lizenzserver: Kennung und Adresse der Anfrage zurück (Sicherheit-2, Befund 1); „test“ sendet keine Adresse
			'kennung' => $felder['kennung'] ?? null,
			'adresse' => $test ? null : ($felder['adresse'] ?? null),
			'schluessel_fp' => $schluessel !== null ? Schluessel::fingerabdruck($schluessel) : null,
			'nonce' => $felder['nonce'],
			'ausgestellt' => self::zeit($this->jetzt),
			'hinweis' => null,
			'schluessel' => $test ? $schluessel : null,
			'inhaber' => $test ? null : 'Muster GmbH',
			'ueberlappung_bis' => null,
		];
	}

	/** @param array<string, int|string> $felder */
	protected function standardAntwort(string $endpunkt, array $felder): array {
		$u = $this->umschlag(array_merge($this->daten($endpunkt, $felder), $this->antwortAenderung));
		if ($this->falscheSignatur) {
			$u['signatur'] = Instanz::b64url(str_repeat('A', 64));
		}
		return $u;
	}

	/** Server, der mit $grund ablehnt (signiert). */
	protected function serverLehntAb(string $grund): void {
		$this->server = function (string $endpunkt, array $felder) use ($grund): array {
			$d = $this->daten($endpunkt, $felder);
			$d['gueltig'] = false;
			$d['grund'] = $grund;
			if ($endpunkt === 'test') {
				$d['schluessel'] = null;
				$d['schluessel_fp'] = null;
			}
			return $this->umschlag($d);
		};
	}

	protected function serverWirft(string $grund): void {
		$this->server = function () use ($grund): array {
			throw new LizenzFehler($grund);
		};
	}

	// ---------- Bausteine ----------

	protected function appConfig(): IAppConfig {
		$m = $this->createMock(IAppConfig::class);
		$m->method('getValueString')->willReturnCallback(fn (string $app, string $key, string $default = ''): string => (string)($this->ablage[$key][0] ?? $default));
		$m->method('getValueInt')->willReturnCallback(fn (string $app, string $key, int $default = 0): int => (int)($this->ablage[$key][0] ?? $default));
		$m->method('setValueString')->willReturnCallback(function (string $app, string $key, string $value, bool $lazy = false, bool $sensitive = false): bool {
			$this->assertSame(Paket::APP_ID, $app);
			$this->assertTrue($lazy, "$key muss lazy sein");
			$this->ablage[$key] = [$value, $sensitive];
			return true;
		});
		$m->method('setValueInt')->willReturnCallback(function (string $app, string $key, int $value, bool $lazy = false, bool $sensitive = false): bool {
			$this->assertTrue($lazy, "$key muss lazy sein");
			$this->ablage[$key] = [$value, $sensitive];
			return true;
		});
		$m->method('getValueBool')->willReturnCallback(fn (string $app, string $key, bool $default = false): bool => (bool)($this->ablage[$key][0] ?? $default));
		$m->method('setValueBool')->willReturnCallback(function (string $app, string $key, bool $value, bool $lazy = false): bool {
			$this->assertTrue($lazy, "$key muss lazy sein");
			$this->ablage[$key] = [(int)$value, false];
			return true;
		});
		$m->method('deleteKey')->willReturnCallback(function (string $app, string $key): void {
			unset($this->ablage[$key]);
		});
		return $m;
	}

	protected function config(): IConfig {
		$m = $this->createMock(IConfig::class);
		$m->method('getSystemValue')->willReturnCallback(fn (string $k, mixed $d = ''): mixed => $this->system[$k] ?? $d);
		$m->method('getSystemValueString')->willReturnCallback(fn (string $k, string $d = ''): string => is_string($this->system[$k] ?? null) ? $this->system[$k] : $d);
		return $m;
	}

	protected function uhr(): ITimeFactory {
		$m = $this->createMock(ITimeFactory::class);
		$m->method('getTime')->willReturnCallback(fn (): int => $this->jetzt);
		return $m;
	}

	protected function client(): Client {
		$m = $this->createMock(Client::class);
		$m->method('senden')->willReturnCallback(function (string $endpunkt, array $felder): array {
			$this->aufrufe[] = ['endpunkt' => $endpunkt, 'felder' => $felder];
			return ($this->server)($endpunkt, $felder);
		});
		$m->method('zielHost')->willReturn('lizenz.nexthosting.net');
		return $m;
	}

	protected function quelle(): FunktionenQuelle {
		return new class implements FunktionenQuelle {
			public function plusFunktionen(): array {
				return ['f1' => 'Funktion 1', 'f2' => 'Funktion 2', 'f3' => 'Funktion 3'];
			}
			public function plaetzeAusStufe(string $stufe): ?int {
				return ['s1' => 5, 's2' => 0, 'test' => 3][$stufe] ?? null;
			}
			public function plaetzeBezeichnung(): ?string {
				return 'Plätze';
			}
			public function plaetzeGenutzt(): ?int {
				return 2;
			}
		};
	}

	protected function schluessel(): OeffentlicheSchluessel {
		return new OeffentlicheSchluessel($this->config());
	}

	protected function speicher(): Speicher {
		return new Speicher($this->appConfig());
	}

	protected function lizenz(): Lizenz {
		return new Lizenz($this->speicher(), $this->schluessel(), $this->uhr(), $this->quelle(), new InstanzQuelle($this->config()));
	}

	/** @return array{0: LizenzDienst, 1: Lizenz} Dienst und die Lizenz, die er beim Speichern auffrischt */
	protected function dienst(): array {
		$lizenz = $this->lizenz();
		$app = $this->createMock(IAppManager::class);
		$app->method('getAppVersion')->willReturn('0.1.0');
		$dienst = new LizenzDienst($this->speicher(), $this->client(), $this->schluessel(), $lizenz, $this->uhr(), $this->config(), $app, $this->log);
		return [$dienst, $lizenz];
	}

	protected function kaufSchluessel(): string {
		$art = array_search(Paket::APP_ID, Schluessel::ARTEN, true);
		return Schluessel::erzeugen(is_string($art) ? $art : 'X');
	}

	/** Testvektoren: in der Quelle unter pakete/lizenz/, in den Apps neben den Tests. */
	public static function vektoren(): array {
		foreach ([__DIR__ . '/testvektoren.json', __DIR__ . '/../testvektoren.json'] as $p) {
			if (is_file($p)) {
				return json_decode((string)file_get_contents($p), true, 64, JSON_THROW_ON_ERROR);
			}
		}
		throw new \RuntimeException('testvektoren.json nicht gefunden');
	}

	/** Prüft, dass kein Schlüssel im Log steht. */
	protected function assertKeinSchluesselImLog(string ...$schluessel): void {
		$alles = $this->log->alles();
		foreach ($schluessel as $s) {
			$this->assertStringNotContainsString($s, $alles);
			$this->assertStringNotContainsString(str_replace('-', '', $s), $alles);
		}
	}
}

final class LogSpion extends AbstractLogger {
	/** @var list<string> */
	public array $zeilen = [];

	public function log($level, \Stringable|string $message, array $context = []): void {
		$this->zeilen[] = $level . ' ' . $message . ' ' . json_encode($context);
	}

	public function alles(): string {
		return implode("\n", $this->zeilen);
	}
}
