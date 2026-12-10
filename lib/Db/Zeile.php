<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Db;

/**
 * Typsichere Lesehilfen für Datenbankzeilen (alle drei Datenbanken liefern Zahlen teils als Text).
 */
final class Zeile {
	/** @param array<array-key, mixed> $z */
	public static function int(array $z, string $k): int {
		$v = $z[$k] ?? 0;
		return is_numeric($v) ? (int)$v : 0;
	}

	/** @param array<array-key, mixed> $z */
	public static function intOderNull(array $z, string $k): ?int {
		$v = $z[$k] ?? null;
		return is_numeric($v) ? (int)$v : null;
	}

	/** @param array<array-key, mixed> $z */
	public static function str(array $z, string $k): string {
		$v = $z[$k] ?? '';
		return is_scalar($v) ? (string)$v : '';
	}

	/** @param array<array-key, mixed> $z */
	public static function strOderNull(array $z, string $k): ?string {
		$v = $z[$k] ?? null;
		return is_scalar($v) ? (string)$v : null;
	}

	/**
	 * @param array<array-key, mixed> $z
	 * @return array<array-key, mixed>
	 */
	public static function json(array $z, string $k): array {
		$v = $z[$k] ?? null;
		if (!is_string($v) || $v === '') {
			return [];
		}
		$d = json_decode($v, true);
		return is_array($d) ? $d : [];
	}

	/**
	 * Zeilen aus einem Ergebnis als Liste von Arrays.
	 *
	 * @return list<array<string, mixed>>
	 */
	public static function alle(\OCP\DB\IResult $r): array {
		$aus = [];
		while (($z = $r->fetch()) !== false) {
			$aus[] = $z;
		}
		$r->closeCursor();
		return $aus;
	}

	/** @return array<string, mixed>|null */
	public static function eine(\OCP\DB\IResult $r): ?array {
		$z = $r->fetch();
		$r->closeCursor();
		if (!is_array($z)) {
			return null;
		}
		/** @var array<string, mixed> $z */
		return $z;
	}
}
