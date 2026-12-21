<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Zeitstempel;

/** Geprüfter RFC-3161-Stempel: Zeit der Stelle (genTime, UTC), Seriennummer (Hex), Name der Stelle, Richtlinie (OID) */
final class Stempel {
	public function __construct(
		public readonly int $zeit,
		public readonly string $serien,
		public readonly string $aussteller,
		public readonly string $policy,
	) {
	}
}
