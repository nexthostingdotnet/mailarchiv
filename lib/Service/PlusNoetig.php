<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Service;

/**
 * Eine Plus-Aktion ohne die nötige Funktion (oder über dem Kontingent). Controller antworten mit 403 plus_noetig.
 */
class PlusNoetig extends \RuntimeException {
	public function __construct(
		public readonly string $funktion,
	) {
		parent::__construct('plus_noetig');
	}
}
