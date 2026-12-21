<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Zeitstempel;

/**
 * Grund, warum ein Zeitstempel nicht kam oder nicht passt. Gründe (kurz, für Protokoll und Seite):
 * netz, lokal, http, groesse, format, abgelehnt, signatur, wurzel, zweck, hash, nonce, zeit, keine_wurzel, openssl, aus, limit
 */
final class ZeitstempelFehler extends \RuntimeException {
	public function __construct(
		public readonly string $grund,
		string $detail = '',
	) {
		parent::__construct($grund . ($detail !== '' ? ': ' . $detail : ''));
	}
}
