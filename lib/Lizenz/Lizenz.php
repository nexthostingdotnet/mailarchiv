<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.1.0 – erzeugt aus pakete/lizenz/php/Lizenz.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Lizenz;

use OCP\AppFramework\Utility\ITimeFactory;

/**
 * DIE Schnittstelle für den App-Code. Liest nur den gespeicherten Umschlag (kein Netzaufruf), prüft dessen
 * Signatur bei jedem Laden neu und rechnet den Zustand aus. Je Anfrage wird höchstens einmal geladen.
 *
 *   if (!$this->lizenz->hat('fristen')) { … Plus-Aktion ablehnen … }
 *
 * Lesen und Exportieren vorhandener Daten darf nie an die Lizenz gebunden werden (docs/SCHNITTSTELLE.md 3.8).
 *
 * @psalm-api
 */
class Lizenz {
	private bool $geladen = false;
	private Zustand $zustand = Zustand::Keine;
	private ?Antwort $antwort = null;
	private ?string $hinweis = null;

	public function __construct(
		private Speicher $speicher,
		private OeffentlicheSchluessel $schluessel,
		private ITimeFactory $zeit,
		private FunktionenQuelle $quelle,
		private InstanzQuelle $instanzen,
	) {
	}

	/**
	 * Für Plus-Aktionen außerhalb von Controllern (Hintergrundjobs, occ-Befehle, Dienste):
	 *   $this->lizenz->verlange('fristen');   // wirft PlusNoetig, wenn die Funktion nicht an ist
	 *
	 * @throws PlusNoetig
	 */
	public function verlange(string $funktion): void {
		if (!$this->hat($funktion)) {
			throw new PlusNoetig($funktion);
		}
	}

	/** „Lizenziert für …“ (Firma laut Shop-Konto) aus der signierten Antwort; null bei Test oder ohne Lizenz. */
	public function inhaber(): ?string {
		$this->laden();
		return $this->antwort?->inhaber;
	}

	/** Ende der Überlappung, wenn die Lizenz gerade auf eine andere Nextcloud umzieht. */
	public function ueberlappungBis(): ?int {
		$this->laden();
		return $this->antwort?->ueberlappungBis;
	}

	public function zustand(): Zustand {
		$this->laden();
		return $this->zustand;
	}

	/** Ist die Plus-Funktion $funktion gerade freigeschaltet? */
	public function hat(string $funktion): bool {
		$this->laden();
		return $this->zustand->plusAn() && $this->antwort !== null && in_array($funktion, $this->antwort->funktionen, true);
	}

	/** @return list<string> freigeschaltete Funktionen (leer, wenn Plus aus ist) */
	public function funktionen(): array {
		$this->laden();
		return $this->zustand->plusAn() && $this->antwort !== null ? $this->antwort->funktionen : [];
	}

	/** Stufe (m1, e2, a, test …) oder null, wenn Plus aus ist. */
	public function stufe(): ?string {
		$this->laden();
		return $this->zustand->plusAn() ? $this->antwort?->stufe : null;
	}

	/** Plätze: null = keine Lizenz (Plus aus), 0 = unbegrenzt. */
	public function plaetze(): ?int {
		$this->laden();
		if (!$this->zustand->plusAn() || $this->antwort === null) {
			return null;
		}
		if ($this->antwort->plaetze !== null) {
			return $this->antwort->plaetze;
		}
		return $this->antwort->stufe !== null ? $this->quelle->plaetzeAusStufe($this->antwort->stufe) : null;
	}

	/** „art“ der Lizenz (abo/test) aus der letzten gültigen Antwort, auch wenn sie abgelaufen ist. */
	public function art(): ?string {
		$this->laden();
		return $this->antwort?->art;
	}

	public function gueltigBis(): ?int {
		$this->laden();
		return $this->antwort?->gueltigBis;
	}

	public function fristBis(): ?int {
		$this->laden();
		return $this->antwort?->fristBis;
	}

	public function endetAm(): ?int {
		$this->laden();
		return $this->antwort?->endetAm;
	}

	/** Grund einer Ablehnung durch den Server (gesperrt, instanz_belegt …). */
	public function grund(): ?string {
		$this->laden();
		return $this->antwort?->grund;
	}

	/** Hinweis für die Plus-Seite: „systemzeit“ (lokal erkannt) oder ein Code des Servers (zahlung_offen, update_empfohlen). */
	public function hinweis(): ?string {
		$this->laden();
		return $this->hinweis ?? $this->antwort?->hinweis;
	}

	/** Die zuletzt gespeicherte, gerade erneut geprüfte Antwort. */
	public function antwort(): ?Antwort {
		$this->laden();
		return $this->antwort;
	}

	public function sodiumVorhanden(): bool {
		return Sodium::vorhanden();
	}

	/** Nach jeder Änderung durch LizenzDienst aufrufen. */
	public function vergessen(): void {
		$this->geladen = false;
	}

	private function laden(): void {
		if ($this->geladen) {
			return;
		}
		$this->geladen = true;
		$this->zustand = Zustand::Keine;
		$this->antwort = null;
		$this->hinweis = null;

		$schluessel = $this->speicher->schluessel();
		$umschlag = $this->speicher->umschlag();
		$gespeichert = $this->speicher->instanz();
		if ($schluessel === null || $umschlag === null || $gespeichert === null || !$this->sodiumVorhanden()) {
			return;
		}
		// Geprüft wird gegen die FRISCH gerechnete Kennung dieser Nextcloud, nie gegen den gespeicherten Wert: Eine aus
		// einer anderen Nextcloud kopierte Antwort (samt gespeicherter Kennung) schaltet hier nichts frei (Befund 1).
		// Sicherheit-2, Befund 1: Antwort::pruefen vergleicht zusätzlich kennung und adresse mit den frischen Werten.
		$aktuell = $this->instanzen->aktuell();
		if ($aktuell->instanzV1 !== '' && hash_equals($gespeichert, $aktuell->instanzV1)) {
			// Antwort aus der Zeit vor der Kennung v2 (Befund 60): gilt bis zur nächsten Prüfung weiter, die die Bindung
			// beim Server umstellt – gegen die alten, ebenfalls frisch gerechneten Werte geprüft
			$aktuell = $aktuell->alsV1();
		} elseif (!hash_equals($gespeichert, $aktuell->instanz)) {
			// Adresse oder Installation hat sich geändert: Plus aus bis zur nächsten Prüfung (der Job meldet den Umzug sofort)
			$this->zustand = Zustand::Abgelaufen;
			$this->hinweis = 'instanz_geaendert';
			return;
		}
		try {
			// gespeicherter Wert zählt nur, wenn die Signatur noch stimmt und er zu Schlüssel und Instanz gehört
			$antwort = Antwort::pruefen($umschlag, $this->schluessel, $aktuell, null, Schluessel::fingerabdruck($schluessel));
		} catch (LizenzFehler) {
			// veränderter oder nicht mehr prüfbarer Wert (z. B. Schlüsselwechsel des Servers): Plus aus, „Jetzt prüfen“ repariert
			$this->zustand = Zustand::Abgelaufen;
			$this->hinweis = 'speicher_ungueltig';
			return;
		}
		// Sicherheit-3, Befund 59: Nur eine Antwort auf eine selbst gesendete Anfrage zählt. Eine von außen eingespielte
		// (per curl für eine zweite Nextcloud mit derselben Kennung geholt) hat eine Nonce, die diese App nie gesendet hat.
		if (!in_array($antwort->nonce, $this->speicher->gesendet(), true)) {
			$this->zustand = Zustand::Abgelaufen;
			// Noch kein Kettenwert: Stand einer älteren App-Version (gerade aktualisiert). Plus bleibt aus, bis die
			// nächste Prüfung (sofort fällig, Uebersicht stößt sie beim Seitenaufruf an) eine eigene Antwort bringt.
			// „wird geprüft“ statt „abgelaufen“, damit Admins nach dem Update nicht erschrecken (Gesamtprüfung Runde 3).
			$this->hinweis = $this->speicher->hatKette() ? 'speicher_ungueltig' : 'wird_geprueft';
			return;
		}
		$this->antwort = $antwort;
		$this->zustand = $this->berechnen($antwort, $this->zeit->getTime(), $this->speicher->letzterErfolg());
	}

	/** Letzter Erfolg, höchstens die Ausstellzeit der gespeicherten Antwort (der Wert selbst ist unsigniert, Befund 59). */
	public static function letzterKontakt(Antwort $a, int $letzterErfolg): int {
		return min($letzterErfolg, $a->ausgestellt);
	}

	private function berechnen(Antwort $a, int $jetzt, int $letzterErfolg): Zustand {
		// Uhr deutlich vor dem letzten Kontakt: zurückgestellte oder kaputte Systemzeit
		if ($jetzt + Paket::UHR_TOLERANZ < max($letzterErfolg, $a->ausgestellt, $this->speicher->zeitMax())) {
			$this->hinweis = 'systemzeit';
			return Zustand::Abgelaufen;
		}
		if (!$a->gueltig) {
			return match ($a->grund) {
				'gesperrt' => Zustand::Gesperrt,
				'instanz_belegt', 'umzug_limit' => Zustand::Belegt,
				default => Zustand::Abgelaufen,
			};
		}
		if ($a->fristBis === null || $jetzt > $a->fristBis) {
			return Zustand::Abgelaufen;
		}
		if ($a->endetAm !== null && $jetzt > $a->endetAm) {
			return Zustand::Abgelaufen;
		}
		if ($a->art === 'test') {
			return ($a->gueltigBis !== null && $jetzt > $a->gueltigBis) ? Zustand::Abgelaufen : Zustand::Test;
		}
		return ($jetzt - self::letzterKontakt($a, $letzterErfolg) < Paket::AKTIV_SEKUNDEN) ? Zustand::Aktiv : Zustand::Kulanz;
	}
}
