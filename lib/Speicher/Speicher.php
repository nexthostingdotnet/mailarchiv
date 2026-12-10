<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Speicher;

/**
 * Ablage der Mails, Schlüssel = SHA-256 der Rohdaten. Einmal geschrieben wird nie überschrieben.
 * Phase 3 ergänzt S3Speicher (Object Lock) mit sperre()/halt(); der App-Daten-Speicher kann keine echte Sperre.
 */
interface Speicher {
	public function art(): string;

	/**
	 * Schreibt den Strom unter seiner Prüfsumme. Liegt die Datei schon da (gleiche Prüfsumme), passiert nichts.
	 * Der Strom kann danach geschlossen sein (Nextcloud schließt ihn beim Schreiben selbst).
	 *
	 * @param resource $strom
	 * @return string Speicherschlüssel
	 */
	public function schreiben($strom, string $sha256, int $groesse): string;

	/** @return resource */
	public function lesen(string $schluessel);

	public function vorhanden(string $schluessel): bool;

	public function groesse(string $schluessel): ?int;

	public function loeschen(string $schluessel): void;
}
