<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.0.0 – erzeugt aus pakete/lizenz/php/OeffentlicheSchluessel.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Lizenz;

use OCP\IConfig;

/**
 * Öffentliche Ed25519-Schlüssel des Lizenzservers (kid => base64, 32 Byte).
 *
 * 2026a = aktiv (privater Teil nur auf dem Lizenzserver), 2026b = Reserve (privater Teil offline bei Erik).
 *
 * Live-Schlüssel seit 10.12.2026: 2026a auf apps01 (lizenz.nexthosting.net) erzeugt, 2026b offline in der WSL; beide
 * privat nur mit age verschlüsselt gesichert (docs/BETRIEB.md 4). Die Entwicklungsschlüssel aus /srv/nc-dev/lizenz-schluessel/
 * gelten hier nicht mehr – lokale Tests nutzen test_pubkeys. ops/release.sh baut kein Release, solange ENTWICKLUNG true
 * ist oder ein Wert null ist.
 *
 * Test-Überschreibung nur über config.php ('nh_lizenz' => ['test_pubkeys' => ['dev' => '<base64>']]) und nur,
 * wenn Paket::testmodus() an ist. Test-Schlüssel dürfen keine eingebaute kid überschreiben.
 *
 * @psalm-api
 */
class OeffentlicheSchluessel {
	/** true = die eingebauten Werte sind Entwicklungs-Schlüssel (kein Release möglich) */
	public const ENTWICKLUNG = false;

	/** @var array<string, string|null> */
	public const EINGEBAUT = [
		'2026a' => '6e88tIQ9T0ue/Dslu9d6Vwq+DKeM7HB8JvESGTyFnKE=', // aktiv, apps01
		'2026b' => 'HsLxordLWXclG2X6PIZRY9Q5eDnGMjbRQCWhzN7V9wY=', // Reserve, offline
	];

	/** @var array<string, string>|null */
	private ?array $testSchluessel = null;

	public function __construct(
		private IConfig $config,
	) {
	}

	/** Roher 32-Byte-Schlüssel zu einer kid oder null (unbekannt, Platzhalter oder kaputt). */
	public function fuer(string $kid): ?string {
		if (array_key_exists($kid, self::EINGEBAUT)) {
			return self::dekodieren(self::EINGEBAUT[$kid]);
		}
		return self::dekodieren($this->testSchluessel()[$kid] ?? null);
	}

	/** true, wenn config.php Test-Schlüssel oder eine Test-Adresse setzt (Plus-Seite zeigt dann ein rotes Band). */
	public function testModus(): bool {
		if (!Paket::testmodus()) {
			return false;
		}
		$nh = (array)$this->config->getSystemValue('nh_lizenz', []);
		return !empty($nh['test_url']) || !empty($nh['test_pubkeys']);
	}

	/** @return array<string, string> */
	private function testSchluessel(): array {
		if ($this->testSchluessel === null) {
			$this->testSchluessel = [];
			if (!Paket::testmodus()) {
				return $this->testSchluessel;
			}
			$nh = (array)$this->config->getSystemValue('nh_lizenz', []);
			if (isset($nh['test_pubkeys']) && is_array($nh['test_pubkeys'])) {
				foreach (array_filter($nh['test_pubkeys'], 'is_string') as $kid => $wert) {
					if (is_string($kid) && preg_match('/^[a-z0-9-]{1,32}$/D', $kid) === 1
						&& !array_key_exists($kid, self::EINGEBAUT)) {
						$this->testSchluessel[$kid] = $wert;
					}
				}
			}
		}
		return $this->testSchluessel;
	}

	private static function dekodieren(?string $b64): ?string {
		if ($b64 === null || $b64 === '') {
			return null;
		}
		$roh = base64_decode($b64, true);
		if ($roh === false || strlen($roh) !== 32) {
			return null;
		}
		return $roh;
	}
}
