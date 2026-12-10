<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Abholung;

/**
 * Zeitbudget eines Laufs: Jobs hören nach einem Paket sauber auf, wenn das Budget verbraucht ist, und setzen beim
 * nächsten Lauf fort. null = ohne Grenze (occ).
 */
final class Zeitbudget {
	private float $ende;

	public function __construct(?int $sekunden) {
		$this->ende = $sekunden === null ? INF : microtime(true) + $sekunden;
	}

	public static function fuerJob(bool $cron): self {
		return new self($cron ? 240 : 20);
	}

	public function abgelaufen(): bool {
		return microtime(true) >= $this->ende;
	}
}
