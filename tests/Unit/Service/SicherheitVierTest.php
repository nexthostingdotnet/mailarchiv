<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Tests\Unit\Service;

use OCA\MailArchiv\Mime\MimeLeser;
use OCA\MailArchiv\Service\Kette;
use OCA\MailArchiv\Service\LoeschService;
use OCA\MailArchiv\Service\ProtokollService;
use OCA\MailArchiv\Service\Signatur;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;

/**
 * Sicherheitsprüfung 4: jeder Test stellt einen Angriff aus dem Bericht nach (Nummer im Testnamen).
 * Was die Datenbank braucht (Nachhol-Löschung gegen echte Kette, Signatur der Kette nach der Migration, Fortsetzungspunkt
 * aus dem Protokoll, Hochwasser, verborgene Filter in den Listen), prüft tests/Integration/imap-integration.sh im
 * Schritt „sicherheit-4“.
 */
class SicherheitVierTest extends TestCase {
	private const JETZT = 1_800_000_000;

	// ----- Nr. 94: Nachhol-Löschung prüft vor dem Löschen alles frisch -----

	/**
	 * Nr. 94 (Angriff): richtig verketteter Eintrag „geloescht“ für eine Mail mit laufender Frist. Die Nachhol-Löschung
	 * prüft die Frist frisch (wie beim ersten Mal) und löscht nicht.
	 */
	public function testNr94NachholenPrueftFristFrisch(): void {
		$gefragt = [];
		$grund = LoeschService::nachholGrund(self::JETZT, ['zeit' => self::JETZT - 60, 'grund' => 'frist'],
			function (bool $nachFrist) use (&$gefragt): ?string {
				$gefragt[] = $nachFrist;
				return 'frist';
			}, fn (): bool => true);
		$this->assertSame('frist', $grund);
		$this->assertSame([true], $gefragt, 'Frist, Hold, Index und protokollierte Frist werden wie bei der Frist-Löschung geprüft');
	}

	/** Nr. 94: Legal Hold, der nach dem Eintrag gesetzt wurde, verhindert das Nachholen. */
	public function testNr94HoldGehtVor(): void {
		$this->assertSame('halt', LoeschService::nachholGrund(self::JETZT, ['zeit' => self::JETZT, 'grund' => 'frist'], fn (bool $f): ?string => 'halt', fn (): bool => true));
		$this->assertSame('halt', LoeschService::nachholGrund(self::JETZT, ['zeit' => self::JETZT, 'grund' => 'einzeln'], fn (bool $f): ?string => 'halt', fn (): bool => true));
	}

	/** Nr. 94 (Angriff): Eintrag „geloescht, einzeln“ ohne Freigabe durch eine zweite Person. */
	public function testNr94EinzelnNurMitFreigabe(): void {
		$this->assertSame('ohne_freigabe', LoeschService::nachholGrund(self::JETZT, ['zeit' => self::JETZT, 'grund' => 'einzeln'], fn (bool $f): ?string => null, fn (): bool => false));
		$this->assertNull(LoeschService::nachholGrund(self::JETZT, ['zeit' => self::JETZT, 'grund' => 'einzeln'], fn (bool $f): ?string => null, fn (): bool => true));
	}

	/** Nr. 94 (Angriff): alter oder vordatierter Eintrag, unbekannter Grund – nie nachholen. */
	public function testNr94NurJungeEintraegeMitBekanntemGrund(): void {
		$nie = function (bool $f): ?string {
			throw new \LogicException('darf nicht gefragt werden');
		};
		$this->assertSame('zu_alt', LoeschService::nachholGrund(self::JETZT, ['zeit' => self::JETZT - LoeschService::NACHHOLEN_BIS - 1, 'grund' => 'frist'], $nie, fn (): bool => true));
		$this->assertSame('zu_alt', LoeschService::nachholGrund(self::JETZT, ['zeit' => self::JETZT + 3600, 'grund' => 'frist'], $nie, fn (): bool => true));
		$this->assertSame('unbekannt', LoeschService::nachholGrund(self::JETZT, ['zeit' => self::JETZT, 'grund' => 'admin'], $nie, fn (): bool => true));
	}

	/** Nr. 94: echter Abbruch nach Fristablauf wird nachgeholt. */
	public function testNr94EchterAbbruchWirdNachgeholt(): void {
		$this->assertNull(LoeschService::nachholGrund(self::JETZT, ['zeit' => self::JETZT - 3600, 'grund' => 'frist'], fn (bool $f): ?string => null, fn (): bool => false));
	}

	/**
	 * Nr. 94 / Rest von 75 (Angriff ohne config.php): Wer nur in die Datenbank schreibt, kann zum Hash keine Signatur
	 * bilden – weder aus dem Hash allein noch mit einem anderen Geheimnis.
	 */
	public function testNr94SignaturBrauchtDasGeheimnis(): void {
		$sig = new Signatur($this->konfig('geheim-1'));
		$hash = Kette::hash(Kette::ANFANG, 1, self::JETZT, 'geloescht', 'system', str_repeat('a', 64), ['mail' => 7, 'grund' => 'frist']);
		$echt = $sig->von($hash);
		$this->assertTrue($sig->passt($echt, $hash));
		$this->assertFalse($sig->passt(hash('sha256', $hash), $hash));
		$this->assertFalse($sig->passt(null, $hash));
		$this->assertFalse($sig->passt('', $hash));
		$this->assertFalse((new Signatur($this->konfig('geheim-2')))->passt($echt, $hash));
	}

	/** Rest von 75 (Angriff): alte Zeile ändern und ihren Hash neu rechnen – die alte Signatur passt nicht mehr. */
	public function testNr75NeuGerechneterHashVerliertDieSignatur(): void {
		$sig = new Signatur($this->konfig('geheim-1'));
		$alt = Kette::hash(Kette::ANFANG, 5, self::JETZT, 'archiviert', 'system', str_repeat('b', 64), ['mail' => 5, 'frist_bis' => self::JETZT + 86400 * 3650]);
		$neu = Kette::hash(Kette::ANFANG, 5, self::JETZT, 'archiviert', 'system', str_repeat('b', 64), ['mail' => 5, 'frist_bis' => 1000]);
		$this->assertFalse($sig->passt($sig->von($alt), $neu));
	}

	/** Ohne `secret` in der config.php wird nichts signiert (lieber Fehler als eine Signatur mit leerem Schlüssel). */
	public function testOhneSecretKeineSignatur(): void {
		$this->expectException(\RuntimeException::class);
		(new Signatur($this->konfig('')))->von(str_repeat('0', 64));
	}

	// ----- Rest von 79: Suchwörter in den Listen von Holds, Prüfern und Einsichten -----

	/** Rest von 79 (Angriff): delegierter Verwalter liest GET /halt bzw. /einsicht und erfährt die Suchwörter. */
	public function testNr79SuchwoerterInListenVerborgen(): void {
		$f = ProtokollService::filterVerbergen(['suche' => 'Kündigung Müller', 'adressen' => ['chef@example.test'], 'von' => 1, 'bis' => 2, 'postfaecher' => [3]]);
		$this->assertSame(['suche' => 'verborgen', 'adressen' => ['verborgen'], 'von' => 1, 'bis' => 2, 'postfaecher' => [3]], $f);
		$this->assertStringNotContainsString('Müller', (string)json_encode($f));
		$this->assertSame(['von' => 1], ProtokollService::filterVerbergen(['von' => 1]));
	}

	// ----- Klasse von Nr. 100c im eigenen MIME-Zerleger -----

	/** Klasse von 100c (Angriff): 4 MB, 20-fach als eingebettete Mail verschachtelt – der Speicher vervielfacht sich nicht. */
	public function testNr100TiefVerschachtelteMailSprengtDenSpeicherNicht(): void {
		$innen = "Subject: innen\r\n\r\n" . str_repeat("Zeile mit Inhalt\r\n", intdiv(4 * 1024 * 1024, 18));
		for ($i = 0; $i < 20; $i++) {
			$innen = "Subject: Ebene $i\r\nContent-Type: message/rfc822\r\n\r\n" . $innen;
		}
		$vorher = memory_get_peak_usage();
		$t = MimeLeser::lesen($innen);
		$this->assertLessThan(64 * 1024 * 1024, memory_get_peak_usage() - $vorher);
		$this->assertSame('message/rfc822', $t->typ);
		$this->assertNotNull($t->nachricht, 'die ersten Ebenen werden weiter zerlegt');
	}

	private function konfig(string $secret): IConfig {
		$m = $this->createMock(IConfig::class);
		$m->method('getSystemValueString')->willReturnCallback(fn (string $k, string $d = ''): string => $k === 'secret' ? $secret : $d);
		return $m;
	}
}
