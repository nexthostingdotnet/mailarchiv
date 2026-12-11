<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.0.0 – erzeugt aus pakete/lizenz/tests/StatistikTest.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Tests\Unit\Lizenz;

use OCA\MailArchiv\Lizenz\Aufraeumen;
use OCA\MailArchiv\Lizenz\Bereich;
use OCA\MailArchiv\Lizenz\DiagnoseQuelle;
use OCA\MailArchiv\Lizenz\LizenzDienst;
use OCA\MailArchiv\Lizenz\LizenzPruefJob;
use OCA\MailArchiv\Lizenz\Meldungen;
use OCA\MailArchiv\Lizenz\Paket;
use OCA\MailArchiv\Lizenz\Statistik;
use OCP\App\IAppManager;
use OCP\BackgroundJob\IJobList;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Migration\IOutput;

/**
 * Anonyme Nutzungsstatistik: Opt-in (aus = nie senden), Kennung, Inhalt nur Bereiche/ja-nein, einmal je Woche.
 */
class StatistikTest extends LizenzTestCase {
	private int $nutzer = 37;

	private function quelleDiagnose(): DiagnoseQuelle {
		return new class implements DiagnoseQuelle {
			public function gesundheit(): array {
				return ['kanaele_aktiv' => 2];
			}
			public function nutzung(): array {
				return ['kanaele' => 3, 'meldungen_30_tage' => 0, 'Böse Taste' => 5];
			}
			public function nutzungGross(): array {
				return ['mails' => 123456];
			}
			public function funktionenAktiv(): array {
				return ['e2e' => true, 'ip_schutz' => false];
			}
			public function erweiterungen(): array {
				return [];
			}
			public function streng(): bool {
				return true;
			}
		};
	}

	private function statistik(?DiagnoseQuelle $quelle = null): Statistik {
		$this->system['dbtype'] ??= 'mysql';
		$app = $this->createMock(IAppManager::class);
		$app->method('getAppVersion')->willReturn('1.2.3');
		$nutzer = $this->createMock(IUserManager::class);
		$nutzer->method('countSeenUsers')->willReturnCallback(fn (): int => $this->nutzer);
		$l10n = $this->createMock(IFactory::class);
		$l10n->method('findGenericLanguage')->willReturn('de_DE');
		return new Statistik($this->appConfig(), $this->config(), $app, $nutzer, $l10n, $this->uhr(), $this->lizenz(), $this->client(), $this->log, $quelle ?? $this->quelleDiagnose());
	}

	/** @var list<string> */
	private array $wochen = [];
	/** @var list<int> */
	private array $zeiten = [];

	private function okServer(): void {
		$this->server = function (): array {
			$this->wochen[] = Statistik::woche($this->jetzt);
			$this->zeiten[] = $this->jetzt;
			return ['ok' => true];
		};
	}

	public function testStandardAusUndOhneKennung(): void {
		$s = $this->statistik();
		$this->assertFalse($s->istAn());
		$this->assertNull($s->kennung());
		$this->assertSame([], $this->ablage, 'ohne Einschalten wird nichts gespeichert');
	}

	public function testAusgeschaltetWirdNieGesendet(): void {
		$this->okServer();
		$s = $this->statistik();
		// ein ganzes Jahr stündlicher Läufe
		for ($i = 0; $i < 365 * 24; $i += 7) {
			$this->jetzt = self::START + $i * 3600;
			$s->imHintergrund();
		}
		$this->assertSame([], $this->aufrufe);
		$this->assertSame([], $this->ablage);
	}

	public function testJobSendetAusgeschaltetNichts(): void {
		$this->okServer();
		$dienst = $this->createMock(LizenzDienst::class);
		$meldungen = $this->createMock(Meldungen::class);
		$job = new LizenzPruefJob($this->uhr(), $dienst, $meldungen, $this->statistik(), $this->log);
		$lauf = new \ReflectionMethod($job, 'run');
		for ($i = 0; $i < 30; $i++) {
			$this->jetzt = self::START + $i * 86400;
			$lauf->invoke($job, null);
		}
		$this->assertSame([], $this->aufrufe);
	}

	public function testEingeschaltetEinmalJeWoche(): void {
		$this->okServer();
		$s = $this->statistik();
		$s->einschalten();
		$this->assertTrue($s->istAn());
		$kennung = $s->kennung();
		$this->assertIsString($kennung);
		$this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/D', $kennung);

		// vier Wochen stündlich
		for ($i = 0; $i < 28 * 24; $i++) {
			$this->jetzt = self::START + $i * 3600;
			$s->imHintergrund();
		}
		$this->assertGreaterThanOrEqual(3, count($this->aufrufe));
		$this->assertLessThanOrEqual(5, count($this->aufrufe));
		foreach ($this->aufrufe as $a) {
			$this->assertSame('statistik', $a['endpunkt']);
			$this->assertSame($kennung, $a['felder']['kennung']);
		}
		$this->assertSame($this->wochen, array_values(array_unique($this->wochen)), 'nie zweimal in derselben Woche');
		for ($i = 1; $i < count($this->zeiten); $i++) {
			$this->assertGreaterThanOrEqual(Statistik::MIN_ABSTAND, $this->zeiten[$i] - $this->zeiten[$i - 1]);
		}
	}

	public function testHoechstensEinmalJeIsoWocheUndDreiTageAbstand(): void {
		$k = str_repeat('A', 43);
		$v = Statistik::versatz($k);
		$this->assertGreaterThanOrEqual(0, $v);
		$this->assertLessThan(Statistik::VERSATZ_MAX, $v);
		// Montag, 14.12.2026, 00:00 UTC
		$montag = gmmktime(0, 0, 0, 12, 14, 2026);
		$this->assertSame('1', gmdate('N', $montag));
		$this->assertFalse(Statistik::faelligNach($montag + $v - 1, 0, 0, $k), 'vor dem Versatz nicht');
		$this->assertTrue(Statistik::faelligNach($montag + $v, 0, 0, $k));
		// gesendet diese Woche → nicht noch einmal
		$this->assertFalse(Statistik::faelligNach($montag + 5 * 86400, $montag + $v, 0, $k));
		// Sonntag gesendet, Montag neue Woche, aber < 3 Tage → nicht
		$this->assertFalse(Statistik::faelligNach($montag + 7 * 86400 + $v, $montag + 6 * 86400 + 80000, 0, $k));
		// nächste Woche nach Versatz und ≥ 3 Tage → ja
		$this->assertTrue(Statistik::faelligNach($montag + 7 * 86400 + max($v, 3600), $montag + $v, 0, $k));
		// Fehlschlag vor einer Stunde → noch warten
		$this->assertFalse(Statistik::faelligNach($montag + 3 * 86400, 0, $montag + 3 * 86400 - 3600, $k));
		$this->assertTrue(Statistik::faelligNach($montag + 3 * 86400, 0, $montag + 3 * 86400 - Statistik::WIEDERHOLEN, $k));
	}

	public function testDatenNurBereicheUndErlaubteSchluessel(): void {
		$s = $this->statistik();
		$s->einschalten();
		$d = $s->daten();
		$this->assertSame(
			['v', 'kennung', 'app', 'app_version', 'nc', 'php', 'db', 'sprache', 'plus', 'nutzer', 'werte', 'funktionen'],
			array_keys($d),
		);
		$this->assertSame(Paket::APP_ID, $d['app']);
		$this->assertSame('1.2.3', $d['app_version']);
		$this->assertSame(35, $d['nc']);
		$this->assertSame(PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, $d['php']);
		$this->assertSame('mysql', $d['db']);
		$this->assertSame('de_DE', $d['sprache']);
		$this->assertFalse($d['plus']);
		$this->assertSame('11-50', $d['nutzer']);
		$this->assertSame(['kanaele' => '1-10', 'mails' => '100001-1000000', 'meldungen_30_tage' => '0'], $d['werte']);
		$this->assertSame(['e2e' => true, 'ip_schutz' => false], $d['funktionen']);
		foreach ($d['werte'] as $w) {
			$this->assertTrue(in_array($w, Bereich::KLEIN, true) || in_array($w, Bereich::GROSS, true));
		}
		// nichts aus der Instanz
		$json = json_encode($d, JSON_THROW_ON_ERROR);
		foreach (['cloud.example.com', 'ocabc123def4', '"37"', ':37'] as $verboten) {
			$this->assertStringNotContainsString($verboten, $json);
		}
	}

	public function testKennungNichtAusInstanzAbgeleitetUndNeu(): void {
		$s = $this->statistik();
		$s->einschalten();
		$a = (string)$s->kennung();
		$this->assertStringNotContainsString('ocabc123def4', $a);
		$s->neueKennung();
		$b = (string)$s->kennung();
		$this->assertNotSame($a, $b);
		// zweite Instanz mit gleicher instanceid bekommt eine andere Kennung
		$this->ablage = [];
		$s2 = $this->statistik();
		$s2->einschalten();
		$this->assertNotSame($b, $s2->kennung());
	}

	public function testAusschaltenStopptSofortUndLoeschtKennung(): void {
		$this->okServer();
		$s = $this->statistik();
		$s->einschalten();
		$s->ausschalten();
		$this->assertFalse($s->istAn());
		$this->assertNull($s->kennung());
		foreach (Statistik::ALLE as $k) {
			$this->assertArrayNotHasKey($k, $this->ablage);
		}
		for ($i = 0; $i < 14; $i++) {
			$this->jetzt = self::START + $i * 86400;
			$s->imHintergrund();
		}
		$this->assertSame([], $this->aufrufe);
		$s->neueKennung();
		$this->assertNull($s->kennung(), 'neue Kennung nur, wenn eingeschaltet');
	}

	public function testFehlerWirdGemerktUndSpaeterWiederholt(): void {
		$this->serverWirft('netz');
		$s = $this->statistik();
		$s->einschalten();
		$this->jetzt = gmmktime(23, 0, 0, 12, 17, 2026); // Donnerstag: Versatz (≤ 3 Tage) sicher vorbei
		$s->imHintergrund();
		$this->assertCount(1, $this->aufrufe);
		$this->assertSame('netz', $s->stand()['fehler']);
		$this->assertNull($s->stand()['gesendet']);
		$s->imHintergrund();
		$this->assertCount(1, $this->aufrufe, 'nicht sofort wieder');
		$this->okServer();
		$this->jetzt += Statistik::WIEDERHOLEN;
		$s->imHintergrund();
		$this->assertCount(2, $this->aufrufe);
		$this->assertNull($s->stand()['fehler']);
		$this->assertNotNull($s->stand()['gesendet']);
	}

	public function testUnerwarteteAntwortGiltAlsFehler(): void {
		$this->server = fn (): array => ['ok' => 'ja'];
		$s = $this->statistik();
		$s->einschalten();
		$this->jetzt = gmmktime(23, 0, 0, 12, 17, 2026);
		$s->imHintergrund();
		$this->assertSame('server_antwort', $s->stand()['fehler']);
	}

	public function testDeinstallierenSchaltetAus(): void {
		$s = $this->statistik();
		$s->einschalten();
		$meldungen = $this->createMock(Meldungen::class);
		(new Aufraeumen($this->speicher(), $this->createMock(IJobList::class), $meldungen, $this->config(), $this->appConfig()))
			->run($this->createMock(IOutput::class));
		foreach (Statistik::ALLE as $k) {
			$this->assertArrayNotHasKey($k, $this->ablage);
		}
	}

	public function testOhneAppQuelleNurGrunddaten(): void {
		$app = $this->createMock(IAppManager::class);
		$app->method('getAppVersion')->willReturn('kaputt<script>');
		$this->system['dbtype'] = 'mssql';
		$s = new Statistik($this->appConfig(), $this->config(), $app, $this->createMock(IUserManager::class), $this->createMock(IFactory::class), $this->uhr(), $this->lizenz(), $this->client(), $this->log);
		$d = $s->daten();
		$this->assertSame('0.0.0', $d['app_version']);
		$this->assertSame('andere', $d['db']);
		$this->assertSame('en', $d['sprache']);
		$this->assertSame([], $d['werte']);
		$this->assertSame([], $d['funktionen']);
		$this->assertSame('(new random identifier)', $d['kennung']);
	}
}
