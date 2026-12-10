<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Tests\Unit\Service;

use OCA\MailArchiv\Service\Archivierer;
use OCA\MailArchiv\Service\HaltService;
use OCA\MailArchiv\Service\LoeschService;
use OCA\MailArchiv\Service\Merker;
use OCA\MailArchiv\Service\ProtokollService;
use OCA\MailArchiv\Service\PruefService;
use OCA\MailArchiv\Service\Signatur;
use OCA\MailArchiv\Speicher\AppDataSpeicher;
use OCP\Files\IAppData;
use OCP\Files\SimpleFS\ISimpleFile;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;

/**
 * Sicherheitsprüfung 5: jeder Test stellt einen Angriff aus dem Bericht nach (Nummer im Testnamen). Angreifer ist, wer
 * in die Datenbank schreiben kann, aber weder die config.php noch die App-Daten hat. Was die echte Datenbank braucht
 * (Migration erneut auslösen, Holds und Speicherort in der Tabelle ändern, Kettenende abschneiden), prüft
 * tests/Integration/imap-integration.sh im Schritt „sicherheit-5“.
 */
class SicherheitFuenfTest extends TestCase {
	private const JETZT = 1_800_000_000;

	// ----- Nr. 109: Die Migration signiert einmalig und nie wieder -----

	/**
	 * Nr. 109 (Angriff): alle Signaturen in der Datenbank geleert, Migration erneut ausgelöst. Der Merker außerhalb der
	 * Datenbank steht auf „fertig“: es wird nichts signiert, die Datenbank wird gar nicht erst gefragt.
	 */
	public function testNr109MigrationSigniertNieWieder(): void {
		$nie = function (): bool {
			throw new \LogicException('darf nicht gefragt werden');
		};
		$this->assertSame('schon', ProtokollService::signierPlan(['bis' => 10, 'hash' => 'h', 'fertig' => true], $nie));
		$this->assertSame('merker_ungueltig', ProtokollService::signierPlan(false, $nie));
		$this->assertSame('fortgesetzt', ProtokollService::signierPlan(['bis' => 10, 'hash' => 'h', 'fertig' => false], $nie));
	}

	/** Nr. 109: Ohne Merker, aber mit Hochwasser oder signierten Zeilen wird nichts signiert; nur eine frische Kette. */
	public function testNr109OhneMerkerNurBeiFrischerKette(): void {
		$this->assertSame('vorhanden', ProtokollService::signierPlan(null, fn (): bool => true));
		$this->assertSame('neu', ProtokollService::signierPlan(null, fn (): bool => false));
	}

	/** Nr. 109 (Angriff): Merker ohne das Geheimnis fälschen oder seinen Inhalt ändern – er gilt dann als ungültig. */
	public function testNr109MerkerLaesstSichNichtFaelschen(): void {
		$dateien = [];
		$merker = new Merker($this->appData($dateien), new Signatur($this->konfig('geheim-1')));
		$merker->signiertSetzen(10, str_repeat('a', 64), true);
		$this->assertSame(['bis' => 10, 'hash' => str_repeat('a', 64), 'fertig' => true], $merker->signiert());

		$fremd = new Merker($this->appData($dateien), new Signatur($this->konfig('geheim-2')));
		$this->assertFalse($fremd->signiert(), 'mit anderem Geheimnis ungültig');

		$j = json_decode($dateien[Merker::SIGNIERT], true);
		$j['fertig'] = false;
		$dateien[Merker::SIGNIERT] = (string)json_encode($j);
		$this->assertFalse($merker->signiert(), 'geänderter Inhalt ungültig');

		$dateien[Merker::SIGNIERT] = str_repeat('x', 5000);
		$this->assertFalse($merker->signiert(), 'übergroße Datei wird nicht gelesen');
		unset($dateien[Merker::SIGNIERT]);
		$this->assertNull($merker->signiert());
	}

	// ----- Nr. 110: Die Löschentscheidung stützt sich nicht mehr auf unsignierte Tabellen -----

	/** Nr. 110 a (Angriff): Speicherort einer fälligen Mail auf die Datei einer geschützten Mail gesetzt. */
	public function testNr110aSpeicherortFolgtAusDerPruefsumme(): void {
		$a = str_repeat('a', 64);
		$b = str_repeat('b', 64);
		$this->assertNull(LoeschService::speicherGrund($a, 'appdata', AppDataSpeicher::schluesselFuer($a)));
		$this->assertSame('speicher_abweichung', LoeschService::speicherGrund($a, 'appdata', AppDataSpeicher::schluesselFuer($b)));
		$this->assertSame('speicher_abweichung', LoeschService::speicherGrund($a, 's3', AppDataSpeicher::schluesselFuer($a)));
		$this->assertSame('speicher_abweichung', LoeschService::speicherGrund('kaputt', 'appdata', 'eml/../x'));
	}

	/**
	 * Nr. 110 b (Angriff): Hold in der Tabelle als aufgehoben markiert, gelöscht oder sein Filter entschärft. Die
	 * signierten Einträge sagen etwas anderes: das Löschen wird gesperrt.
	 */
	public function testNr110bHoldsGegenSignierteEintraege(): void {
		$filter = ['suche' => 'Mietvertrag'];
		$e = [['seq' => 5, 'art' => 'halt_angelegt', 'daten' => ['halt' => 1, 'mails' => 3, 'filter_sha' => HaltService::filterSha($filter)]]];
		$zeile = ['id' => 1, 'filter' => json_encode($filter), 'aufgehoben_am' => null];
		$this->assertSame([], HaltService::abweichungen($e, [$zeile]));
		$this->assertSame([1], HaltService::abweichungen($e, [['aufgehoben_am' => self::JETZT] + $zeile]), 'aufgehoben nur in der Tabelle');
		$this->assertSame([1], HaltService::abweichungen($e, []), 'Zeile gelöscht');
		$this->assertSame([1], HaltService::abweichungen($e, [['filter' => json_encode(['suche' => 'xyz'])] + $zeile]), 'Filter geändert');
		$auf = array_merge($e, [['seq' => 9, 'art' => 'halt_aufgehoben', 'daten' => ['halt' => 1, 'mails' => 3]]]);
		$this->assertSame([], HaltService::abweichungen($auf, [['aufgehoben_am' => self::JETZT] + $zeile]), 'echt aufgehoben');
		$this->assertSame([], HaltService::abweichungen([], [$zeile]), 'nur in der Tabelle: schützt zusätzlich');
		$alt = [['seq' => 5, 'art' => 'halt_angelegt', 'daten' => ['halt' => 1, 'mails' => 3]]];
		$this->assertSame([1], HaltService::abweichungen($alt, [['aufgehoben_am' => self::JETZT] + $zeile]), 'auch Holds älterer Versionen');
	}

	/**
	 * Nr. 110 b (Angriff): Archivierungszeit, Server-Eingang oder Postfach in der Tabelle verschoben, damit die Mail aus
	 * einem Hold nach Zeitraum oder Postfach fällt.
	 */
	public function testNr110bZeitUndPostfachGegenSignierteEintraege(): void {
		$soll = ['archiviert_am' => 1000, 'server_eingang' => 900, 'postfaecher' => [3]];
		$m = ['archiviert_am' => 1000, 'eingang' => 900];
		$this->assertNull(LoeschService::tabellenGrund($m, $soll, [3, 4]));
		$this->assertSame('tabelle_abweichung', LoeschService::tabellenGrund(['archiviert_am' => 1] + $m, $soll, [3]));
		$this->assertSame('tabelle_abweichung', LoeschService::tabellenGrund(['eingang' => 1] + $m, $soll, [3]));
		$this->assertSame('tabelle_abweichung', LoeschService::tabellenGrund($m, $soll, [4]), 'Vorkommen im Postfach entfernt');
		$this->assertNull(LoeschService::tabellenGrund(['eingang' => 1] + $m, ['server_eingang' => false] + $soll, [3]), 'ältere Einträge ohne Server-Eingang');
	}

	/** Nr. 110: Frist in Tabelle und letztem Eintrag zurückgesetzt, früher protokolliert war sie länger. */
	public function testNr110FristNieKuerzerAlsProtokolliert(): void {
		$this->assertNull(LoeschService::fristGrund(500, ['frist' => 500, 'max' => 500], true));
		$this->assertSame('frist_abweichung', LoeschService::fristGrund(500, ['frist' => 500, 'max' => 900], true));
		$this->assertSame('frist_abweichung', LoeschService::fristGrund(400, ['frist' => 500, 'max' => 500], true));
		$this->assertNull(LoeschService::fristGrund(null, ['frist' => 500, 'max' => 900], false), 'einzeln: Frist zählt nicht');
	}

	/**
	 * Nr. 110 c (Angriff): Klasse geleert und archiviert_am zurückdatiert, damit der nächste Abruf eine abgelaufene Frist
	 * signiert. Die neue Frist zählt ab dem protokollierten Beginn und wird nie kürzer als die protokollierte.
	 */
	public function testNr110cAbrufVerkuerztKeineFrist(): void {
		$this->assertFalse(Archivierer::fristVerlaengert(100, null, null, 5000), 'abgelaufene Frist trotz geleerter Klasse');
		$this->assertFalse(Archivierer::fristVerlaengert(5000, null, null, 5000), 'gleich lang ändert nichts');
		$this->assertTrue(Archivierer::fristVerlaengert(6000, null, null, 5000), 'länger geht');
		$this->assertTrue(Archivierer::fristVerlaengert(6000, null, null, null), 'erste Klasse');
		$this->assertFalse(Archivierer::fristVerlaengert(6000, 2, null, null), 'Klasse ohne Ende bleibt ohne Ende');
		$this->assertFalse(Archivierer::fristVerlaengert(null, null, null, null));
	}

	// ----- Nr. 117 a: Eine Abweichung sperrt das Löschen -----

	/** Nr. 117 a (Angriff): späteren Verlängerungs-Eintrag gelöscht – die Kette hat eine Lücke, gelöscht wird nichts. */
	public function testNr117aAbweichungSperrtDasLoeschen(): void {
		$nie = function (): array {
			throw new \LogicException('darf nicht gefragt werden');
		};
		$this->assertSame('kette_fehler', LoeschService::freigabeGrund(['ok' => false, 'fertig' => true], $nie, $nie));
		$this->assertSame('kette_ungeprueft', LoeschService::freigabeGrund(['ok' => true, 'fertig' => false], $nie, $nie));
		$this->assertSame('kette_gekuerzt', LoeschService::freigabeGrund(['ok' => true, 'fertig' => true], fn (): array => ['kette_gekuerzt'], $nie));
		$this->assertSame('halt_abweichung', LoeschService::freigabeGrund(['ok' => true, 'fertig' => true], fn (): array => [], fn (): array => [7]));
		$this->assertNull(LoeschService::freigabeGrund(['ok' => true, 'fertig' => true], fn (): array => [], fn (): array => []));
	}

	// ----- Nr. 123: gefälschte Prüf-Zeilen steuern den Fortsetzungspunkt nicht -----

	/**
	 * Nr. 123 (Angriff): 400 unsignierte Prüf-Zeilen über dem letzten echten Eintrag. Die Prüfung beginnt nie hinter
	 * ihnen, und der Rückstand wird sofort gemeldet.
	 */
	public function testNr123GefaelschtePruefZeilen(): void {
		$echt = [['seq' => 100, 'zeit' => self::JETZT - 3600, 'daten' => ['kette_weiter' => 50, 'kette_fertig' => true, 'abgleich_fertig' => true]]];
		$st = PruefService::standAus($echt, null, self::JETZT);
		$this->assertSame(50, $st['kette_ab']);
		$this->assertSame(self::JETZT - 3600, $st['kette_ganz_am']);
		$st = PruefService::standAus($echt, 200, self::JETZT);
		$this->assertSame(50, $st['kette_ab'], 'echter Fortsetzungspunkt vor den gefälschten Zeilen');
		$echt[0]['daten']['kette_weiter'] = 300;
		$this->assertSame(200, PruefService::standAus($echt, 200, self::JETZT)['kette_ab'], 'nie hinter den gefälschten Zeilen');
		$this->assertGreaterThan(PruefService::RUECKSTAND, self::JETZT - $st['kette_ganz_am'], 'Rückstand wird gemeldet');
		$this->assertGreaterThan(PruefService::RUECKSTAND, self::JETZT - PruefService::standAus([], 200, self::JETZT)['abgleich_ganz_am']);
	}

	/**
	 * @param array<string, string> $dateien
	 */
	private function appData(array &$dateien): IAppData {
		$ordner = $this->createMock(ISimpleFolder::class);
		$ordner->method('fileExists')->willReturnCallback(function (string $n) use (&$dateien): bool {
			return isset($dateien[$n]);
		});
		$datei = function (string $n) use (&$dateien): ISimpleFile {
			$f = $this->createMock(ISimpleFile::class);
			$f->method('getSize')->willReturnCallback(function () use (&$dateien, $n): int {
				return strlen($dateien[$n] ?? '');
			});
			$f->method('getContent')->willReturnCallback(function () use (&$dateien, $n): string {
				return $dateien[$n] ?? '';
			});
			$f->method('putContent')->willReturnCallback(function ($c) use (&$dateien, $n): void {
				$dateien[$n] = (string)$c;
			});
			return $f;
		};
		$ordner->method('getFile')->willReturnCallback($datei);
		$ordner->method('newFile')->willReturnCallback(function (string $n, $c = null) use (&$dateien, $datei): ISimpleFile {
			$dateien[$n] = (string)$c;
			return $datei($n);
		});
		$app = $this->createMock(IAppData::class);
		$app->method('getFolder')->willReturn($ordner);
		return $app;
	}

	private function konfig(string $secret): IConfig {
		$m = $this->createMock(IConfig::class);
		$m->method('getSystemValueString')->willReturnCallback(fn (string $k, string $d = ''): string => $k === 'secret' ? $secret : $d);
		return $m;
	}
}
