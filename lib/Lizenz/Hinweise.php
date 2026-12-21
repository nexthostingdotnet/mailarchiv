<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.5.1 – erzeugt aus pakete/lizenz/php/Hinweise.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Lizenz;

use OCP\AppFramework\Services\IInitialState;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserSession;

/**
 * Test- und Bewertungskarte in der Startansicht (Beschluss Reichweite 19.12., Abschnitt 1). Die Entscheidung fällt nur
 * hier; die Startansicht bekommt per Initial State „hinweis“ {karte: null|'test'|'bewertung', tage, werte}.
 *  - Nur Admins, höchstens eine Karte je Aufruf, kein Pop-up, keine Benachrichtigung, nichts im Browser gespeichert.
 *  - Testkarte: Hinweise an, kein Schlüssel, nie ein Test gelaufen, ab Tag 3, Nutzung ≥ Schwelle, nicht beendet;
 *    nach „Später“ frühestens 14 Tage danach, nach dem zweiten „Später“ nie mehr.
 *  - Bewertungskarte: Hinweise an, ab Tag 14, Nutzung ≥ Schwelle, Testkarte nicht fällig und seit ≥ 7 Tagen nicht
 *    gezeigt, nicht beendet; nach „Später“ frühestens 60 Tage danach, nach dem zweiten „Später“ nie mehr.
 *  - Zustand nur in appconfig (Speicher::HINWEIS_SCHLUESSEL); ein Update oder „Schlüssel entfernen“ ändert nichts.
 *
 * @psalm-api
 */
class Hinweise {
	public const TAG = 86400;
	public const TEST_AB_TAGEN = 3;
	public const BEWERTUNG_AB_TAGEN = 14;
	public const TEST_SPAETER_TAGE = 14;
	public const BEWERTUNG_SPAETER_TAGE = 60;
	/** Abstand zwischen dem letzten Zeigen der Testkarte und der Bewertungskarte */
	public const ABSTAND_TAGE = 7;
	/** so oft darf „Später“ kommen; danach erscheint die Karte nie mehr */
	public const SPAETER_MAX = 1;
	public const ARTEN = ['test', 'bewertung'];
	public const AKTIONEN = ['spaeter', 'nie', 'geklickt'];

	public function __construct(
		private Speicher $speicher,
		private ITimeFactory $zeit,
		private ?FunktionenQuelle $funktionen = null,
		private ?IDBConnection $db = null,
		private ?IUserSession $session = null,
		private ?IGroupManager $gruppen = null,
		private ?HinweisQuelle $quelle = null,
	) {
	}

	/** Echter Nextcloud-Admin (getCurrentUser()?.isAdmin). Delegierte Admins und Endnutzer sehen keine Karte. */
	public function istAdmin(): bool {
		$uid = $this->session?->getUser()?->getUID();
		return $uid !== null && $this->gruppen !== null && $this->gruppen->isAdmin($uid);
	}

	/** Im Seiten-Controller der Startansicht: $hinweise->bereitstellen($initialState). */
	public function bereitstellen(IInitialState $initialState): void {
		$initialState->provideInitialState('hinweis', $this->fuerStartansicht());
	}

	/** @return array{karte: ?string, tage: int, werte: array<string, int>} */
	public function fuerStartansicht(): array {
		$jetzt = $this->zeit->getTime();
		$seit = $this->seitSichern($jetzt);
		$karte = null;
		if ($this->istAdmin() && $this->quelle !== null && $this->speicher->hinweiseAn()) {
			$karte = $this->entscheiden($jetzt, $this->nutzung());
			if ($karte !== null) {
				$this->gezeigtMerken($karte, $jetzt);
			}
		}
		return [
			'karte' => $karte,
			'tage' => self::tage($seit, $jetzt),
			'werte' => $karte === 'test' ? $this->imTest() : [],
		];
	}

	/** Startdatum: beim ersten Aufruf (auch nach dem Update einer Alt-Installation) gesetzt, danach nie geändert. */
	public function seitSichern(int $jetzt): int {
		$seit = $this->speicher->hinweiseSeit();
		if ($seit <= 0) {
			$this->speicher->hinweiseSeitSetzen($jetzt);
			return $jetzt;
		}
		return $seit;
	}

	public static function tage(int $seit, int $jetzt): int {
		return max(0, intdiv($jetzt - $seit, self::TAG));
	}

	/**
	 * Welche Karte ist jetzt dran? Rein aus dem gespeicherten Zustand, ohne etwas zu ändern. Höchstens eine; die
	 * Testkarte geht vor. Admin-Prüfung und Startdatum macht fuerStartansicht().
	 */
	public function entscheiden(int $jetzt, int $nutzung): ?string {
		if ($this->quelle === null || !$this->speicher->hinweiseAn()) {
			return null;
		}
		if ($this->testFaellig($jetzt, $nutzung)) {
			return 'test';
		}
		return $this->bewertungFaellig($jetzt, $nutzung) ? 'bewertung' : null;
	}

	public function testFaellig(int $jetzt, int $nutzung): bool {
		$seit = $this->speicher->hinweiseSeit();
		if ($this->quelle === null || $seit <= 0 || $jetzt < $seit + self::TEST_AB_TAGEN * self::TAG) {
			return false;
		}
		if ($nutzung < $this->quelle->schwelleTest()) {
			return false;
		}
		// kein Schlüssel (auch kein Testschlüssel), nie ein Test gelaufen
		if ($this->speicher->schluessel() !== null || $this->speicher->testJeGenutzt()) {
			return false;
		}
		return self::kartenRegel($this->speicher->hinweis('test'), $jetzt, self::TEST_SPAETER_TAGE);
	}

	public function bewertungFaellig(int $jetzt, int $nutzung): bool {
		$seit = $this->speicher->hinweiseSeit();
		if ($this->quelle === null || $seit <= 0 || $jetzt < $seit + self::BEWERTUNG_AB_TAGEN * self::TAG) {
			return false;
		}
		if ($nutzung < $this->quelle->schwelleBewertung() || $this->testFaellig($jetzt, $nutzung)) {
			return false;
		}
		$test = $this->speicher->hinweis('test');
		if ($test['gezeigt'] > 0 && $jetzt < $test['gezeigt'] + self::ABSTAND_TAGE * self::TAG) {
			return false;
		}
		return self::kartenRegel($this->speicher->hinweis('bewertung'), $jetzt, self::BEWERTUNG_SPAETER_TAGE);
	}

	/** @param array{gezeigt: int, spaeter: int, spaeter_am: int, ende: bool} $z */
	private static function kartenRegel(array $z, int $jetzt, int $spaeterTage): bool {
		if ($z['ende'] || $z['spaeter'] > self::SPAETER_MAX) {
			return false;
		}
		return $z['spaeter'] === 0 || $jetzt >= $z['spaeter_am'] + $spaeterTage * self::TAG;
	}

	private function gezeigtMerken(string $art, int $jetzt): void {
		$z = $this->speicher->hinweis($art);
		$z['gezeigt'] = $jetzt;
		$this->speicher->hinweisSetzen($art, $z);
	}

	/**
	 * Antwort auf einen Knopf der Karte. „nie“ und „geklickt“ beenden die Karte für immer, „spaeter“ zählt hoch.
	 *
	 * @throws \InvalidArgumentException bei unbekannter Art oder Aktion
	 */
	public function melden(string $art, string $aktion): void {
		if (!in_array($art, self::ARTEN, true) || !in_array($aktion, self::AKTIONEN, true)) {
			throw new \InvalidArgumentException('art oder aktion unbekannt');
		}
		$jetzt = $this->zeit->getTime();
		$z = $this->speicher->hinweis($art);
		if ($aktion === 'spaeter') {
			$z['spaeter']++;
			$z['spaeter_am'] = $jetzt;
		} else {
			$z['ende'] = true;
		}
		if ($z['gezeigt'] === 0) {
			$z['gezeigt'] = $jetzt;
		}
		$this->speicher->hinweisSetzen($art, $z);
	}

	public function an(): bool {
		return $this->speicher->hinweiseAn();
	}

	public function schalten(bool $an): void {
		$this->speicher->hinweiseSchalten($an);
	}

	/**
	 * Zahlen für „Im Test …“: n = Plätze der Stufe „test“ (FunktionenQuelle), dazu die Werte der App (z. B. gb).
	 *
	 * @return array<string, int>
	 */
	public function imTest(): array {
		return array_merge(['n' => $this->funktionen?->plaetzeAusStufe('test') ?? 0], $this->quelle?->imTestWerte() ?? []);
	}

	/** Summe der Zeilen der Nutzungstabellen der App; bei einem Fehler (z. B. mitten im Update) 0 = keine Karte. */
	public function nutzung(): int {
		if ($this->db === null || $this->quelle === null) {
			return 0;
		}
		$summe = 0;
		try {
			foreach ($this->quelle->nutzungsTabellen() as $tabelle) {
				$qb = $this->db->getQueryBuilder();
				$qb->select($qb->func()->count('*', 'n'))->from($tabelle);
				$r = $qb->executeQuery();
				/** @var mixed $w */
				$w = $r->fetchOne();
				$r->closeCursor();
				$summe += is_numeric($w) ? (int)$w : 0;
			}
		} catch (\Throwable) {
			return 0;
		}
		return $summe;
	}
}
