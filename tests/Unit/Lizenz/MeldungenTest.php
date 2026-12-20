<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.5.0 – erzeugt aus pakete/lizenz/tests/MeldungenTest.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Tests\Unit\Lizenz;

use OCA\MailArchiv\Controller\LizenzController;
use OCA\MailArchiv\Lizenz\Aufraeumen;
use OCA\MailArchiv\Lizenz\FunktionenEinschraenkung;
use OCA\MailArchiv\Lizenz\FunktionenQuelle;
use OCA\MailArchiv\Lizenz\Lizenz;
use OCA\MailArchiv\Lizenz\LizenzPruefJob;
use OCA\MailArchiv\Lizenz\Meldungen;
use OCA\MailArchiv\Lizenz\Speicher;
use OCA\MailArchiv\Lizenz\Uebersicht;
use OCP\AppFramework\Services\IInitialState;
use OCP\BackgroundJob\IJobList;
use OCP\IConfig;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\Migration\IOutput;
use OCP\Notification\IManager;
use OCP\Notification\INotification;

/** Meldungen, Übersicht (kein Klartext-Schlüssel), Aufräumen und Statuscodes. */
class MeldungenTest extends LizenzTestCase {
	private const TAG = 86400;
	/** @var list<array{0: string, 1: ?string, 2: ?string}> was, art, nutzer */
	private array $gesendet = [];

	private function meldungen(): Meldungen {
		$manager = $this->createMock(IManager::class);
		$manager->method('createNotification')->willReturnCallback(function (): INotification {
			$n = $this->createMock(INotification::class);
			$werte = ['user' => null, 'objekt' => null];
			$n->method('setApp')->willReturnSelf();
			$n->method('setDateTime')->willReturnSelf();
			$n->method('setSubject')->willReturnSelf();
			$n->method('setUser')->willReturnCallback(function (string $u) use ($n, &$werte): INotification {
				$werte['user'] = $u;
				return $n;
			});
			$n->method('setObject')->willReturnCallback(function (string $t, string $id) use ($n, &$werte): INotification {
				$werte['objekt'] = $id;
				return $n;
			});
			$n->method('getUser')->willReturnCallback(function () use (&$werte): string {
				return (string)$werte['user'];
			});
			$n->method('getObjectId')->willReturnCallback(function () use (&$werte): string {
				return (string)$werte['objekt'];
			});
			return $n;
		});
		$manager->method('notify')->willReturnCallback(function (INotification $n): void {
			$this->gesendet[] = ['senden', $n->getObjectId(), $n->getUser()];
		});
		$manager->method('markProcessed')->willReturnCallback(function (INotification $n): void {
			$this->gesendet[] = ['weg', $n->getObjectId() ?: null, null];
		});
		$admin = $this->createMock(IUser::class);
		$admin->method('getUID')->willReturn('admin');
		$admin->method('isEnabled')->willReturn(true);
		$aus = $this->createMock(IUser::class);
		$aus->method('getUID')->willReturn('gesperrt');
		$aus->method('isEnabled')->willReturn(false);
		$gruppe = $this->createMock(IGroup::class);
		$gruppe->method('getUsers')->willReturn([$admin, $aus]);
		$gruppen = $this->createMock(IGroupManager::class);
		$gruppen->method('get')->with('admin')->willReturn($gruppe);
		return new Meldungen($this->lizenz(), $this->speicher(), $manager, $gruppen, $this->uhr());
	}

	/** @return list<string> */
	private function gesendeteArten(): array {
		return array_values(array_map(static fn (array $g): string => (string)$g[1], array_filter($this->gesendet, static fn (array $g): bool => $g[0] === 'senden')));
	}

	public function testOhneSchluesselNichts(): void {
		$m = $this->meldungen();
		$this->assertSame([], $m->faellige());
		$m->aktualisieren();
		$this->assertSame([], $this->gesendet);
	}

	public function testKulanzAbTagDreiGenauEinmal(): void {
		[$dienst] = $this->dienst();
		$dienst->schluesselSetzen($this->kaufSchluessel());
		$this->jetzt = self::START + 2 * self::TAG;
		$this->meldungen()->aktualisieren();
		$this->assertSame([], $this->gesendeteArten(), 'Kulanz, aber erst Tag 2');
		$this->jetzt = self::START + 3 * self::TAG;
		$this->meldungen()->aktualisieren();
		$this->jetzt = self::START + 4 * self::TAG;
		$this->meldungen()->aktualisieren();
		$this->assertSame(['kulanz'], $this->gesendeteArten(), 'nur einmal, nur an aktive Admins');
		$this->assertSame('admin', $this->gesendet[0][2]);
		// Server wieder erreichbar: Meldung wird zurückgezogen
		[$dienst] = $this->dienst();
		$dienst->pruefen();
		$this->meldungen()->aktualisieren();
		$this->assertContains(['weg', 'kulanz', null], $this->gesendet);
		// neuer Ausfall: neue Meldung
		$this->jetzt += 3 * self::TAG;
		$this->meldungen()->aktualisieren();
		$this->assertSame(['kulanz', 'kulanz'], $this->gesendeteArten());
	}

	public function testAblaufUndBelegt(): void {
		[$dienst] = $this->dienst();
		$dienst->schluesselSetzen($this->kaufSchluessel());
		$this->jetzt = self::START + 15 * self::TAG;
		$this->meldungen()->aktualisieren();
		$this->assertContains('aus', $this->gesendeteArten());
		$this->assertNotContains('kulanz', $this->gesendeteArten(), 'abgelaufen ist keine Kulanz');
		$this->serverLehntAb('instanz_belegt');
		[$dienst] = $this->dienst();
		$dienst->pruefen();
		$this->meldungen()->aktualisieren();
		$this->assertContains('belegt', $this->gesendeteArten());
		$this->assertContains(['weg', 'aus', null], $this->gesendet);
	}

	public function testTestEndeSiebenTageUndMorgen(): void {
		[$dienst] = $this->dienst();
		$ende = self::START + 30 * self::TAG;
		$this->server = function (string $e, array $f) use ($ende): array {
			$d = $this->daten($e, $f);
			$d['art'] = 'test';
			$d['stufe'] = 'test';
			$d['gueltig_bis'] = self::zeit($ende);
			$d['frist_bis'] = self::zeit(min($this->jetzt + 14 * self::TAG, $ende));
			return $this->umschlag($d);
		};
		$dienst->testStarten();
		$this->jetzt = self::START + 22 * self::TAG;
		[$dienst] = $this->dienst();
		$dienst->pruefen();
		$this->meldungen()->aktualisieren();
		$this->assertSame([], $this->gesendeteArten(), '8 Tage vor Ende noch nichts');
		$this->jetzt = self::START + 23 * self::TAG;
		$this->meldungen()->aktualisieren();
		$this->assertSame(['test_7'], $this->gesendeteArten());
		$this->jetzt = self::START + 29 * self::TAG + 60;
		[$dienst] = $this->dienst();
		$dienst->pruefen();
		$this->meldungen()->aktualisieren();
		$this->meldungen()->aktualisieren();
		$this->assertSame(['test_7', 'test_1'], $this->gesendeteArten());
		$this->assertContains(['weg', 'test_7', null], $this->gesendet);
	}

	public function testUebersichtOhneKlartextSchluessel(): void {
		[$dienst] = $this->dienst();
		$k = $this->kaufSchluessel();
		$dienst->schluesselSetzen($k);
		$u = new Uebersicht($this->lizenz(), $this->speicher(), $dienst, $this->quelle(), $this->schluessel(), $this->uhr());
		$admin = json_encode($u->fuerAdmin(), JSON_THROW_ON_ERROR);
		$this->assertStringNotContainsString($k, $admin);
		$this->assertStringNotContainsString(str_replace('-', '', $k), $admin);
		$this->assertStringContainsString(substr($k, -4), $admin, 'verdeckte Form zeigt das Prüfzeichen');
		$alle = $u->fuerAlle();
		$this->assertSame(['zustand', 'art', 'stufe', 'plaetze', 'funktionen', 'frist_bis', 'gueltig_bis', 'test_moeglich', 'admin', 'testserver'], array_keys($alle));
		$this->assertFalse($alle['test_moeglich'], 'mit Schlüssel kein Testangebot');
		$this->assertSame('aktiv', $alle['zustand']);
		$this->assertSame(['f1', 'f2'], $alle['funktionen']);
		$this->assertIsString($alle['gueltig_bis'], 'Plus läuft: Laufzeit für den Kurzstatus');
		$this->assertFalse($alle['testserver'], 'ohne Admin-Sitzung kein Testserver-Hinweis');
		$this->assertTrue($u->fuerAdmin()['testmodus']);
		$this->assertSame(
			[['f1', true, null], ['f2', true, null], ['f3', false, null]],
			array_map(static fn (array $f): array => [$f['name'], $f['an'], $f['eingeschraenkt']], $u->fuerAdmin()['funktionen']),
			'ohne FunktionenEinschraenkung: nie eingeschränkt',
		);
		$state = $this->createMock(IInitialState::class);
		$state->expects($this->once())->method('provideLazyInitialState')->with('lizenz', $this->isInstanceOf(\Closure::class));
		$u->bereitstellen($state);
	}

	/** W07: freigeschaltet, aber gerade eingeschränkt (z. B. im Test nur Schnellcheck) – dritter Zustand mit Erklärung. */
	public function testUebersichtEingeschraenkteFunktion(): void {
		[$dienst] = $this->dienst();
		$dienst->schluesselSetzen($this->kaufSchluessel());
		$quelle = new class implements FunktionenQuelle, FunktionenEinschraenkung {
			public ?Lizenz $erhalten = null;
			public function plusFunktionen(): array {
				return ['f1' => 'Funktion 1', 'f2' => 'Funktion 2', 'f3' => 'Funktion 3'];
			}
			public function plaetzeAusStufe(string $stufe): ?int {
				return null;
			}
			public function plaetzeBezeichnung(): ?string {
				return null;
			}
			public function plaetzeGenutzt(): ?int {
				return null;
			}
			public function eingeschraenkt(Lizenz $lizenz): array {
				$this->erhalten = $lizenz;
				// f3 ist nicht freigeschaltet: bleibt „nicht aktiv“, auch wenn die Quelle ihn nennt
				return ['f2' => 'Nur Schnellcheck', 'f3' => 'egal'];
			}
		};
		$u = new Uebersicht($this->lizenz(), $this->speicher(), $dienst, $quelle, $this->schluessel(), $this->uhr());
		$this->assertSame(
			[['f1', true, null], ['f2', true, 'Nur Schnellcheck'], ['f3', false, null]],
			array_map(static fn (array $f): array => [$f['name'], $f['an'], $f['eingeschraenkt']], $u->fuerAdmin()['funktionen']),
		);
		$this->assertInstanceOf(Lizenz::class, $quelle->erhalten);
		$this->assertSame(['f1', 'f2'], $u->fuerAlle()['funktionen'], 'Kurzstand unverändert: Durchsetzung bleibt bei der App');
	}

	public function testAufraeumenLoeschtAllesAusserImWartungsmodus(): void {
		[$dienst] = $this->dienst();
		$dienst->schluesselSetzen($this->kaufSchluessel());
		$jobs = $this->createMock(IJobList::class);
		$jobs->expects($this->once())->method('remove')->with(LizenzPruefJob::class);
		$this->system['maintenance'] = true;
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueBool')->willReturnCallback(fn (string $k, bool $d = false): bool => (bool)($this->system[$k] ?? $d));
		$out = $this->createMock(IOutput::class);
		(new Aufraeumen($this->speicher(), $jobs, $this->meldungen(), $config))->run($out);
		$this->assertArrayHasKey(Speicher::SCHLUESSEL, $this->ablage, 'Wartungsmodus: nichts gelöscht');
		$this->system['maintenance'] = false;
		(new Aufraeumen($this->speicher(), $jobs, $this->meldungen(), $config))->run($out);
		$this->assertSame([], $this->ablage);
		$this->assertContains(['weg', null, null], $this->gesendet);
		$this->assertSame(0, count(array_filter($this->aufrufe, static fn (array $a): bool => $a['endpunkt'] === 'freigeben')), 'kein Netzaufruf beim Deinstallieren');
	}

	public function testStatuscodes(): void {
		$this->assertSame(400, LizenzController::status('format'));
		$this->assertSame(409, LizenzController::status('schluessel_vorhanden'));
		$this->assertSame(429, LizenzController::status('gedrosselt'));
		$this->assertSame(503, LizenzController::status('sodium_fehlt'));
		$this->assertSame(502, LizenzController::status('antwort_ungueltig'));
	}
}
