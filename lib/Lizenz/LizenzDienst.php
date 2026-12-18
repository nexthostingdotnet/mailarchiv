<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.3.0 – erzeugt aus pakete/lizenz/php/LizenzDienst.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Lizenz;

use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IConfig;
use Psr\Log\LoggerInterface;

/**
 * Alles, was den Lizenzserver anspricht: Schlüssel setzen, Test starten, prüfen, umziehen, entfernen.
 * Aufgerufen nur von LizenzController (Admin), den occ-Befehlen und LizenzPruefJob.
 *
 * Regeln: Ohne Schlüssel kein Aufruf (außer „Test starten“ auf Klick). Nur gültig signierte, zu dieser Anfrage
 * gehörende Antworten ändern den gespeicherten Stand. Logs enthalten nur den Fingerabdruck, nie den Schlüssel.
 *
 * @psalm-api
 */
class LizenzDienst {
	public function __construct(
		private Speicher $speicher,
		private Client $client,
		private OeffentlicheSchluessel $schluessel,
		private Lizenz $lizenz,
		private ITimeFactory $zeit,
		private IConfig $config,
		private IAppManager $appManager,
		private LoggerInterface $logger,
	) {
	}

	/** Instanz-Kennung dieser Nextcloud, jedes Mal neu aus den Systemeinstellungen gerechnet. */
	public function aktuelleInstanz(): Instanz {
		return (new InstanzQuelle($this->config))->aktuell();
	}

	/**
	 * Genau die Werte, die gesendet würden (ohne Schlüssel, Nonce und Kettenwert) – für den Kasten „Was gesendet wird“.
	 * „ort“ geht nur beim Teststart mit und nur, wenn ort_senden true ist.
	 *
	 * @return array{ziel: string, instanz: string, kennung: string, adresse: string, ort: string, ort_senden: bool, app: string, app_version: string, nc_version: string}
	 */
	public function gesendeteWerte(): array {
		$i = $this->aktuelleInstanz();
		return [
			'ziel' => $this->client->zielHost(),
			'instanz' => $i->instanz,
			'kennung' => $i->kennung,
			'adresse' => $i->adresse(),
			'ort' => $i->ort,
			'ort_senden' => $i->ortSenden(),
			'app' => Paket::APP_ID,
			'app_version' => $this->appVersion(),
			'nc_version' => $this->ncVersion(),
		];
	}

	/**
	 * Schlüssel lokal prüfen, beim Server prüfen und erst dann speichern. Ohne gültig signierte Antwort bleibt
	 * der bisherige Stand unverändert (kein Plus-Verlust, wenn der Server gerade nicht erreichbar ist).
	 *
	 * @throws LizenzFehler
	 */
	public function schluesselSetzen(#[\SensitiveParameter] string $eingabe): Antwort {
		$this->sodiumPruefen();
		$norm = Schluessel::normalisieren($eingabe);
		if ($norm === null) {
			throw new LizenzFehler('format');
		}
		if (!Schluessel::istGueltig($norm)) {
			throw new LizenzFehler('pruefzeichen');
		}
		$fuer = Schluessel::appFuerArt(Schluessel::art($norm));
		if ($fuer !== null && $fuer !== Paket::APP_ID) {
			throw new LizenzFehler('falsche_app', $fuer);
		}
		$instanz = $this->aktuelleInstanz();
		$antwort = $this->anfragen('pruefen', $norm, $instanz, null);
		if ($this->speicher->schluessel() === $norm) {
			$this->nichtAelter($antwort, $norm);
		}
		$this->speicher->speichern($norm, $antwort, $instanz->instanz, $this->zeit->getTime());
		$this->lizenz->vergessen();
		$this->logger->info('Lizenzschlüssel gespeichert ({fp}), gueltig={gueltig}', ['app' => Paket::APP_ID, 'fp' => Schluessel::fingerabdruck($norm), 'gueltig' => $antwort->gueltig ? 'ja' : 'nein']);
		return $antwort;
	}

	/**
	 * 30-Tage-Test starten. Liefert die Antwort; bei „test_verbraucht“ ist sie ungültig und es wird nichts gespeichert.
	 *
	 * @throws LizenzFehler
	 */
	public function testStarten(): Antwort {
		$this->sodiumPruefen();
		if ($this->speicher->schluessel() !== null) {
			throw new LizenzFehler('schluessel_vorhanden');
		}
		$instanz = $this->aktuelleInstanz();
		$nonce = self::nonce();
		$this->speicher->gesendetMerken($nonce);
		$felder = [
			'v' => 1,
			'kennung' => $instanz->kennung,
			'instanz' => $instanz->instanz,
			'app' => Paket::APP_ID,
			'app_version' => $this->appVersion(),
			'nc_version' => $this->ncVersion(),
			'nonce' => $nonce,
		];
		if ($instanz->ortSenden()) {
			$felder['ort'] = $instanz->ort;
		}
		$json = $this->client->senden('test', $felder);
		$antwort = Antwort::pruefen($json, $this->schluessel, $instanz, $nonce, null, $this->zeit->getTime());
		if ($antwort->schluessel === null) {
			if ($antwort->gueltig) {
				throw new LizenzFehler('test_ohne_schluessel');
			}
			if ($antwort->grund === 'test_verbraucht') {
				$this->speicher->testGenutztMerken($this->zeit->getTime());
			}
			$this->logger->info('Teststart abgelehnt: {grund}', ['app' => Paket::APP_ID, 'grund' => (string)$antwort->grund]);
			return $antwort;
		}
		if (Schluessel::art($antwort->schluessel) !== 'T') {
			throw new LizenzFehler('antwort_ungueltig', 'kein Testschlüssel');
		}
		$this->speicher->speichern($antwort->schluessel, $antwort, $instanz->instanz, $this->zeit->getTime());
		$this->lizenz->vergessen();
		$this->speicher->testMerkerLoeschen();
		$this->logger->info('Test gestartet ({fp})', ['app' => Paket::APP_ID, 'fp' => Schluessel::fingerabdruck($antwort->schluessel)]);
		return $antwort;
	}

	/**
	 * Prüfen mit dem gespeicherten Schlüssel. Hat sich die Instanz-Kennung geändert (Domainwechsel), wird
	 * automatisch „umzug“ mit instanz_alt gesendet. $sofort = Klick „Jetzt prüfen“ (höchstens 1 je Minute).
	 *
	 * @throws LizenzFehler
	 */
	public function pruefen(bool $sofort = false): Antwort {
		$schluessel = $this->speicher->schluessel();
		if ($schluessel === null) {
			throw new LizenzFehler('kein_schluessel');
		}
		$this->sodiumPruefen();
		$jetzt = $this->zeit->getTime();
		if ($sofort) {
			if ($jetzt - $this->speicher->letzteSofort() < Paket::SOFORT_ABSTAND) {
				throw new LizenzFehler('gedrosselt');
			}
			$this->speicher->sofortMerken($jetzt);
		}
		$instanz = $this->aktuelleInstanz();
		$alt = $this->speicher->instanz();
		// gespeichert in der alten Form v1 derselben Adresse: kein Umzug, die Prüfung stellt die Bindung auf v2 um (Befund 60)
		$umzug = $alt !== null && $alt !== $instanz->instanz && $alt !== $instanz->instanzV1;
		return $this->ausfuehren($umzug ? 'umzug' : 'pruefen', $schluessel, $instanz, $umzug ? $alt : null);
	}

	/**
	 * Von Hand: Lizenz auf diese Nextcloud umziehen. Die bisherige Nextcloud läuft noch höchstens 7 Tage (Überlappung),
	 * danach ist sie „belegt“; der Server zählt jeden Wechsel (3 je 12 Monate).
	 *
	 * @throws LizenzFehler
	 */
	public function umziehen(): Antwort {
		$schluessel = $this->speicher->schluessel();
		if ($schluessel === null) {
			throw new LizenzFehler('kein_schluessel');
		}
		$this->sodiumPruefen();
		return $this->ausfuehren('umzug', $schluessel, $this->aktuelleInstanz(), null);
	}

	/** Fester Versatz 0–6 h je Instanz, damit nicht alle Nextclouds zur selben Minute fragen. */
	public function versatz(): int {
		return (hexdec(substr(hash('sha256', 'nh-lizenz-versatz-v1' . "\n" . $this->aktuelleInstanz()->instanz), 0, 7)) % (Paket::VERSATZ_MAX + 1));
	}

	/** Braucht der Hintergrundjob jetzt eine Prüfung? Ohne Schlüssel nie. */
	public function faellig(): bool {
		if ($this->speicher->schluessel() === null) {
			return false;
		}
		// Kennung geändert (Adresse, Installation, Umstellung auf v2): sofort prüfen, damit der Umzug gemeldet wird
		$gespeichert = $this->speicher->instanz();
		if ($gespeichert !== null && $gespeichert !== $this->aktuelleInstanz()->instanz) {
			return true;
		}
		// Sicherheit-3, Befund 59: lizenz_letzter_erfolg ist unsigniert und per occ setzbar. Maßgeblich ist höchstens die
		// Ausstellzeit der gespeicherten, gültig signierten Antwort; ohne prüfbare Antwort ist die Prüfung sofort fällig.
		$antwort = $this->lizenz->antwort();
		if ($antwort === null) {
			return true;
		}
		if ($this->belegtNachpruefen($antwort)) {
			return true;
		}
		$letzter = Lizenz::letzterKontakt($antwort, $this->speicher->letzterErfolg());
		return $this->zeit->getTime() - $letzter >= Paket::PRUEF_ABSTAND + $this->versatz();
	}

	/**
	 * Sicherheit-5, Befund 119: Hat der Server „instanz_belegt“ geantwortet, einmal nach einer Stunde erneut fragen statt
	 * erst nach 24 bis 30 Stunden. Trifft die Sperre die echte Nextcloud (eine verlorene Antwort zur falschen Zeit),
	 * ist Plus so nur kurz aus. Höchstens einmal je 24 h, damit eine gesperrte Kopie den Server nicht stündlich fragt.
	 */
	private function belegtNachpruefen(Antwort $antwort): bool {
		$jetzt = $this->zeit->getTime();
		return !$antwort->gueltig && $antwort->grund === 'instanz_belegt'
			&& $jetzt - $antwort->ausgestellt >= Paket::BELEGT_NACHPRUEFEN
			&& $jetzt - $this->speicher->belegtNachgeprueft() >= Paket::NACHPRUEF_SPERRE;
	}

	/**
	 * Für LizenzPruefJob (läuft jede Stunde): wie bisher höchstens alle 6 Stunden imHintergrund() – nach einem
	 * Fehlschlag also kein stündlicher Ansturm auf einen gestörten Server –, außer die eine Nachprüfung nach
	 * „instanz_belegt“ ist fällig (Sicherheit-5, Befund 119).
	 */
	public function stuendlich(): ?Antwort {
		$jetzt = $this->zeit->getTime();
		$antwort = $this->lizenz->antwort();
		if (($antwort === null || !$this->belegtNachpruefen($antwort)) && $jetzt - $this->speicher->letzterVersuch() < Paket::JOB_ABSTAND) {
			$this->speicher->zeitMerken($jetzt);
			return null;
		}
		return $this->imHintergrund();
	}

	/** Für LizenzPruefJob: prüft nur, wenn fällig; Fehler landen im Speicher und im Log, nie als Ausnahme. */
	public function imHintergrund(): ?Antwort {
		$this->speicher->zeitMerken($this->zeit->getTime());
		if (!$this->faellig()) {
			return null;
		}
		$antwort = $this->lizenz->antwort();
		if ($antwort !== null && $this->belegtNachpruefen($antwort)) {
			$this->speicher->belegtNachgeprueftMerken($this->zeit->getTime());
		}
		try {
			return $this->pruefen(false);
		} catch (LizenzFehler) {
			return null;
		}
	}

	/** Schlüssel entfernen: Bindung beim Server lösen (Fehler egal), danach alles lokal löschen. */
	public function entfernen(): void {
		$schluessel = $this->speicher->schluessel();
		// Erik 18.12.: ein laufender Test lässt sich auf dieser Nextcloud bis zu seinem Ende fortsetzen. Der Server gibt ihn
		// derselben Kennung zurück, auch wenn die Freigabe hier nicht ankam (dann löst er die alte Bindung selbst).
		$istTest = $schluessel !== null && Schluessel::art($schluessel) === 'T';
		$testBis = $istTest ? ($this->lizenz->gueltigBis() ?? 0) : 0;
		if ($schluessel !== null && $this->lizenz->sodiumVorhanden()) {
			try {
				$nonce = self::nonce();
				$this->speicher->gesendetMerken($nonce);
				$this->client->senden('freigeben', $this->felder($schluessel, $this->aktuelleInstanz(), $nonce, null));
			} catch (LizenzFehler $e) {
				$this->logger->info('Freigeben beim Lizenzserver nicht möglich ({grund}), lokal trotzdem entfernt', ['app' => Paket::APP_ID, 'grund' => $e->grund]);
			}
		}
		$this->speicher->allesLoeschen();
		$this->lizenz->vergessen();
		if ($istTest && $testBis > $this->zeit->getTime()) {
			$this->speicher->testFortsetzenMerken($testBis);
		} elseif ($istTest) {
			$this->speicher->testGenutztMerken($this->zeit->getTime());
		}
		if ($schluessel !== null) {
			$this->logger->info('Lizenzschlüssel entfernt ({fp})', ['app' => Paket::APP_ID, 'fp' => Schluessel::fingerabdruck($schluessel)]);
		}
	}

	/** @throws LizenzFehler */
	private function ausfuehren(string $endpunkt, #[\SensitiveParameter] string $schluessel, Instanz $instanz, ?string $instanzAlt): Antwort {
		$jetzt = $this->zeit->getTime();
		try {
			$antwort = $this->anfragen($endpunkt, $schluessel, $instanz, $instanzAlt);
			$this->nichtAelter($antwort, $schluessel);
		} catch (LizenzFehler $e) {
			$this->speicher->fehlschlag($e->grund, $jetzt);
			$this->lizenz->vergessen();
			$this->logger->warning('Lizenzprüfung ohne Ergebnis: {grund} {detail} ({fp})', [
				'app' => Paket::APP_ID, 'grund' => $e->grund, 'detail' => $e->detail, 'fp' => Schluessel::fingerabdruck($schluessel),
			]);
			throw $e;
		}
		$this->speicher->speichern($schluessel, $antwort, $instanz->instanz, $jetzt);
		$this->speicher->zeitMerken($jetzt);
		$this->lizenz->vergessen();
		$this->logger->info('Lizenz geprüft ({fp}): {endpunkt}, gueltig={gueltig}{grund}', [
			'app' => Paket::APP_ID, 'fp' => Schluessel::fingerabdruck($schluessel), 'endpunkt' => $endpunkt,
			'gueltig' => $antwort->gueltig ? 'ja' : 'nein', 'grund' => $antwort->grund !== null ? ', ' . $antwort->grund : '',
		]);
		return $antwort;
	}

	/** @throws LizenzFehler */
	private function anfragen(string $endpunkt, #[\SensitiveParameter] string $schluessel, Instanz $instanz, ?string $instanzAlt): Antwort {
		$nonce = self::nonce();
		$this->speicher->gesendetMerken($nonce);
		$json = $this->client->senden($endpunkt, $this->felder($schluessel, $instanz, $nonce, $instanzAlt));
		return Antwort::pruefen($json, $this->schluessel, $instanz, $nonce, Schluessel::fingerabdruck($schluessel), $this->zeit->getTime());
	}

	/** Keine Antwort annehmen, die älter ist als die gespeicherte (Zurückspielen alter Antworten). */
	private function nichtAelter(Antwort $neu, #[\SensitiveParameter] string $schluessel): void {
		$alt = $this->lizenz->antwort();
		if ($alt !== null && $this->speicher->schluessel() === $schluessel && $neu->ausgestellt < $alt->ausgestellt) {
			throw new LizenzFehler('veraltet');
		}
	}

	/** @return array<string, int|string> */
	private function felder(#[\SensitiveParameter] string $schluessel, Instanz $instanz, string $nonce, ?string $instanzAlt): array {
		$f = [
			'v' => 1,
			'schluessel' => $schluessel,
			'kennung' => $instanz->kennung,
			'instanz' => $instanz->instanz,
			'adresse' => $instanz->adresse(),
			'app' => Paket::APP_ID,
			'app_version' => $this->appVersion(),
			'nc_version' => $this->ncVersion(),
			'nonce' => $nonce,
		];
		// Kettenwert: Nonce der zuletzt beim Server verbuchten Antwort. Passt er beim Server nicht, teilen sich zwei
		// Installationen die Kennung (Klon) oder eine Sicherung wurde zurückgespielt (Befund 4). Sicherheit-4, Befund 89:
		// auch mit einem neuen Schlüssel – der Tausch überträgt die Lizenz samt Kette, sonst begänne hier eine neue Linie.
		$vorher = $this->speicher->letzteNonce();
		if ($vorher !== null) {
			$f['vorher'] = $vorher;
		}
		if ($instanzAlt !== null) {
			$f['instanz_alt'] = $instanzAlt;
		}
		// Umstellung auf Kennung v2 (Befund 60): Gilt die gespeicherte Antwort noch der alten Kennung, nennt die Anfrage
		// sie. Der Server übernimmt die Bindung nur mit passender Kette (vorher = letzte Nonce der Stammlinie).
		if ($vorher !== null && $instanz->kennungV1 !== '' && $instanz->kennungV1 !== $instanz->kennung
			&& $this->speicher->gespeicherteKennung() === $instanz->kennungV1) {
			$f['kennung_v1'] = $instanz->kennungV1;
		}
		return $f;
	}

	/**
	 * Gemeinsame Felder für Server-Leistungen (anker, inhalt; SCHNITTSTELLE 3.13, 3.15): wie pruefen, aber ohne
	 * Kettenwert (vorher) und ohne kennung_v1 – diese Aufrufe fassen die Kette aus 3.9 nicht an.
	 *
	 * @return array<string, int|string>
	 */
	public function leistungsFelder(#[\SensitiveParameter] string $schluessel, Instanz $instanz, string $nonce): array {
		return [
			'v' => 1,
			'schluessel' => $schluessel,
			'kennung' => $instanz->kennung,
			'instanz' => $instanz->instanz,
			'adresse' => $instanz->adresse(),
			'app' => Paket::APP_ID,
			'app_version' => $this->appVersion(),
			'nc_version' => $this->ncVersion(),
			'nonce' => $nonce,
		];
	}

	private function appVersion(): string {
		return $this->appManager->getAppVersion(Paket::APP_ID);
	}

	private function ncVersion(): string {
		$v = $this->config->getSystemValueString('version', '');
		return implode('.', array_slice(explode('.', $v), 0, 3));
	}

	/** @throws LizenzFehler */
	private function sodiumPruefen(): void {
		if (!$this->lizenz->sodiumVorhanden()) {
			throw new LizenzFehler('sodium_fehlt');
		}
	}

	public static function nonce(): string {
		return Instanz::b64url(random_bytes(16));
	}
}
