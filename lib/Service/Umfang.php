<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Service;

/**
 * Welche Mails jemand sehen darf. Wird an genau einer Stelle (ZugriffService) gebaut und von SucheService in jede
 * Abfrage übersetzt – auch Einzelabrufe (Mail, Anhang, Original) laufen über dieselbe Bedingung.
 */
final class Umfang {
	/**
	 * @param list<int>|null $postfaecher Postfächer (null = alle; [] = keines)
	 * @param list<string> $journalAdressen eigene Kennungen: Journal-Mails mit diesen Adressen
	 * @param list<string> $adressen nur Mails mit einer dieser Adressen (Einsicht/Prüfer-Filter)
	 * @param list<int>|null $klassen nur diese Aufbewahrungsklassen
	 * @param list<int> $ausnahmen ausgenommene Mails (Prüfer)
	 */
	public function __construct(
		public readonly string $wer,
		public readonly ?array $postfaecher,
		public readonly array $journalAdressen = [],
		public readonly ?int $von = null,
		public readonly ?int $bis = null,
		public readonly array $adressen = [],
		public readonly ?array $klassen = null,
		public readonly ?string $suche = null,
		public readonly array $ausnahmen = [],
		public readonly ?int $prueferId = null,
		public readonly ?int $einsichtId = null,
		/** Zeitraum auch über Server-Eingang und Archivierung (Legal Hold: im Zweifel mehr festhalten) */
		public readonly bool $zeitWeit = false,
	) {
	}

	public function istLeer(): bool {
		return $this->postfaecher === [] && $this->journalAdressen === [];
	}

	/** Akteur fürs Protokoll */
	public function akteur(): string {
		if ($this->prueferId !== null) {
			return 'pruefer:' . $this->prueferId;
		}
		return $this->wer;
	}
}
