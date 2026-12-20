<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.5.0 – erzeugt aus pakete/lizenz/php/Uebersicht.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Lizenz;

use OCP\AppFramework\Services\IInitialState;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IGroupManager;
use OCP\IUserSession;

/**
 * Was die Oberfläche über die Lizenz erfährt.
 *  - fuerAdmin(): alles für die Plus-Seite, aber NIE der Schlüssel im Klartext (nur verdeckt und Fingerabdruck).
 *  - fuerAlle(): nur zustand, art, stufe, plaetze, funktionen, Fristen, Testangebot, Admin- und Testserver-Kennzeichen
 *    (Initial State „lizenz“ für jeden Nutzer der App).
 *
 * @psalm-api
 */
class Uebersicht {
	public function __construct(
		private Lizenz $lizenz,
		private Speicher $speicher,
		private LizenzDienst $dienst,
		private FunktionenQuelle $quelle,
		private OeffentlicheSchluessel $schluessel,
		private ITimeFactory $zeit,
		private ?IUserSession $session = null,
		private ?IGroupManager $gruppen = null,
		private ?Inhalte $inhalte = null,
		private ?Hinweise $hinweise = null,
	) {
	}

	/**
	 * Echter Nextcloud-Admin (nicht nur delegiert)? Nur für die Anzeige des Abschnitts „Diagnose und Statistik“;
	 * die Routen dort prüft Nextcloud selbst (DiagnoseController ohne Delegation).
	 */
	public function echterAdmin(): bool {
		$uid = $this->session?->getUser()?->getUID();
		return $uid !== null && $this->gruppen !== null && $this->gruppen->isAdmin($uid);
	}

	/** In jedem Controller der App, der eine Seite ausliefert: $uebersicht->bereitstellen($initialState). */
	public function bereitstellen(IInitialState $initialState): void {
		$initialState->provideLazyInitialState('lizenz', fn (): array => $this->fuerAlle());
	}

	/** @return array{zustand: string, art: ?string, stufe: ?string, plaetze: ?int, funktionen: list<string>, frist_bis: ?string, gueltig_bis: ?string, test_moeglich: bool, admin: bool, testserver: bool} */
	public function fuerAlle(): array {
		$this->nachUpdate();
		$an = $this->lizenz->zustand()->plusAn();
		$admin = $this->echterAdmin();
		return [
			'zustand' => $this->lizenz->zustand()->value,
			'art' => $an ? $this->lizenz->art() : null,
			'stufe' => $this->lizenz->stufe(),
			'plaetze' => $this->lizenz->plaetze(),
			'funktionen' => $this->lizenz->funktionen(),
			'frist_bis' => $an ? self::iso($this->lizenz->fristBis()) : null,
			// Kurzstatus oben auf der Admin-Seite (PlusKurzstatus.vue: „Test bis 19. Januar 2027“)
			'gueltig_bis' => $an ? self::iso($this->lizenz->gueltigBis()) : null,
			// Plus-Hinweise an gesperrten Stellen: einen Test nur anbieten ohne Schlüssel und wenn hier nie einer lief
			'test_moeglich' => $this->speicher->schluessel() === null && !$this->speicher->testJeGenutzt(),
			// nur Anzeige (Link zur Plus-Seite oder Bitte an die Administration); Rechte prüft jede Route selbst
			'admin' => $admin,
			// Entwicklung: Testserver statt Lizenzserver; nur Admins sehen den Hinweis im Kurzstatus
			'testserver' => $admin && $this->schluessel->testModus(),
		];
	}

	/** @return array<string, mixed> */
	public function fuerAdmin(): array {
		$this->nachUpdate();
		$schluessel = $this->speicher->schluessel();
		$aktive = $this->lizenz->funktionen();
		// dritter Zustand (W07): freigeschaltet, aber gerade nur eingeschränkt nutzbar (z. B. im Test), mit Erklärung
		$einschraenkung = $this->quelle instanceof FunktionenEinschraenkung ? $this->quelle->eingeschraenkt($this->lizenz) : [];
		$funktionen = [];
		foreach ($this->quelle->plusFunktionen() as $name => $titel) {
			$an = in_array($name, $aktive, true);
			$funktionen[] = ['name' => $name, 'titel' => $titel, 'an' => $an, 'eingeschraenkt' => $an ? ($einschraenkung[$name] ?? null) : null];
		}
		$a = $this->lizenz->antwort();
		return [
			'app' => Paket::APP_ID,
			'paket_version' => Paket::VERSION,
			'zustand' => $this->lizenz->zustand()->value,
			'plus_an' => $this->lizenz->zustand()->plusAn(),
			'art' => $this->lizenz->art(),
			'stufe' => $this->lizenz->stufe(),
			'plaetze' => $this->lizenz->plaetze(),
			'plaetze_genutzt' => $this->quelle->plaetzeGenutzt(),
			'plaetze_bezeichnung' => $this->quelle->plaetzeBezeichnung(),
			'funktionen' => $funktionen,
			'gueltig_bis' => self::iso($this->lizenz->gueltigBis()),
			'frist_bis' => self::iso($this->lizenz->fristBis()),
			'endet_am' => self::iso($this->lizenz->endetAm()),
			'grund' => $this->lizenz->grund(),
			'hinweis' => $this->lizenz->hinweis(),
			'inhaber' => $this->lizenz->inhaber(),
			'ueberlappung_bis' => self::iso($this->lizenz->ueberlappungBis()),
			'schluessel_verdeckt' => $schluessel !== null ? Schluessel::verdeckt($schluessel) : null,
			'fingerabdruck' => $schluessel !== null ? Schluessel::fingerabdruck($schluessel) : null,
			'schluessel_art' => $schluessel !== null ? Schluessel::art($schluessel) : null,
			'ausgestellt' => $a !== null ? self::iso($a->ausgestellt) : null,
			'letzter_erfolg' => self::iso($this->speicher->letzterErfolg() ?: null),
			'letzter_versuch' => self::iso($this->speicher->letzterVersuch() ?: null),
			'letzter_fehler' => $this->speicher->letzterFehler(),
			// kostenloser Test (Erik 18.12.): schon genutzt bzw. bis wann er sich fortsetzen lässt
			// abgelaufenes Fortsetzen zählt als genutzt: ein neuer Test käme ohnehin als „test_verbraucht“ zurück
			'test_genutzt' => $this->speicher->testGenutzt($this->zeit->getTime())
				|| ($this->speicher->testFortsetzenBis() > 0 && $this->speicher->testFortsetzenBis() <= $this->zeit->getTime()),
			'test_fortsetzen_bis' => $this->speicher->testFortsetzenBis() > $this->zeit->getTime() ? self::iso($this->speicher->testFortsetzenBis()) : null,
			'testmodus' => $this->schluessel->testModus(),
			'sodium' => $this->lizenz->sodiumVorhanden(),
			'gesendet' => $this->dienst->gesendeteWerte(),
			// gepflegte Inhaltspakete vom Lizenzserver (SCHNITTSTELLE 3.15)
			'inhalte' => $this->inhalte?->alleStaende() ?? [],
			'links' => [
				'shop' => Paket::shopSeite(),
				'kundenbereich' => Paket::KUNDENBEREICH,
			],
			'jetzt' => self::iso($this->zeit->getTime()),
			'echter_admin' => $this->echterAdmin(),
			// Test- und Bewertungshinweise (Beschluss Reichweite 19.12., 1.7): Schalter und Zahlen für „Im Test …“
			'hinweise_an' => $this->speicher->hinweiseAn(),
			'im_test' => $this->hinweise?->imTest() ?? ['n' => $this->quelle->plaetzeAusStufe('test') ?? 0],
		];
	}

	/**
	 * Gerade aktualisiert (gespeicherte Antwort ohne eigene Nonce-Liste, Hinweis „wird_geprueft“): einmal sofort prüfen,
	 * statt bis zur nächsten fälligen Tagesprüfung „abgelaufen“ zu zeigen. Höchstens einmal je Minute, damit
	 * ein nicht erreichbarer Lizenzserver keine Seite bremst. Fehler landen wie im Job nur im Speicher und im Log.
	 */
	private function nachUpdate(): void {
		if ($this->lizenz->hinweis() !== 'wird_geprueft' || $this->zeit->getTime() - $this->speicher->letzterVersuch() < Paket::SOFORT_ABSTAND) {
			return;
		}
		$this->dienst->imHintergrund();
		$this->lizenz->vergessen();
	}

	public static function iso(?int $t): ?string {
		return $t === null ? null : gmdate('Y-m-d\TH:i:s\Z', $t);
	}
}
