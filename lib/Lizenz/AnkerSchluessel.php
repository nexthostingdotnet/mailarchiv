<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.1.0 – erzeugt aus pakete/lizenz/php/AnkerSchluessel.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Lizenz;

use OCP\IConfig;

/**
 * Öffentliche Anker-Schlüssel des Lizenzservers (Ed25519, kid => base64, 32 Byte), getrennt von den Lizenzschlüsseln
 * (SCHNITTSTELLE 3.13). Jeder je verwendete Anker-Schlüssel bleibt für immer in dieser Liste, damit Quittungen zehn
 * Jahre prüfbar bleiben; die Werte stehen zusätzlich öffentlich in docs/ANKER-SCHLUESSEL.md.
 *
 * Testschlüssel nur über config.php ('nh_lizenz' => ['test_pubkeys' => ['anker-2026t' => '<base64>']]) und nur im
 * Testmodus (Paket::testmodus()). Ein Release kann keine fremden Anker-Schlüssel annehmen.
 *
 * @psalm-api
 */
class AnkerSchluessel {
	/** @var array<string, string> */
	public const EINGEBAUT = [
		'anker-2026a' => 'U+O1SSHwqwSpeUVj6YYC9JkIANYo1vcc30KHuOT6c18=', // aktiv
		'anker-2026b' => 't/dzLCsE89qBdKqKj7SKu3flupqVgVMvfFtu+UkimLs=', // Reserve, privater Teil offline
	];

	public function __construct(
		private IConfig $config,
	) {
	}

	/** Roher 32-Byte-Schlüssel zu einer Anker-kid oder null. */
	public function fuer(string $kid): ?string {
		if (!str_starts_with($kid, 'anker-')) {
			return null;
		}
		$b64 = self::EINGEBAUT[$kid] ?? $this->test()[$kid] ?? null;
		if ($b64 === null) {
			return null;
		}
		$roh = base64_decode($b64, true);
		return $roh !== false && strlen($roh) === 32 ? $roh : null;
	}

	/** @return array<string, string> */
	private function test(): array {
		if (!Paket::testmodus()) {
			return [];
		}
		$nh = (array)$this->config->getSystemValue('nh_lizenz', []);
		$aus = [];
		if (!isset($nh['test_pubkeys']) || !is_array($nh['test_pubkeys'])) {
			return [];
		}
		foreach (array_filter($nh['test_pubkeys'], 'is_string') as $kid => $wert) {
			if (is_string($kid) && preg_match('/^anker-[a-z0-9-]{1,25}$/D', $kid) === 1 && !isset(self::EINGEBAUT[$kid])) {
				$aus[$kid] = $wert;
			}
		}
		return $aus;
	}
}
