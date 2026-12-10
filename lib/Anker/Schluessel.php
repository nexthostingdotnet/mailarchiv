<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Anker;

/**
 * Öffentliche Anker-Schlüssel (Ed25519, base64). Jeder je verwendete Schlüssel bleibt für immer in dieser Liste, damit
 * Belege zehn Jahre prüfbar bleiben. anker-2026a: am 10.12.2026 auf apps01 erzeugt (aktiv), anker-2026b: Reserve, offline.
 * Testschlüssel nur über config.php „mailarchiv.test_anker“ (lokal anker-2026t; eingebaute kids gehen vor).
 */
final class Schluessel {
	/** @var array<string, string> */
	private const LISTE = [
		'anker-2026a' => 'U+O1SSHwqwSpeUVj6YYC9JkIANYo1vcc30KHuOT6c18=',
		'anker-2026b' => 't/dzLCsE89qBdKqKj7SKu3flupqVgVMvfFtu+UkimLs=',
	];

	/** @return array<string, string> */
	public static function alle(): array {
		return self::LISTE;
	}
}
