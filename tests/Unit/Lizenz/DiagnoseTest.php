<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.0.0 – erzeugt aus pakete/lizenz/tests/DiagnoseTest.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Tests\Unit\Lizenz;

use OCA\MailArchiv\Lizenz\Diagnose;
use OCA\MailArchiv\Lizenz\DiagnoseQuelle;
use OCA\MailArchiv\Lizenz\Lizenz;
use OCA\MailArchiv\Lizenz\Paket;
use OCA\MailArchiv\Lizenz\Statistik;
use OCP\App\IAppManager;
use OCP\BackgroundJob\IJobList;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use OCP\Log\IFileBased;
use OCP\Log\ILogFactory;
use OCP\Log\IWriter;

/**
 * Diagnosebericht: kein Schlüssel, kein Inhaber, keine Adresse; Log-Zeilen der App bereinigt, fremde Apps weggelassen,
 * im strengen Modus (Meldestelle) ohne Meldungstext.
 */
class DiagnoseTest extends LizenzTestCase {
	private string $logDatei = '';
	private bool $streng = false;

	protected function setUp(): void {
		parent::setUp();
		$this->logDatei = (string)tempnam(sys_get_temp_dir(), 'nhdiag');
		$this->system['datadirectory'] = '/srv/nextcloud-daten';
		$this->system['dbname'] = 'nc_prod';
		$this->system['dbhost'] = 'db-intern.firma.lan';
		$this->system['mail_domain'] = 'firma-muster.de';
		$this->system['log_type'] = 'file';
		$this->system['dbtype'] = 'pgsql';
	}

	protected function tearDown(): void {
		@unlink($this->logDatei);
		parent::tearDown();
	}

	private function namensraum(): string {
		return 'OCA\\' . explode('\\', Lizenz::class)[1] . '\\';
	}

	/**
	 * Eine Zeile wie im nextcloud.log (JSON je Zeile).
	 *
	 * @param array<string, mixed>|null $ausnahme
	 */
	private function zeile(int $stufe, string $app, string $text, ?array $ausnahme = null, string $nutzer = 'anna.schmidt', string $zeit = '2026-12-11T10:15:42+00:00'): string {
		$z = [
			'reqId' => 'Zx81kLmn0pQrStUvWx12',
			'level' => $stufe,
			'time' => $zeit,
			'remoteAddr' => '203.0.113.9',
			'user' => $nutzer,
			'app' => $app,
			'method' => 'POST',
			'url' => '/index.php/apps/' . $app . '/api/x?token=geheim123',
			'message' => $text,
			'userAgent' => 'Mozilla/5.0 (X11; Linux x86_64)',
			'version' => '35.0.3.2',
		];
		if ($ausnahme !== null) {
			$z['exception'] = $ausnahme;
		}
		return json_encode($z, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
	}

	private function quelleDiagnose(): DiagnoseQuelle {
		$streng = &$this->streng;
		return new class($streng) implements DiagnoseQuelle {
			public function __construct(
				private bool &$streng,
			) {
			}
			public function gesundheit(): array {
				return ['kanaele_aktiv' => 2, 'schluessel_ort' => 'server max@firma.de', 'Böse' => 'x', 'menue_link' => true];
			}
			public function nutzung(): array {
				return [];
			}
			public function nutzungGross(): array {
				return [];
			}
			public function funktionenAktiv(): array {
				return [];
			}
			public function erweiterungen(): array {
				return ['imap', '../boese'];
			}
			public function streng(): bool {
				return $this->streng;
			}
		};
	}

	private function diagnose(): Diagnose {
		$app = $this->createMock(IAppManager::class);
		$app->method('getAppVersion')->willReturn('1.2.3');
		$app->method('getAppInfo')->willReturn([
			'background-jobs' => ['job' => [$this->namensraum() . 'Lizenz\\LizenzPruefJob', $this->namensraum() . 'Job\\Aufraeumen']],
			'dependencies' => ['nextcloud' => ['@attributes' => ['min-version' => '31', 'max-version' => '35']]],
		]);
		$app->method('getEnabledApps')->willReturn(['files', 'dav', Paket::APP_ID]);
		$nutzer = $this->createMock(IUserManager::class);
		$nutzer->method('countSeenUsers')->willReturn(23);
		$schreiber = $this->createMockForIntersectionOfInterfaces([IWriter::class, IFileBased::class]);
		$schreiber->method('getLogFilePath')->willReturn($this->logDatei);
		$logs = $this->createMock(ILogFactory::class);
		$logs->method('get')->willReturn($schreiber);
		$ich = $this->createMock(IUser::class);
		$ich->method('getUID')->willReturn('admin-erika');
		$ich->method('getDisplayName')->willReturn('Erika Mustermann');
		$ich->method('getEMailAddress')->willReturn('erika@firma-muster.de');
		$session = $this->createMock(IUserSession::class);
		$session->method('getUser')->willReturn($ich);
		$l10n = $this->createMock(IFactory::class);
		$statistik = new Statistik($this->appConfig(), $this->config(), $app, $nutzer, $l10n, $this->uhr(), $this->lizenz(), $this->client(), $this->log);
		$jobs = $this->createMock(IJobList::class);
		$jobs->method('getJobsIterator')->willReturn([]);
		return new Diagnose($this->config(), $this->appConfig(), $app, $jobs, $logs, $nutzer, $this->uhr(), $this->lizenz(), $this->speicher(), $statistik, $session, $this->quelleDiagnose());
	}

	private function logSchreiben(string ...$zeilen): void {
		file_put_contents($this->logDatei, implode("\n", $zeilen) . "\n");
	}

	private function realistischesLog(): void {
		$ns = $this->namensraum();
		$a = Paket::APP_ID;
		$this->logSchreiben(
			'kaputte Zeile ohne JSON',
			$this->zeile(1, $a, 'Info zu Fall 4711 von anna.schmidt'),
			$this->zeile(3, 'files', 'Fremde App: Datei /srv/nextcloud-daten/bob/files/x.pdf fehlt', null, 'bob'),
			$this->zeile(3, $a, 'IMAP login failed for max.mustermann@firma-muster.de on imap.firma-muster.de (AUTHENTICATIONFAILED) from 198.51.100.7'),
			$this->zeile(3, $a, 'IMAP login failed for max.mustermann@firma-muster.de on imap.firma-muster.de (AUTHENTICATIONFAILED) from 198.51.100.7'),
			$this->zeile(4, 'index', 'Ausnahme in der App', [
				'Exception' => $ns . 'Db\\FallNichtGefunden',
				'Message' => "Fall 'Bestechung im Einkauf' von anna.schmidt nicht gefunden",
				'Code' => 0,
				'File' => '/var/www/html/custom_apps/' . $a . '/lib/Db/FallMapper.php',
				'Line' => 88,
				'Trace' => [['file' => '/home/anna.schmidt/x.php']],
			], 'carla'),
			$this->zeile(2, $a, 'Lizenzprüfung fehlgeschlagen: netz'),
			$this->zeile(3, $a, 'Upload in /srv/nextcloud-daten/anna.schmidt/files/Meldestelle/Hinweis.pdf von https://cloud.example.com/s/AbCdEf123 fehlgeschlagen, DB nc_prod auf db-intern.firma.lan'),
		);
	}

	public function testLogZeilenBereinigtUndZusammengefasst(): void {
		$this->realistischesLog();
		$text = implode("\n", $this->diagnose()->logZeilen());
		foreach (['anna.schmidt', 'max.mustermann', 'firma-muster.de', '198.51.100.7', '203.0.113.9', 'bob', 'carla', 'nextcloud-daten', 'Hinweis.pdf', 'cloud.example.com', 'AbCdEf123', 'nc_prod', 'db-intern', 'Bestechung', '4711', 'geheim123', 'Mozilla', '/var/www', '/home/'] as $verboten) {
			$this->assertStringNotContainsString($verboten, $text, "»{$verboten}« steht im Bericht:\n$text");
		}
		$this->assertStringContainsString('(2x)', $text, 'gleiche Fehler zusammengefasst');
		$this->assertStringContainsString('error IMAP login failed for [email] on [host] (AUTHENTICATIONFAILED) from [ip]', $text);
		$this->assertStringContainsString('Db\\FallNichtGefunden at lib/Db/FallMapper.php:88', $text);
		$this->assertStringContainsString('2026-12-11 10:15', $text);
		$this->assertStringNotContainsString('Fremde App', $text);
		$this->assertStringNotContainsString('Info zu Fall', $text, 'Info-Stufe nicht');
	}

	public function testStrengOhneMeldungstext(): void {
		$this->streng = true;
		$this->realistischesLog();
		$text = implode("\n", $this->diagnose()->logZeilen());
		$this->assertStringNotContainsString('IMAP', $text);
		$this->assertStringNotContainsString('Upload', $text);
		$this->assertStringNotContainsString('nicht gefunden', $text, 'auch kein Text der Ausnahme');
		$this->assertStringContainsString('(message omitted)', $text);
		$this->assertStringContainsString('Db\\FallNichtGefunden at lib/Db/FallMapper.php:88', $text);
		$this->assertStringContainsString('Lizenzprüfung fehlgeschlagen: netz', $text, 'eigene feste Meldungen des Pakets bleiben');
	}

	public function testOhneLogDateiOderAnderesLog(): void {
		@unlink($this->logDatei);
		$this->assertSame(['(log file not readable)'], $this->diagnose()->logZeilen());
		$this->system['log_type'] = 'syslog';
		$this->assertSame(['(not available: log_type is syslog)'], $this->diagnose()->logZeilen());
	}

	public function testLeeresLog(): void {
		$this->logSchreiben($this->zeile(3, 'files', 'anderes'));
		$this->assertStringStartsWith('(none found', $this->diagnose()->logZeilen()[0]);
	}

	public function testNurDasEndeEinerGrossenDateiWirdGelesen(): void {
		$z = $this->zeile(3, Paket::APP_ID, 'alt');
		$fh = fopen($this->logDatei, 'wb');
		$this->assertIsResource($fh);
		fwrite($fh, $z . "\n");
		fwrite($fh, str_repeat($this->zeile(1, 'files', str_repeat('x', 200)) . "\n", intdiv(Diagnose::LOG_BYTES, 300) + 10));
		fwrite($fh, $this->zeile(3, Paket::APP_ID, 'neu') . "\n");
		fclose($fh);
		$text = implode("\n", $this->diagnose()->logZeilen());
		$this->assertStringContainsString('neu', $text);
		$this->assertStringNotContainsString(' alt', $text);
		$ende = Diagnose::ende($this->logDatei, 100);
		$this->assertIsString($ende);
		$this->assertStringStartsWith('{', $ende === '' ? '{' : $ende);
	}

	public function testBerichtOhneSchluesselInhaberUndAdresse(): void {
		[$dienst] = $this->dienst();
		$schluessel = $this->kaufSchluessel();
		$dienst->schluesselSetzen($schluessel);
		$this->realistischesLog();
		$bericht = $this->diagnose()->bericht();
		foreach ([$schluessel, str_replace('-', '', $schluessel), 'Muster GmbH', 'cloud.example.com', 'ocabc123def4', 'admin-erika', 'Erika Mustermann', 'erika@', 'max@firma.de', '/srv/', 'nc_prod', 'db-intern'] as $verboten) {
			$this->assertStringNotContainsString($verboten, $bericht, "»{$verboten}« steht im Bericht");
		}
		foreach (['[App]', 'version: 1.2.3', '[Nextcloud]', 'database: pgsql', 'users_seen: 11-50', '[PHP]', 'ext.sodium:', 'ext.imap:', '[Background jobs]', 'job.LizenzPruefJob: not registered', '[License]', 'state: aktiv', 'key_stored: yes', '[Usage statistics]', 'enabled: no', '[Checks of this app]', 'kanaele_aktiv: 2', 'menue_link: yes', 'nextcloud_min_max: 31-35'] as $soll) {
			$this->assertStringContainsString($soll, $bericht);
		}
		$this->assertStringNotContainsString('ext.../boese', $bericht);
		$this->assertStringNotContainsString('Böse', $bericht);
		$this->assertStringContainsString('schluessel_ort: server [email]', $bericht);
	}
}
