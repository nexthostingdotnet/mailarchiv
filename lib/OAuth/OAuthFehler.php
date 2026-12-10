<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\OAuth;

/** Fehler beim Token-Abruf. Enthält nur einen festen Code und den Fehlercode des Anbieters, nie Tokens. */
class OAuthFehler extends \RuntimeException {
	public function __construct(
		string $code,
		public readonly string $anbieterCode = '',
	) {
		parent::__construct($code);
	}
}
