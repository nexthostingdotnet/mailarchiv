<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.1.0 – erzeugt aus pakete/lizenz/tests/AnkerTest.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Tests\Unit\Lizenz;

use OCA\MailArchiv\Lizenz\Anker;
use OCA\MailArchiv\Lizenz\AnkerSchluessel;
use OCA\MailArchiv\Lizenz\Lizenz;
use OCA\MailArchiv\Lizenz\LizenzDienst;
use OCA\MailArchiv\Lizenz\LizenzFehler;
use OCA\MailArchiv\Lizenz\Paket;
use OCA\MailArchiv\Lizenz\Schluessel;

/**
 * Zeitstempel-Anker (SCHNITTSTELLE 3.13): Quittungen nur mit einem Anker-Schlüssel und der Anker-Zweckzeile, genau
 * für diese Anfrage (Instanz, Schlüssel, Nonce, Zeit) und später für genau diesen Platz der Kette.
 */
class AnkerTest extends LizenzTestCase {
	private const ANKER_KID = 'anker-test';
	private string $ankerSk = '';
	private LizenzDienst $dienstObj;
	private Lizenz $lizenzObj;
	/** @var array<string, mixed> */
	private array $quittungAenderung = [];
	private string $quittungZweck = Paket::ZWECK_ANKER;
	private string $quittungKid = self::ANKER_KID;

	protected function setUp(): void {
		parent::setUp();
		$paar = sodium_crypto_sign_keypair();
		$this->ankerSk = sodium_crypto_sign_secretkey($paar);
		$this->system['nh_lizenz']['test_pubkeys'][self::ANKER_KID] = base64_encode(sodium_crypto_sign_publickey($paar));
		$this->antwortAenderung = ['funktionen' => ['f1', 'anker']];
		[$this->dienstObj, $this->lizenzObj] = $this->dienst();
		$this->dienstObj->schluesselSetzen($this->kaufSchluessel());
		$this->server = fn (string $endpunkt, array $felder): array => $endpunkt === 'anker'
			? $this->quittung($felder)
			: $this->standardAntwort($endpunkt, $felder);
	}

	/** @param array<string, int|string> $felder */
	private function quittung(array $felder): array {
		$d = [
			'v' => 1, 'app' => Paket::APP_ID, 'instanz' => $felder['instanz'], 'schluessel_fp' => Schluessel::fingerabdruck((string)$felder['schluessel']),
			'tag' => $felder['tag'], 'seq' => $felder['seq'], 'kopf_hash' => $felder['kopf_hash'], 'zeit' => self::zeit($this->jetzt), 'nonce' => $felder['nonce'],
		];
		if (isset($felder['kette'])) {
			$d['kette'] = $felder['kette'];
		}
		$sk = str_starts_with($this->quittungKid, 'anker-') ? $this->ankerSk : $this->sk;
		return $this->umschlag(array_merge($d, $this->quittungAenderung), $this->quittungZweck, $this->quittungKid, $sk);
	}

	private function anker(): Anker {
		return new Anker($this->client(), new AnkerSchluessel($this->config()), $this->schluessel(), $this->speicher(), $this->dienstObj,
			$this->lizenzObj, $this->uhr());
	}

	public function testVerankernUndSpaeterPruefen(): void {
		$kopf = hash('sha256', 'kopf');
		$a = $this->anker();
		$this->assertTrue($a->moeglich());
		$q = $a->verankern('nachweis', '2026-12-12', 3, $kopf);
		$this->assertSame(self::ANKER_KID, $q['kid']);
		$f = end($this->aufrufe)['felder'];
		$this->assertSame('nachweis', $f['kette']);
		$this->assertArrayNotHasKey('vorher', $f);
		// Jahre später, andere Instanz: nur Signatur, App, Kette, Platz und Kopf zählen
		$this->jetzt += 5 * 365 * 86400;
		$this->system['instanceid'] = 'ocneu0000001';
		$d = $this->anker()->pruefen($q, 'nachweis', '2026-12-12', 3, $kopf);
		$this->assertIsArray($d);
		$this->assertNull($this->anker()->pruefen($q, 'nachweis', '2026-12-12', 3, hash('sha256', 'anders')));
		$this->assertNull($this->anker()->pruefen($q, 'nachweis', '2026-12-12', 4, $kopf));
		$this->assertNull($this->anker()->pruefen($q, 'nachweis', '2026-12-13', 3, $kopf));
		$this->assertNull($this->anker()->pruefen($q, '', '2026-12-12', 3, $kopf));
		$this->assertNull($this->anker()->pruefen($q, 'andere', '2026-12-12', 3, $kopf));
		// Standardkette ohne Feld kette (wieder am Tag selbst: Befund 1 lässt keine Quittung Jahre nach dem Tag zu)
		$this->jetzt -= 5 * 365 * 86400;
		$q0 = $this->anker()->verankern('', '2026-12-12', 0, $kopf);
		$this->assertArrayNotHasKey('kette', end($this->aufrufe)['felder']);
		$this->assertIsArray($this->anker()->pruefen($q0, '', '2026-12-12', 0, $kopf));
		$this->assertNull($this->anker()->pruefen($q0, 'nachweis', '2026-12-12', 0, $kopf));
	}

	/** Befund 1: eine Quittung belegt nur Tage, an denen oder kurz nach denen sie ausgestellt wurde. */
	public function testQuittungNurImZeitfensterDesTages(): void {
		$kopf = hash('sha256', 'kopf');
		$q = $this->anker()->verankern('nachweis', '2026-12-12', 3, $kopf);
		$this->assertIsArray($this->anker()->pruefen($q, 'nachweis', '2026-12-12', 3, $kopf));
		// Server stellt (fälschlich oder nach Umschreiben) heute eine Quittung für einen Tag vor zehn Tagen aus
		$this->quittungAenderung = ['tag' => '2026-12-01'];
		$this->jetzt = self::START;
		$alt = $this->quittung(['instanz' => 'x', 'schluessel' => $this->kaufSchluessel(), 'tag' => '2026-12-01', 'seq' => 3, 'kopf_hash' => $kopf, 'nonce' => str_repeat('A', 22), 'kette' => 'nachweis']);
		$this->assertNull($this->anker()->pruefen($alt, 'nachweis', '2026-12-01', 3, $kopf));
		$this->assertNull($this->anker()->pruefen($alt, 'nachweis'));
		// gut acht Tage später ausgestellt: gilt noch (Nachholen nach Ausfall); Tag von morgen (lokale Zeitzone) ebenso
		$this->quittungAenderung = ['tag' => '2026-12-03'];
		$spaet = $this->quittung(['instanz' => 'x', 'schluessel' => $this->kaufSchluessel(), 'tag' => '2026-12-03', 'seq' => 3, 'kopf_hash' => $kopf, 'nonce' => str_repeat('A', 22), 'kette' => 'nachweis']);
		$this->assertIsArray($this->anker()->pruefen($spaet, 'nachweis', '2026-12-03', 3, $kopf));
		$this->quittungAenderung = ['tag' => '2026-12-13'];
		$morgen = $this->quittung(['instanz' => 'x', 'schluessel' => $this->kaufSchluessel(), 'tag' => '2026-12-13', 'seq' => 3, 'kopf_hash' => $kopf, 'nonce' => str_repeat('A', 22), 'kette' => 'nachweis']);
		$this->assertNull($this->anker()->pruefen($morgen, 'nachweis', '2026-12-13', 3, $kopf), 'zwei Tage vor dem Tag ausgestellt');
		$this->expectException(\InvalidArgumentException::class);
		$this->anker()->verankern('nachweis', '2026-02-30', 3, $kopf);
	}

	public function testLizenzschluesselKannKeineQuittungAusstellen(): void {
		// mit dem Lizenzschlüssel, aber Anker-Zweckzeile: gilt als Ablehnung, die keine gültige Lizenzantwort ist
		$this->quittungKid = self::KID;
		$this->assertAnkerFehler('anker_abgelehnt', 'unbestaetigt');
		// Anker-Schlüssel mit der Zweckzeile der Lizenzantwort
		$this->quittungKid = self::ANKER_KID;
		$this->quittungZweck = Paket::ZWECK_ANTWORT;
		$this->assertAnkerFehler('antwort_ungueltig', 'anker_bindung');
		// Anker-Schlüssel mit der Zweckzeile der Inhaltspakete
		$this->quittungZweck = Paket::ZWECK_INHALT;
		$this->assertAnkerFehler('antwort_ungueltig', 'anker_bindung');
	}

	/** @return iterable<string, array{0: array<string, mixed>}> */
	public static function falscheQuittungen(): iterable {
		yield 'fremde Instanz' => [['instanz' => str_repeat('A', 43)]];
		yield 'fremder Schlüssel' => [['schluessel_fp' => '00000000']];
		yield 'fremde Nonce' => [['nonce' => str_repeat('C', 22)]];
		yield 'anderer Kopf' => [['kopf_hash' => str_repeat('0', 64)]];
		yield 'andere Nummer' => [['seq' => 4]];
		yield 'fremde Kette' => [['kette' => 'andere']];
		yield 'fremde App' => [['app' => 'fremdeapp']];
		yield 'zu alt' => [['zeit' => '2026-12-11T00:00:00Z']];
		yield 'Tag später als die Quittung' => [['tag' => '2026-12-13']];
		yield 'Tag, den es nicht gibt' => [['tag' => '2026-02-30']];
	}

	/** @dataProvider falscheQuittungen */
	public function testFalscheQuittungWirdAbgelehnt(array $aenderung): void {
		$this->quittungAenderung = $aenderung;
		try {
			$this->anker()->verankern('nachweis', '2026-12-12', 3, hash('sha256', 'kopf'));
			$this->fail('LizenzFehler erwartet');
		} catch (LizenzFehler $e) {
			$this->assertSame('antwort_ungueltig', $e->grund);
		}
	}

	public function testAblehnungDesServersMitGrund(): void {
		$this->server = function (string $endpunkt, array $felder): array {
			$d = $this->daten($endpunkt, $felder);
			$d['gueltig'] = false;
			$d['grund'] = 'anker_limit';
			return $this->umschlag($d);
		};
		$this->assertAnkerFehler('anker_abgelehnt', 'anker_limit');
	}

	public function testOhnePlusOderOhneServer(): void {
		$this->serverWirft('netz');
		$this->assertAnkerFehler('netz', '');
		$this->antwortAenderung = ['funktionen' => ['f1']];
		$this->server = fn (string $e, array $f): array => $this->standardAntwort($e, $f);
		$this->dienstObj->pruefen(true);
		$this->assertFalse($this->anker()->moeglich());
		$this->assertAnkerFehler('ohne_plus', '');
	}

	public function testUngueltigeEingabenGehenNichtRaus(): void {
		foreach ([['Nachweis', '2026-12-12', 0, str_repeat('a', 64)], ['nachweis', '12.12.2026', 0, str_repeat('a', 64)],
			['nachweis', '2026-12-12', -1, str_repeat('a', 64)], ['nachweis', '2026-12-12', 0, 'xyz']] as [$k, $t, $s, $h]) {
			try {
				$this->anker()->verankern($k, $t, $s, $h);
				$this->fail('InvalidArgumentException erwartet');
			} catch (\InvalidArgumentException) {
			}
		}
		$this->assertSame([], array_filter($this->aufrufe, fn (array $a) => $a['endpunkt'] === 'anker'));
	}

	private function assertAnkerFehler(string $grund, string $detail): void {
		try {
			$this->anker()->verankern('nachweis', '2026-12-12', 3, hash('sha256', 'kopf'));
			$this->fail('LizenzFehler erwartet');
		} catch (LizenzFehler $e) {
			$this->assertSame($grund, $e->grund);
			if ($detail !== '') {
				$this->assertSame($detail, $e->detail);
			}
		}
	}
}
