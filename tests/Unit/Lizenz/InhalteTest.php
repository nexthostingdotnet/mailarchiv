<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.1.0 – erzeugt aus pakete/lizenz/tests/InhalteTest.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Tests\Unit\Lizenz;

use OCA\MailArchiv\Lizenz\InhaltAblage;
use OCA\MailArchiv\Lizenz\Inhalte;
use OCA\MailArchiv\Lizenz\InhaltQuelle;
use OCA\MailArchiv\Lizenz\Instanz;
use OCA\MailArchiv\Lizenz\Lizenz;
use OCA\MailArchiv\Lizenz\LizenzDienst;
use OCA\MailArchiv\Lizenz\LizenzFehler;
use OCA\MailArchiv\Lizenz\Paket;
use OCA\MailArchiv\Lizenz\Schluessel;

/**
 * Inhaltspakete (SCHNITTSTELLE 3.15): nur gültig signierte, an diese Nextcloud gebundene, zum Hash passende und
 * schemagerechte Pakete werden verwendet; nie zurück auf eine ältere Version; Ausfall und Ablehnung löschen nichts.
 */
class InhalteTest extends LizenzTestCase {
	/** @var array<string, string> Paket => gespeicherter Text */
	private array $dateien = [];
	/** @var array<string, mixed> Inhalt, den der Test-Server liefert */
	private array $paketInhalt = ['laender' => ['de' => ['tage' => 7]]];
	private int $paketVersion = 1;
	/** @var array<string, mixed> über die signierten Daten gelegt */
	private array $inhaltAenderung = [];
	private bool $schemaOk = true;
	private LizenzDienst $dienstObj;
	private Lizenz $lizenzObj;
	private string $kauf = '';

	protected function setUp(): void {
		parent::setUp();
		[$this->dienstObj, $this->lizenzObj] = $this->dienst();
		$this->kauf = $this->kaufSchluessel();
		$this->dienstObj->schluesselSetzen($this->kauf);
		$this->server = fn (string $endpunkt, array $felder): array => $endpunkt === 'inhalt'
			? $this->inhaltAntwort($felder)
			: $this->standardAntwort($endpunkt, $felder);
	}

	/** @param array<string, int|string> $felder */
	private function inhaltAntwort(array $felder, ?string $zweck = null): array {
		$bytes = json_encode($this->paketInhalt, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
		$gleich = (int)$felder['version'] === $this->paketVersion;
		$d = [
			'v' => 1, 'gueltig' => true, 'grund' => null, 'app' => Paket::APP_ID, 'paket' => $felder['paket'],
			'version' => $this->paketVersion, 'stand' => '2026-12-11', 'pruefen_bis' => '2027-06-30',
			'inhalt_sha256' => $gleich ? null : hash('sha256', $bytes), 'inhalt_bytes' => $gleich ? null : strlen($bytes),
			'stufe' => 's1', 'nutzbar_bis' => self::zeit($this->jetzt + 30 * 86400),
			'instanz' => $felder['instanz'], 'kennung' => $felder['kennung'], 'adresse' => $felder['adresse'],
			'schluessel_fp' => Schluessel::fingerabdruck((string)$felder['schluessel']), 'nonce' => $felder['nonce'],
			'ausgestellt' => self::zeit($this->jetzt),
		];
		$u = $this->umschlag(array_merge($d, $this->inhaltAenderung), $zweck ?? Paket::ZWECK_INHALT);
		if (!$gleich && ($this->inhaltAenderung['gueltig'] ?? true) === true) {
			$u['inhalt'] = Instanz::b64url($bytes);
		}
		return $u;
	}

	private function inhalte(): Inhalte {
		$ablage = $this->createMock(InhaltAblage::class);
		$ablage->method('lesen')->willReturnCallback(fn (string $p): ?string => $this->dateien[$p] ?? null);
		$ablage->method('schreiben')->willReturnCallback(function (string $p, string $t): void {
			$this->dateien[$p] = $t;
		});
		$ablage->method('allesLoeschen')->willReturnCallback(function (): void {
			$this->dateien = [];
		});
		$test = $this;
		$quelle = new class($test) implements InhaltQuelle {
			public function __construct(
				private InhalteTest $t,
			) {
			}
			public function inhaltPakete(): array {
				return ['laenderprofile' => 'f1', 'nurplus' => 'f3'];
			}
			public function inhaltPruefen(string $paket, array $inhalt): bool {
				return $this->t->schemaOk() && isset($inhalt['laender']) && is_array($inhalt['laender']);
			}
		};
		return new Inhalte($quelle, $ablage, $this->client(), $this->schluessel(), $this->speicher(), $this->dienstObj, $this->lizenzObj,
			$this->appConfig(), $this->uhr(), $this->log);
	}

	public function schemaOk(): bool {
		return $this->schemaOk;
	}

	/** @return list<array<string, int|string>> */
	private function inhaltAufrufe(): array {
		return array_values(array_map(fn (array $a) => $a['felder'], array_filter($this->aufrufe, fn (array $a) => $a['endpunkt'] === 'inhalt')));
	}

	public function testOhnePaketGiltDerGrundstand(): void {
		$i = $this->inhalte();
		$this->assertNull($i->aktuell('laenderprofile'));
		$this->assertSame('keins', $i->stand('laenderprofile')['zustand']);
		$this->assertSame(['laenderprofile', 'nurplus'], array_column($i->alleStaende(), 'paket'));
	}

	public function testNeuDannUnveraendert(): void {
		$i = $this->inhalte();
		$this->assertSame('neu', $i->holen('laenderprofile'));
		$this->assertSame($this->paketInhalt, $i->aktuell('laenderprofile'));
		$s = $i->stand('laenderprofile');
		$this->assertSame('aktuell', $s['zustand']);
		$this->assertSame(1, $s['version']);
		$this->assertNull($s['letzter_fehler']);
		// gesendet: nur Leistungsfelder, Paket und Version – kein vorher, keine Kette der Lizenzprüfung
		$f = $this->inhaltAufrufe()[0];
		$this->assertSame('laenderprofile', $f['paket']);
		$this->assertSame(0, $f['version']);
		$this->assertArrayNotHasKey('vorher', $f);
		$this->assertArrayNotHasKey('kennung_v1', $f);

		$this->jetzt += 86400;
		$i2 = $this->inhalte();
		$this->assertSame('unveraendert', $i2->holen('laenderprofile'));
		$this->assertSame(1, $this->inhaltAufrufe()[1]['version']);
		$this->assertSame($this->paketInhalt, $i2->aktuell('laenderprofile'));
		// die Erneuerung verlängert die Nutzbarkeit
		$this->assertSame(self::zeit($this->jetzt + 30 * 86400), $i2->stand('laenderprofile')['nutzbar_bis']);
		$this->assertKeinSchluesselImLog($this->kauf);
	}

	public function testNeuereVersionErsetztAeltereNieUmgekehrt(): void {
		$this->inhalte()->holen('laenderprofile');
		$this->paketVersion = 2;
		$this->paketInhalt = ['laender' => ['de' => ['tage' => 8]]];
		$this->jetzt += 60;
		$i = $this->inhalte();
		$this->assertSame('neu', $i->holen('laenderprofile'));
		$this->assertSame(['laender' => ['de' => ['tage' => 8]]], $i->aktuell('laenderprofile'));
		$this->paketVersion = 1;
		$this->paketInhalt = ['laender' => ['de' => ['tage' => 7]]];
		$this->jetzt += 60;
		$this->assertFehler('version_zurueck', fn () => $this->inhalte()->holen('laenderprofile'));
		$this->assertSame(['laender' => ['de' => ['tage' => 8]]], $this->inhalte()->aktuell('laenderprofile'));
	}

	/** @return iterable<string, array{0: array<string, mixed>, 1: string}> */
	public static function verfaelschteDaten(): iterable {
		yield 'fremde Instanz' => [['instanz' => str_repeat('A', 43)], 'daten'];
		yield 'fremde Kennung' => [['kennung' => str_repeat('B', 43)], 'daten'];
		yield 'fremde Adresse' => [['adresse' => 'andere.example.com'], 'daten'];
		yield 'fremder Schlüssel' => [['schluessel_fp' => '00000000'], 'daten'];
		yield 'fremde App' => [['app' => 'fremdeapp'], 'daten'];
		yield 'anderes Paket' => [['paket' => 'nurplus'], 'daten'];
		yield 'fremde Nonce' => [['nonce' => str_repeat('C', 22)], 'nonce'];
		yield 'aus der Zukunft' => [['ausgestellt' => '2027-01-01T00:00:00Z'], 'zukunft'];
		yield 'Hash passt nicht' => [['inhalt_sha256' => str_repeat('a', 64)], 'inhalt_hash'];
		yield 'Länge passt nicht' => [['inhalt_bytes' => 3], 'inhalt_hash'];
		yield 'Version 0' => [['version' => 0], 'daten'];
		yield 'Version als Text' => [['version' => '1'], 'daten'];
		yield 'Zusatzfeld' => [['extra' => 1], 'signatur'];
	}

	/** @dataProvider verfaelschteDaten */
	public function testVerfaelschteLieferungWirdNichtGespeichert(array $aenderung, string $detail): void {
		$this->inhaltAenderung = $aenderung;
		$this->assertFehler($detail, fn () => $this->inhalte()->holen('laenderprofile'));
		$this->assertSame([], $this->dateien);
		$this->assertNull($this->inhalte()->aktuell('laenderprofile'));
	}

	public function testFalscheZweckzeileUndFalscheSignatur(): void {
		$this->server = fn (string $e, array $f): array => $this->inhaltAntwort($f, Paket::ZWECK_ANTWORT);
		$this->assertFehler('signatur', fn () => $this->inhalte()->holen('laenderprofile'));
		$this->server = fn (string $e, array $f): array => $this->inhaltAntwort($f, Paket::ZWECK_ANKER);
		$this->assertFehler('signatur', fn () => $this->inhalte()->holen('laenderprofile'));
		$fremd = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
		$this->server = function (string $e, array $f) use ($fremd): array {
			$u = $this->inhaltAntwort($f);
			$daten = $u['daten'];
			$u['signatur'] = Instanz::b64url(sodium_crypto_sign_detached(Paket::ZWECK_INHALT . "\n" . self::KID . "\n" . $daten, $fremd));
			return $u;
		};
		$this->assertFehler('signatur', fn () => $this->inhalte()->holen('laenderprofile'));
		$this->assertSame([], $this->dateien);
	}

	public function testAusgetauschterInhaltBeiGleicherSignatur(): void {
		$this->server = function (string $e, array $f): array {
			$u = $this->inhaltAntwort($f);
			$u['inhalt'] = Instanz::b64url('{"laender":{"de":{"tage":1}}}');
			return $u;
		};
		$this->assertFehler('inhalt_hash', fn () => $this->inhalte()->holen('laenderprofile'));
	}

	public function testSchemaDerAppEntscheidetMit(): void {
		$this->schemaOk = false;
		$this->assertFehler('inhalt_schema', fn () => $this->inhalte()->holen('laenderprofile'));
		$this->assertSame([], $this->dateien);
		// gespeichert und später von einer strengeren App-Version abgelehnt: nicht verwenden
		$this->schemaOk = true;
		$this->inhalte()->holen('laenderprofile');
		$this->schemaOk = false;
		$i = $this->inhalte();
		$this->assertNull($i->aktuell('laenderprofile'));
		$this->assertSame('ungueltig', $i->stand('laenderprofile')['zustand']);
	}

	public function testUnveraendertOhneGespeichertenStandIstUngueltig(): void {
		$this->server = function (string $e, array $f): array {
			$f['version'] = $this->paketVersion; // Server tut so, als hätte die App das Paket schon
			return $this->inhaltAntwort($f);
		};
		$this->assertFehler('unveraendert_ohne_stand', fn () => $this->inhalte()->holen('laenderprofile'));
	}

	public function testAusgetauschteDateiImDatenordnerZaehltNicht(): void {
		$this->inhalte()->holen('laenderprofile');
		$echt = $this->dateien['laenderprofile'];
		// Datei geändert, Merk-Hash in der Datenbank nicht: zählt nicht
		$this->dateien['laenderprofile'] = $echt . ' ';
		$i = $this->inhalte();
		$this->assertNull($i->aktuell('laenderprofile'));
		$this->assertSame('keins', $i->stand('laenderprofile')['zustand']);
		// Datei und Merk-Hash geändert (Zugriff auf beides): die Signatur hält
		$j = json_decode($echt, true);
		$j['inhalt'] = Instanz::b64url('{"laender":{"de":{"tage":1}}}');
		$this->dateien['laenderprofile'] = json_encode($j, JSON_UNESCAPED_SLASHES);
		$this->ablage['inhalt_laenderprofile_datei'] = [hash('sha256', $this->dateien['laenderprofile']), false];
		$i = $this->inhalte();
		$this->assertNull($i->aktuell('laenderprofile'));
		$this->assertSame('ungueltig', $i->stand('laenderprofile')['zustand']);
	}

	public function testAndereNextcloudMitKopierterDateiUndKonfigurationNutztNichts(): void {
		$this->inhalte()->holen('laenderprofile');
		$this->system['instanceid'] = 'ocanders9999';
		$i = $this->inhalte();
		$this->assertNull($i->aktuell('laenderprofile'));
		$this->assertSame('ungueltig', $i->stand('laenderprofile')['zustand']);
	}

	public function testAblehnungUndServerWegLoeschenNichts(): void {
		$this->inhalte()->holen('laenderprofile');
		$this->jetzt += 3600;
		$this->inhaltAenderung = ['gueltig' => false, 'grund' => 'keine_pruefung', 'version' => null, 'stand' => null, 'pruefen_bis' => null,
			'inhalt_sha256' => null, 'inhalt_bytes' => null, 'stufe' => null, 'nutzbar_bis' => null];
		$i = $this->inhalte();
		$this->assertSame('abgelehnt', $i->holen('laenderprofile'));
		$this->assertSame($this->paketInhalt, $i->aktuell('laenderprofile'));
		$this->assertSame('abgelehnt_keine_pruefung', $i->stand('laenderprofile')['letzter_fehler']);

		$this->jetzt += 3600;
		$this->serverWirft('netz');
		$i = $this->inhalte();
		$this->assertFehler('', fn () => $i->holen('laenderprofile'), 'netz');
		$this->assertSame($this->paketInhalt, $i->aktuell('laenderprofile'));
		$this->assertSame('netz', $this->inhalte()->stand('laenderprofile')['letzter_fehler']);
	}

	public function testAbgelaufenUndVeraltet(): void {
		$this->inhalte()->holen('laenderprofile');
		$this->jetzt += 30 * 86400 + 60; // nutzbar_bis (30 Tage) vorbei, keine Erneuerung
		$i = $this->inhalte();
		$this->assertSame('abgelaufen', $i->stand('laenderprofile')['zustand']);
		$this->assertNull($i->aktuell('laenderprofile'));
		// veraltet: pruefen_bis vorbei, nutzbar_bis noch nicht
		$this->jetzt = self::START;
		$this->dateien = [];
		$this->inhaltAenderung = ['pruefen_bis' => '2026-12-01', 'stand' => '2026-11-01'];
		$i = $this->inhalte();
		$i->holen('laenderprofile');
		$this->assertSame('veraltet', $i->stand('laenderprofile')['zustand']);
		$this->assertSame($this->paketInhalt, $i->aktuell('laenderprofile'));
	}

	public function testZurueckgestellteUhrVerlaengertNichts(): void {
		$this->inhalte()->holen('laenderprofile');
		$this->jetzt += 31 * 86400;
		// die Lizenzprüfung hat die hohe Zeit gesehen (Speicher::zeitMax)
		$this->dienstObj->pruefen(true);
		$this->jetzt = self::START + 86400;
		$i = $this->inhalte();
		$this->assertNull($i->aktuell('laenderprofile'));
		$this->assertContains($i->stand('laenderprofile')['zustand'], ['abgelaufen', 'ohne_plus']);
	}

	public function testOhnePlusFunktionNichtsHolenUndNichtsNutzen(): void {
		$this->assertFehler('', fn () => $this->inhalte()->holen('nurplus'), 'ohne_plus');
		$this->assertFehler('', fn () => $this->inhalte()->holen('gibtsnicht'), 'paket_unbekannt');
		$this->inhalte()->holen('laenderprofile');
		// Schlüssel entfernt: Grundstand
		$this->dienstObj->entfernen();
		$i = $this->inhalte();
		$this->assertNull($i->aktuell('laenderprofile'));
		$this->assertSame('ohne_plus', $i->stand('laenderprofile')['zustand']);
		$this->assertFehler('', fn () => $i->holen('laenderprofile'), 'kein_schluessel');
	}

	public function testSofortHoechstensEinmalJeMinute(): void {
		$i = $this->inhalte();
		$i->holen('laenderprofile', true);
		$this->assertFehler('', fn () => $i->holen('laenderprofile', true), 'gedrosselt');
		$this->jetzt += 61;
		$this->assertSame('unveraendert', $i->holen('laenderprofile', true));
	}

	public function testHintergrundHoechstensEinmalAmTagUndNachFehlerSechsStunden(): void {
		$i = $this->inhalte();
		$i->imHintergrund();
		$this->assertCount(1, $this->inhaltAufrufe());
		$this->jetzt += 3600;
		$this->inhalte()->imHintergrund();
		$this->assertCount(1, $this->inhaltAufrufe(), 'nicht vor Ablauf eines Tages');
		$this->jetzt += Paket::INHALT_ABSTAND + Paket::VERSATZ_MAX + 60;
		$this->serverWirft('netz');
		$this->inhalte()->imHintergrund();
		$this->assertStringContainsString('netz', $this->log->alles());
		$n = count($this->aufrufe);
		$this->jetzt += 3600;
		$this->inhalte()->imHintergrund();
		$this->assertCount($n, $this->aufrufe, 'nach einem Fehler erst nach 6 Stunden wieder');
	}

	public function testAllesLoeschen(): void {
		$i = $this->inhalte();
		$i->holen('laenderprofile');
		$i->allesLoeschen();
		$this->assertSame([], $this->dateien);
		$this->assertNull($this->inhalte()->aktuell('laenderprofile'));
	}

	private function assertFehler(string $detail, \Closure $f, string $grund = 'antwort_ungueltig'): void {
		try {
			$f();
			$this->fail('LizenzFehler erwartet');
		} catch (LizenzFehler $e) {
			$this->assertSame($grund, $e->grund);
			if ($detail !== '') {
				$this->assertSame($detail, $e->detail);
			}
		}
	}
}
