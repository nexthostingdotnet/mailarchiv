<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.5.0 – erzeugt aus pakete/lizenz/php/Speicher.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Lizenz;

use OCP\IAppConfig;

/**
 * Ablage des Lizenzstands in IAppConfig (alle Werte „lazy“, damit sie nicht bei jedem Seitenaufruf geladen werden).
 * Schlüssel und Umschlag sind „sensitive“: Nextcloud speichert sie verschlüsselt und zeigt sie in occ config:list nicht.
 * (Der Umschlag einer Test-Antwort enthält den Testschlüssel, deshalb ist auch er sensitive.)
 *
 * @psalm-api
 */
class Speicher {
	public const SCHLUESSEL = 'lizenz_schluessel';
	public const UMSCHLAG = 'lizenz_umschlag';
	public const INSTANZ = 'lizenz_instanz';
	public const LETZTER_ERFOLG = 'lizenz_letzter_erfolg';
	public const LETZTER_VERSUCH = 'lizenz_letzter_versuch';
	public const LETZTER_FEHLER = 'lizenz_letzter_fehler';
	public const LETZTE_SOFORT = 'lizenz_letzte_sofort';
	public const GEMELDET = 'lizenz_gemeldet';
	/** höchste je gesehene Uhrzeit (gegen eine zurückgedrehte Systemuhr, Befund 9) */
	public const ZEIT_MAX = 'lizenz_zeit_max';
	/** zuletzt selbst gesendete Nonces (vor dem Senden gemerkt, Sicherheit-3, Befund 59) */
	public const GESENDET = 'lizenz_gesendet';
	public const GESENDET_MAX = 8;
	/**
	 * Nonce der letzten Antwort, die der Server an einer Bindung verbucht hat (alles außer „unbekannt“). Bleibt über einen
	 * Schlüsseltausch hinweg stehen: Der neue Schlüssel übernimmt die Lizenz samt Kette (Sicherheit-4, Befund 89), die
	 * Nextcloud führt sie mit dem neuen Schlüssel einfach fort.
	 */
	public const KETTE = 'lizenz_kette';
	/** Sicherheit-5, Befund 119: Zeitpunkt der letzten Nachprüfung nach „instanz_belegt“ (höchstens eine am Tag) */
	public const BELEGT_NACHGEPRUEFT = 'lizenz_belegt_nachgeprueft';
	/**
	 * Erik 18.12.: Merker zum kostenlosen Test, überleben „Schlüssel entfernen“ (nicht in ALLE), nur die Deinstallation
	 * löscht sie. GENUTZT: der Lizenzserver hat „test_verbraucht“ gemeldet. FORTSETZEN_BIS: ein laufender Test wurde
	 * entfernt; bis zu diesem Zeitpunkt gibt der Server ihn derselben Nextcloud zurück.
	 */
	public const TEST_GENUTZT = 'lizenz_test_genutzt';
	public const TEST_FORTSETZEN_BIS = 'lizenz_test_fortsetzen_bis';
	public const TEST_GENUTZT_TAGE = 7;
	public const TEST_MERKER = [self::TEST_GENUTZT, self::TEST_FORTSETZEN_BIS];
	/**
	 * Test- und Bewertungshinweis in der Startansicht (Beschluss Reichweite 19.12., 1.2). Bewusst NICHT in ALLE: weder
	 * „Schlüssel entfernen“ noch ein Update setzt sie zurück. HINWEISE_SEIT = Startdatum (erster Aufruf der Startansicht),
	 * HINWEISE = „an“/„aus“ (occ config:app:set <app> hinweise --value=aus), HINWEIS_* = JSON-Zustand je Karte.
	 */
	public const HINWEISE_SEIT = 'hinweise_seit';
	public const HINWEISE = 'hinweise';
	public const HINWEIS_TEST = 'hinweis_test';
	public const HINWEIS_BEWERTUNG = 'hinweis_bewertung';
	public const HINWEIS_SCHLUESSEL = [self::HINWEISE_SEIT, self::HINWEISE, self::HINWEIS_TEST, self::HINWEIS_BEWERTUNG];
	public const ALLE = [
		self::SCHLUESSEL, self::UMSCHLAG, self::INSTANZ, self::LETZTER_ERFOLG, self::LETZTER_VERSUCH,
		self::LETZTER_FEHLER, self::LETZTE_SOFORT, self::GEMELDET, self::ZEIT_MAX, self::GESENDET, self::KETTE,
		self::BELEGT_NACHGEPRUEFT,
	];

	public function __construct(
		private IAppConfig $appConfig,
	) {
	}

	public function schluessel(): ?string {
		$s = $this->appConfig->getValueString(Paket::APP_ID, self::SCHLUESSEL, '', true);
		return $s === '' ? null : $s;
	}

	/** @return array{kid: string, daten: string, signatur: string}|null */
	public function umschlag(): ?array {
		$s = $this->appConfig->getValueString(Paket::APP_ID, self::UMSCHLAG, '', true);
		if ($s === '') {
			return null;
		}
		$u = json_decode($s, true);
		if (!is_array($u) || !isset($u['kid'], $u['daten'], $u['signatur']) || !is_string($u['kid']) || !is_string($u['daten']) || !is_string($u['signatur'])) {
			return null;
		}
		return ['kid' => $u['kid'], 'daten' => $u['daten'], 'signatur' => $u['signatur']];
	}

	/** Schlüssel und passenden Umschlag gemeinsam speichern (nur nach einer gültig signierten Antwort). */
	public function speichern(#[\SensitiveParameter] string $schluessel, Antwort $antwort, string $instanz, int $jetzt): void {
		$this->appConfig->setValueString(Paket::APP_ID, self::SCHLUESSEL, $schluessel, true, true);
		$this->appConfig->setValueString(Paket::APP_ID, self::UMSCHLAG, json_encode($antwort->umschlag, JSON_THROW_ON_ERROR), true, true);
		$this->appConfig->setValueString(Paket::APP_ID, self::INSTANZ, $instanz, true);
		$this->appConfig->setValueInt(Paket::APP_ID, self::LETZTER_ERFOLG, $jetzt, true);
		$this->appConfig->setValueInt(Paket::APP_ID, self::LETZTER_VERSUCH, $jetzt, true);
		$this->appConfig->setValueString(Paket::APP_ID, self::LETZTER_FEHLER, '', true);
		// „unbekannt“ (alter Schlüssel nach einem Tausch, Tippfehler): der Server hat die Nonce nirgends verbucht
		if ($antwort->grund !== 'unbekannt') {
			$this->appConfig->setValueString(Paket::APP_ID, self::KETTE, $antwort->nonce, true);
		}
	}

	public function fehlschlag(string $grund, int $jetzt): void {
		$this->appConfig->setValueInt(Paket::APP_ID, self::LETZTER_VERSUCH, $jetzt, true);
		$this->appConfig->setValueString(Paket::APP_ID, self::LETZTER_FEHLER, $grund, true);
	}

	public function instanz(): ?string {
		$s = $this->appConfig->getValueString(Paket::APP_ID, self::INSTANZ, '', true);
		return $s === '' ? null : $s;
	}

	public function letzterErfolg(): int {
		return $this->appConfig->getValueInt(Paket::APP_ID, self::LETZTER_ERFOLG, 0, true);
	}

	public function letzterVersuch(): int {
		return $this->appConfig->getValueInt(Paket::APP_ID, self::LETZTER_VERSUCH, 0, true);
	}

	public function letzterFehler(): ?string {
		$s = $this->appConfig->getValueString(Paket::APP_ID, self::LETZTER_FEHLER, '', true);
		return $s === '' ? null : $s;
	}

	/**
	 * Nonce der gespeicherten Antwort = Kettenwert „vorher“ der nächsten Anfrage (Befund 4). Ungeprüft gelesen: Der
	 * Wert ist nur ein Hinweis für den Server, kein Recht. null, wenn nichts Lesbares gespeichert ist.
	 */
	/** Hat diese Paketversion schon eine Antwort verbucht? Nein direkt nach dem Update von einer älteren Version. */
	public function hatKette(): bool {
		return $this->appConfig->getValueString(Paket::APP_ID, self::KETTE, '', true) !== '';
	}

	public function letzteNonce(): ?string {
		$k = $this->appConfig->getValueString(Paket::APP_ID, self::KETTE, '', true);
		// Rückfall für Stände von vor Sicherheit-4 (kein KETTE-Wert): die Nonce der gespeicherten Antwort
		$n = $k !== '' ? $k : $this->datenFeld('nonce');
		return $n !== null && preg_match('/^[A-Za-z0-9_-]{22}$/D', $n) === 1 ? $n : null;
	}

	/**
	 * Kennung, für die die gespeicherte Antwort ausgestellt wurde (ungeprüft gelesen). Ist das die alte Form v1, sendet
	 * die nächste Anfrage kennung_v1 mit und der Server stellt die Bindung auf v2 um (Befund 60).
	 */
	public function gespeicherteKennung(): ?string {
		$k = $this->datenFeld('kennung');
		return $k !== null && preg_match('/^[A-Za-z0-9_-]{43}$/D', $k) === 1 ? $k : null;
	}

	private function datenFeld(string $feld): ?string {
		$u = $this->umschlag();
		if ($u === null) {
			return null;
		}
		$json = Antwort::b64urlDekodieren($u['daten']);
		/** @var mixed $d */
		$d = $json === null ? null : json_decode($json, true);
		if (!is_array($d) || !isset($d[$feld]) || !is_string($d[$feld])) {
			return null;
		}
		return $d[$feld];
	}

	/**
	 * Nonce VOR dem Senden merken (Sicherheit-3, Befund 59). Eine gespeicherte Antwort gilt nur, wenn ihre Nonce eine
	 * der zuletzt selbst gesendeten ist – eine von außen (per curl geholt, per occ eingespielte) Antwort nicht.
	 */
	public function gesendetMerken(string $nonce): void {
		$bisher = $this->gesendet();
		$liste = array_values(array_filter($bisher, fn (string $n): bool => $n !== $nonce));
		$liste[] = $nonce;
		$liste = array_slice($liste, -self::GESENDET_MAX);
		// Die Nonce der gespeicherten Antwort bleibt immer drin: Viele erfolglose Versuche (Server nicht erreichbar)
		// dürfen die gültige Antwort in der Kulanz nicht entwerten.
		$behalten = $this->letzteNonce();
		if ($behalten !== null && in_array($behalten, $bisher, true) && !in_array($behalten, $liste, true)) {
			array_unshift($liste, $behalten);
		}
		$this->appConfig->setValueString(Paket::APP_ID, self::GESENDET, json_encode($liste, JSON_THROW_ON_ERROR), true);
	}

	/** @return list<string> */
	public function gesendet(): array {
		/** @var mixed $j */
		$j = json_decode($this->appConfig->getValueString(Paket::APP_ID, self::GESENDET, '', true), true);
		return is_array($j) ? array_values(array_filter($j, fn (mixed $n): bool => is_string($n) && preg_match('/^[A-Za-z0-9_-]{22}$/D', $n) === 1)) : [];
	}

	public function zeitMax(): int {
		return $this->appConfig->getValueInt(Paket::APP_ID, self::ZEIT_MAX, 0, true);
	}

	/** Höchste gesehene Uhrzeit nachziehen (Job jede Stunde, jede Prüfung). Geht nie zurück. */
	public function zeitMerken(int $jetzt): void {
		if ($jetzt > $this->zeitMax()) {
			$this->appConfig->setValueInt(Paket::APP_ID, self::ZEIT_MAX, $jetzt, true);
		}
	}

	public function belegtNachgeprueft(): int {
		return $this->appConfig->getValueInt(Paket::APP_ID, self::BELEGT_NACHGEPRUEFT, 0, true);
	}

	public function belegtNachgeprueftMerken(int $jetzt): void {
		$this->appConfig->setValueInt(Paket::APP_ID, self::BELEGT_NACHGEPRUEFT, $jetzt, true);
	}

	/** Gilt 7 Tage: danach darf die Seite den Test wieder anbieten (z. B. nachdem der Support ihn freigegeben hat). */
	public function testGenutzt(int $jetzt): bool {
		return $this->appConfig->getValueInt(Paket::APP_ID, self::TEST_GENUTZT, 0, true) > $jetzt - self::TEST_GENUTZT_TAGE * 86400;
	}

	public function testFortsetzenBis(): int {
		return $this->appConfig->getValueInt(Paket::APP_ID, self::TEST_FORTSETZEN_BIS, 0, true);
	}

	/** Server sagt „test_verbraucht“: kein Fortsetzen mehr anbieten. */
	public function testGenutztMerken(int $jetzt): void {
		$this->appConfig->setValueInt(Paket::APP_ID, self::TEST_GENUTZT, $jetzt, true);
		$this->appConfig->deleteKey(Paket::APP_ID, self::TEST_FORTSETZEN_BIS);
	}

	public function testFortsetzenMerken(int $bis): void {
		$this->appConfig->setValueInt(Paket::APP_ID, self::TEST_FORTSETZEN_BIS, $bis, true);
		$this->appConfig->deleteKey(Paket::APP_ID, self::TEST_GENUTZT);
	}

	/**
	 * Lief auf dieser Nextcloud schon einmal ein Test (Merker gesetzt, ohne die 7-Tage-Frist von testGenutzt())? Dann
	 * bieten Testkarte und Plus-Hinweise keinen Test mehr an.
	 */
	public function testJeGenutzt(): bool {
		return $this->appConfig->getValueInt(Paket::APP_ID, self::TEST_GENUTZT, 0, true) > 0
			|| $this->testFortsetzenBis() > 0;
	}

	public function hinweiseSeit(): int {
		return $this->appConfig->getValueInt(Paket::APP_ID, self::HINWEISE_SEIT, 0, true);
	}

	public function hinweiseSeitSetzen(int $t): void {
		$this->appConfig->setValueInt(Paket::APP_ID, self::HINWEISE_SEIT, $t, true);
	}

	/** Standard „an“; nur genau „aus“ schaltet ab (auch per occ gesetzt). */
	public function hinweiseAn(): bool {
		return trim($this->appConfig->getValueString(Paket::APP_ID, self::HINWEISE, 'an', true)) !== 'aus';
	}

	public function hinweiseSchalten(bool $an): void {
		$this->appConfig->setValueString(Paket::APP_ID, self::HINWEISE, $an ? 'an' : 'aus', true);
	}

	/**
	 * Zustand einer Karte. gezeigt = zuletzt gezeigt, spaeter = wie oft „Später“, spaeter_am = Zeitpunkt des letzten
	 * „Später“, ende = „Nicht mehr zeigen“ oder geklickt.
	 *
	 * @return array{gezeigt: int, spaeter: int, spaeter_am: int, ende: bool}
	 */
	public function hinweis(string $art): array {
		/** @var mixed $j */
		$j = json_decode($this->appConfig->getValueString(Paket::APP_ID, self::hinweisSchluessel($art), '', true), true);
		$j = is_array($j) ? $j : [];
		$zahl = static function (mixed $w): int {
			return is_int($w) ? $w : 0;
		};
		return [
			'gezeigt' => $zahl($j['gezeigt'] ?? null),
			'spaeter' => $zahl($j['spaeter'] ?? null),
			'spaeter_am' => $zahl($j['spaeter_am'] ?? null),
			'ende' => ($j['ende'] ?? false) === true,
		];
	}

	/** @param array{gezeigt: int, spaeter: int, spaeter_am: int, ende: bool} $zustand */
	public function hinweisSetzen(string $art, array $zustand): void {
		$this->appConfig->setValueString(Paket::APP_ID, self::hinweisSchluessel($art), json_encode($zustand, JSON_THROW_ON_ERROR), true);
	}

	private static function hinweisSchluessel(string $art): string {
		return $art === 'bewertung' ? self::HINWEIS_BEWERTUNG : self::HINWEIS_TEST;
	}

	/** Test (wieder) gestartet: beide Merker weg. */
	public function testMerkerLoeschen(): void {
		foreach (self::TEST_MERKER as $k) {
			$this->appConfig->deleteKey(Paket::APP_ID, $k);
		}
	}

	public function letzteSofort(): int {
		return $this->appConfig->getValueInt(Paket::APP_ID, self::LETZTE_SOFORT, 0, true);
	}

	public function sofortMerken(int $jetzt): void {
		$this->appConfig->setValueInt(Paket::APP_ID, self::LETZTE_SOFORT, $jetzt, true);
	}

	/** @return array<string, int> Meldungs-Schlüssel => Zeitpunkt */
	public function gemeldet(): array {
		$j = json_decode($this->appConfig->getValueString(Paket::APP_ID, self::GEMELDET, '', true), true);
		if (!is_array($j)) {
			return [];
		}
		$aus = [];
		foreach (array_keys($j) as $k) {
			if (is_string($k) && isset($j[$k]) && is_int($j[$k])) {
				$aus[$k] = $j[$k];
			}
		}
		return $aus;
	}

	/** @param array<string, int> $gemeldet */
	public function gemeldetSetzen(array $gemeldet): void {
		$this->appConfig->setValueString(Paket::APP_ID, self::GEMELDET, json_encode($gemeldet, JSON_THROW_ON_ERROR), true);
	}

	/** Alles löschen (Schlüssel entfernen, Deinstallation). */
	public function allesLoeschen(): void {
		foreach (self::ALLE as $k) {
			$this->appConfig->deleteKey(Paket::APP_ID, $k);
		}
	}
}
