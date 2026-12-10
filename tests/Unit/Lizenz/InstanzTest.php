<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.0.0 – erzeugt aus pakete/lizenz/tests/InstanzTest.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Tests\Unit\Lizenz;

use OCA\MailArchiv\Lizenz\Instanz;
use PHPUnit\Framework\TestCase;

class InstanzTest extends TestCase {
	public function testVektoren(): void {
		foreach (LizenzTestCase::vektoren()['instanz'] as $fall) {
			$i = Instanz::berechnen($fall['instanceid'], $fall['overwrite_cli_url'], $fall['trusted_domains'], $fall['secret']);
			$this->assertSame($fall['host'], $i->host, $fall['notiz']);
			$this->assertSame($fall['pfad'], $i->pfad, $fall['notiz']);
			$this->assertSame($fall['instanz'], $i->instanz, $fall['notiz']);
			$this->assertSame($fall['ort'], $i->ort, $fall['notiz']);
			$this->assertSame($fall['kennung'], $i->kennung, $fall['notiz']);
			$this->assertSame($fall['kennung_v1'], $i->kennungV1, $fall['notiz']);
			$this->assertSame($fall['instanz_v1'], $i->instanzV1, $fall['notiz']);
			$this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $i->instanz);
			$this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $i->ort);
		}
	}

	public function testSchreibweiseAendertNichts(): void {
		$basis = Instanz::berechnen('id1', 'https://cloud.example.com', []);
		foreach (['https://CLOUD.example.com', 'https://cloud.example.com:443', 'http://cloud.example.com:8080/', 'https://cloud.example.com.', 'cloud.example.com'] as $url) {
			$i = Instanz::berechnen('id1', $url, []);
			$this->assertSame($basis->instanz, $i->instanz, $url);
			$this->assertSame($basis->ort, $i->ort, $url);
		}
	}

	public function testIdnGleichPunycode(): void {
		$a = Instanz::berechnen('id1', 'https://bücher.example', []);
		$b = Instanz::berechnen('id1', 'https://xn--bcher-kva.example', []);
		$this->assertSame($b->instanz, $a->instanz);
	}

	public function testAndererHostAendertAlles(): void {
		$a = Instanz::berechnen('id1', 'https://a.example.com', []);
		$b = Instanz::berechnen('id1', 'https://b.example.com', []);
		$this->assertNotSame($a->instanz, $b->instanz);
		$this->assertNotSame($a->ort, $b->ort);
	}

	public function testAndereInstanceIdAendertNurInstanz(): void {
		$a = Instanz::berechnen('id1', 'https://a.example.com', []);
		$b = Instanz::berechnen('id2', 'https://a.example.com', []);
		$this->assertNotSame($a->instanz, $b->instanz);
		$this->assertSame($a->ort, $b->ort);
	}

	public function testOhneCliUrlErsterTrustedDomain(): void {
		$a = Instanz::berechnen('id1', '', ['', 'cloud.example.com:8443', 'x.example.com']);
		$this->assertSame('cloud.example.com', $a->host);
		$this->assertSame(Instanz::berechnen('id1', 'https://cloud.example.com', [])->instanz, $a->instanz);
	}

	public function testPfadZaehlt(): void {
		$a = Instanz::berechnen('id1', 'https://example.com/nextcloud', []);
		$b = Instanz::berechnen('id1', 'https://example.com/', []);
		$this->assertNotSame($a->instanz, $b->instanz);
		$this->assertSame('/nextcloud', $a->pfad);
	}

	/**
	 * Sicherheit-3, Befund 60: Die instanceid ist öffentlich (Name des Sitzungs-Cookies). Wer nur sie kennt, kann
	 * weder Kennung noch instanz rechnen – beide hängen am Geheimnis der config.php.
	 */
	public function testKennungBrauchtDasGeheimnis(): void {
		$echt = Instanz::berechnen('ocabc123def4', 'https://cloud.example.com', [], 'geheim-der-nextcloud');
		$dritter = Instanz::berechnen('ocabc123def4', 'https://cloud.example.com', []); // nur die öffentliche instanceid
		$this->assertNotSame($echt->kennung, $dritter->kennung);
		$this->assertNotSame($echt->instanz, $dritter->instanz);
		$this->assertSame($echt->kennungV1, $dritter->kennungV1, 'v1 ist öffentlich rechenbar – darum nur zur Umstellung');
		$this->assertSame($echt->ort, $dritter->ort, 'ort hängt nur an der Adresse');
		$v1 = $echt->alsV1();
		$this->assertSame($echt->kennungV1, $v1->kennung);
		$this->assertSame($echt->instanzV1, $v1->instanz);
		$this->assertSame($echt->adresse(), $v1->adresse());
	}

	/** Befund 43: Kein Validierungsmuster des Pakets lässt einen Zeilenumbruch am Ende durch. */
	public function testMusterOhneZeilenumbruchAmEnde(): void {
		$k = \OCA\MailArchiv\Lizenz\Schluessel::erzeugen('M');
		$this->assertSame(1, preg_match(\OCA\MailArchiv\Lizenz\Schluessel::MUSTER, $k));
		$this->assertSame(0, preg_match(\OCA\MailArchiv\Lizenz\Schluessel::MUSTER, $k . "\n"));
		$this->assertNull(\OCA\MailArchiv\Lizenz\Schluessel::normalisieren($k . "\n" . 'X'));
		foreach (glob(__DIR__ . '/../php/*.php') ?: [] as $datei) {
			$code = (string)file_get_contents($datei);
			preg_match_all("~preg_match\('([/#])\^.*?([a-zA-Z]*)'~", $code, $m, PREG_SET_ORDER);
			preg_match_all("~MUSTER = '([/#])\^.*?([a-zA-Z]*)'~", $code, $m2, PREG_SET_ORDER);
			foreach ([...$m, ...$m2] as $treffer) {
				if (str_contains($treffer[0], '$' . $treffer[1])) {
					$this->assertStringContainsString('D', $treffer[2], basename($datei) . ': ' . $treffer[0]);
				}
			}
		}
	}
}
