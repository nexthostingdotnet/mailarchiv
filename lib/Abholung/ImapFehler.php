<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Abholung;

/**
 * Fehler der IMAP-Verbindung. getMessage() ist ein fester Code (für Log und Oberfläche), serverText() die bereinigte
 * Antwort des Servers (ohne Steuerzeichen, gekürzt). Zugangsdaten stehen nie darin.
 */
class ImapFehler extends \RuntimeException {
	private string $server;

	public function __construct(string $code, string $serverText = '') {
		parent::__construct($code);
		$t = preg_replace('/[\x00-\x1f\x7f]+/', ' ', $serverText) ?? '';
		$this->server = mb_substr(trim($t), 0, 200);
	}

	public function serverText(): string {
		return $this->server;
	}
}
