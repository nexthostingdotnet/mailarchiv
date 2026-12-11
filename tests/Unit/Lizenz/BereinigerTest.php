<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.0.0 – erzeugt aus pakete/lizenz/tests/BereinigerTest.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Tests\Unit\Lizenz;

use OCA\MailArchiv\Lizenz\Bereich;
use OCA\MailArchiv\Lizenz\Bereiniger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Diagnosebericht: Bereinigung von Log-Texten und Zahlenbereiche der Statistik. Die Zeilen sind echten Nextcloud-Logs
 * nachgebaut (Datenbankfehler, IMAP, SMTP, Dateizugriff, Ausnahmen mit Pfaden).
 */
class BereinigerTest extends TestCase {
	private const BEKANNT = ['cloud.firma-muster.de', '/srv/nextcloud-daten', 'anna.schmidt', 'nc_prod', 'ocx8a7d6f5e4'];

	/** @return array<string, array{0: string, 1: list<string>}> Zeile, Teile, die danach NICHT mehr vorkommen dürfen */
	public static function zeilen(): array {
		return [
			'IMAP-Login mit Mail und Host' => [
				'IMAP login failed for mailbox max.mustermann@firma-muster.de on imap.firma-muster.de:993 (AUTHENTICATIONFAILED) from 203.0.113.45',
				['max.mustermann', 'firma-muster.de', '203.0.113.45', 'imap.firma-muster'],
			],
			'Datenbankfehler mit zitiertem Wert' => [
				"An exception occurred while executing a query: SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'Rechnung 2026-0042 Müller GmbH' for key 'erechnung_beleg_nr'",
				['Rechnung 2026-0042', 'Müller GmbH'],
			],
			'Datenordner und Nutzerordner' => [
				'File not found: /srv/nextcloud-daten/anna.schmidt/files/Meldungen/Hinweis Vorstand.pdf',
				['/srv/nextcloud-daten', 'anna.schmidt', 'Hinweis Vorstand', 'Meldungen/'],
			],
			'Fremder Datenordner (unbekannt)' => [
				'Could not open /var/lib/nc-data/peter/files/Steuer/Beleg.xml for reading',
				['/var/lib/nc-data', 'peter', 'Steuer', 'Beleg.xml'],
			],
			'URL mit Token in der Abfrage' => [
				'Request to https://cloud.firma-muster.de/index.php/apps/meldestelle/f/abc?token=Zx81kLmn0pQrStUv failed',
				['cloud.firma-muster.de', 'Zx81kLmn0pQrStUv', 'https://'],
			],
			'Passwort und Bearer' => [
				'SMTP auth failed: password=Sommer2026! user=info Authorization: Bearer eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxIn0.abc',
				['Sommer2026!', 'eyJhbGciOiJIUzI1NiJ9'],
			],
			'IPv6 und Instanzkennung' => [
				'Connection from 2001:db8:85a3::8a2e:370:7334 refused, instance ocx8a7d6f5e4',
				['2001:db8', '8a2e', 'ocx8a7d6f5e4'],
			],
			'Windows-Pfad und Datenbankname' => [
				'Backup to C:\\Users\\Erika\\Desktop\\export.zip failed for database nc_prod',
				['Erika', 'Desktop', 'nc_prod'],
			],
			'Lange Kennungen und Hashes' => [
				'Signature mismatch for blob 9f86d081884c7d659a2feaa0c55ad015a3bf4f1b2b0b822cd15d6c15b0f00a08 and message <CAF8x2Lm4qR7tY0zPq9WnE3rT5uV@mail.gmail.com>',
				['9f86d081884c7d65', 'CAF8x2Lm4qR7tY0zPq9WnE3rT5uV', 'mail.gmail.com'],
			],
			'Anführungszeichen deutsch' => [
				'Betreff „Verdacht auf Bestechung in Abteilung 3“ konnte nicht gespeichert werden',
				['Verdacht auf Bestechung'],
			],
			'Steuerzeichen und Zeilenumbruch' => [
				"Fehler\nZeile 2 mit kontakt@example.org\r\n\t und mehr",
				['kontakt@example.org', "\n", "\t"],
			],
		];
	}

	/** @param list<string> $verboten */
	#[DataProvider('zeilen')]
	public function testZeileEnthaeltNichtsPersoenliches(string $zeile, array $verboten): void {
		$aus = Bereiniger::text($zeile, self::BEKANNT);
		foreach ($verboten as $v) {
			$this->assertStringNotContainsStringIgnoringCase($v, $aus, "»{$v}« steht noch in: $aus");
		}
		$this->assertLessThanOrEqual(Bereiniger::MAX_LAENGE, mb_strlen($aus));
	}

	public function testWasPassiertIstBleibtLesbar(): void {
		$aus = Bereiniger::text('IMAP login failed for mailbox max@firma.de on 10.0.0.5 (AUTHENTICATIONFAILED) at 12:30:15');
		$this->assertSame('IMAP login failed for mailbox [email] on [ip] (AUTHENTICATIONFAILED) at 12:30:15', $aus);

		$aus = Bereiniger::text('SQLSTATE[HY000] [2002] Connection refused');
		$this->assertSame('SQLSTATE[HY000] [2002] Connection refused', $aus);

		$aus = Bereiniger::text('Call to a member function getId() on null in /var/www/html/custom_apps/erechnung/lib/Service/Ablage.php:88');
		$this->assertSame('Call to a member function getId() on null in custom_apps/erechnung/lib/Service/Ablage.php:88', $aus);

		$aus = Bereiniger::text('Error in /var/www/nextcloud/lib/private/AppFramework/Http/Dispatcher.php line 9');
		$this->assertSame('Error in lib/private/AppFramework/Http/Dispatcher.php line 9', $aus);
	}

	public function testCodeDateiImDatenordnerWirdTrotzdemVersteckt(): void {
		$aus = Bereiniger::text('Loaded /mnt/data/lib/hans/files/lib/boese.php');
		$this->assertSame('Loaded [path]', $aus);
	}

	public function testLangerTextWirdGekuerzt(): void {
		$aus = Bereiniger::text(str_repeat('abc ', 200));
		$this->assertSame(Bereiniger::MAX_LAENGE, mb_strlen($aus));
		$this->assertStringEndsWith('…', $aus);
	}

	public function testUngueltigesUtf8(): void {
		$aus = Bereiniger::text("Fehler \xC3\x28 im Text");
		$this->assertTrue(mb_check_encoding($aus, 'UTF-8'));
	}

	public function testKurzeBekannteWerteErsetzenNichtJedesWort(): void {
		// Nutzer „al“ (2 Zeichen) darf nicht jedes „al“ im Text verstecken
		$this->assertSame('Fatal error', Bereiniger::text('Fatal error', ['al']));
	}

	public function testKlasseUndDatei(): void {
		$this->assertSame('OCA\\Meldestelle\\Service\\Fehler', Bereiniger::klasse('\\OCA\\Meldestelle\\Service\\Fehler'));
		$this->assertSame('?', Bereiniger::klasse('Hallo max@firma.de'));
		$this->assertSame('lib/Service/Fall.php', Bereiniger::datei('/var/www/nc/apps/meldestelle/lib/Service/Fall.php', 'meldestelle'));
		$this->assertSame('Dispatcher.php', Bereiniger::datei('/home/max/nc/lib/private/AppFramework/Http/Dispatcher.php', 'meldestelle'));
		$this->assertSame('[path]', Bereiniger::datei('/srv/daten/max/files/Bericht vertraulich.docx', 'meldestelle'));
		$this->assertSame('Fall.php', Bereiniger::datei('/srv/apps/meldestelle/../../x/Fall.php', 'meldestelle'));
	}

	// ---------- Zahlenbereiche ----------

	/** @return array<string, array{0: int, 1: string, 2: string}> Zahl, klein, gross */
	public static function bereiche(): array {
		return [
			'negativ' => [-5, '0', '0'],
			'null' => [0, '0', '0'],
			'eins' => [1, '1-10', '1-1000'],
			'zehn' => [10, '1-10', '1-1000'],
			'elf' => [11, '11-50', '1-1000'],
			'50' => [50, '11-50', '1-1000'],
			'51' => [51, '51-250', '1-1000'],
			'250' => [250, '51-250', '1-1000'],
			'251' => [251, '251-1000', '1-1000'],
			'1000' => [1000, '251-1000', '1-1000'],
			'1001' => [1001, '1001-5000', '1001-10000'],
			'5000' => [5000, '1001-5000', '1001-10000'],
			'5001' => [5001, '5001+', '1001-10000'],
			'10001' => [10001, '5001+', '10001-100000'],
			'eine Million' => [1000000, '5001+', '100001-1000000'],
			'mehr' => [1000001, '5001+', '1000001+'],
		];
	}

	#[DataProvider('bereiche')]
	public function testBereiche(int $n, string $klein, string $gross): void {
		$this->assertSame($klein, Bereich::klein($n));
		$this->assertSame($gross, Bereich::gross($n));
		$this->assertContains(Bereich::klein($n), Bereich::KLEIN);
		$this->assertContains(Bereich::gross($n), Bereich::GROSS);
	}
}
