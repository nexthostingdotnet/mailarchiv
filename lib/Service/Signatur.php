<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Service;

use OCP\IConfig;

/**
 * Signatur jedes Protokolleintrags: HMAC-SHA-256 über seinen Hash, Schlüssel abgeleitet aus `secret` in der config.php
 * (Sicherheit-4 Nr. 94, Rest von 75). Der Hash allein hat kein Geheimnis: Wer nur in die Datenbank schreiben kann,
 * hängt sonst richtig verkettete Einträge an oder rechnet die Kette ab einer Stelle neu. Ohne die config.php kann er
 * keine passende Signatur bilden.
 *
 * Die Kette selbst (Hash, vorher) bleibt ohne Geheimnis nachrechenbar, für Prüfer und Siegel. `secret` muss mit der
 * config.php gesichert werden; ohne sie sind auch die verschlüsselten Postfach-Passwörter verloren.
 */
class Signatur {
	private ?string $schluessel = null;

	public function __construct(
		private IConfig $config,
	) {
	}

	public function von(string $hash): string {
		return hash_hmac('sha256', $hash, $this->schluessel());
	}

	public function passt(?string $sig, string $hash): bool {
		return $sig !== null && $sig !== '' && hash_equals($this->von($hash), $sig);
	}

	private function schluessel(): string {
		if ($this->schluessel === null) {
			$secret = $this->config->getSystemValueString('secret', '');
			if ($secret === '') {
				throw new \RuntimeException('kein_secret');
			}
			$this->schluessel = hash_hmac('sha256', 'nh-mailarchiv-protokoll-v1', $secret, true);
		}
		return $this->schluessel;
	}
}
