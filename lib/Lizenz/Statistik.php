<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.1.0 – erzeugt aus pakete/lizenz/php/Statistik.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Lizenz;

use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use Psr\Log\LoggerInterface;

/**
 * Anonyme Nutzungsstatistik, nur mit Zustimmung (Opt-in, Standard aus).
 *
 *  - Ohne Einschalten durch einen Admin wird nichts gesendet; ausschalten wirkt sofort (der Job fragt vor jedem
 *    Senden) und löscht die Kennung.
 *  - Kennung: 32 Zufallsbytes, nur dafür erzeugt, je App eigene. Nicht aus instanceid, Adresse oder Lizenzschlüssel
 *    abgeleitet; „Neue Kennung“ erzeugt eine neue.
 *  - Inhalt (daten()): App und Version, Nextcloud-Hauptversion, PHP-Version (major.minor), Datenbanktyp, Sprache der
 *    Instanz, Plus ja/nein, Nutzerzahl und Zählwerte der App nur als Bereich, eingeschaltete Funktionen ja/nein.
 *  - Gesendet höchstens einmal je Kalenderwoche (ISO), frühestens 3 Tage nach dem letzten Mal, verteilt über die
 *    ersten drei Tage der Woche (fester Versatz je Kennung). Aufgerufen von LizenzPruefJob.
 *
 * @psalm-api
 */
class Statistik {
	public const AN = 'statistik_an';
	public const KENNUNG = 'statistik_kennung';
	public const GESENDET = 'statistik_gesendet';
	public const VERSUCHT = 'statistik_versucht';
	public const FEHLER = 'statistik_fehler';
	public const ALLE = [self::AN, self::KENNUNG, self::GESENDET, self::VERSUCHT, self::FEHLER];

	public const MIN_ABSTAND = 3 * 86400;
	public const VERSATZ_MAX = 3 * 86400;
	/** nach einem Fehlschlag frühestens so viel später erneut */
	public const WIEDERHOLEN = 6 * 3600;
	public const DATENBANKEN = ['mysql', 'pgsql', 'sqlite', 'oracle', 'andere'];
	private const NAME = '/^[a-z][a-z0-9_]{1,30}$/D';
	private const MAX_WERTE = 12;
	private const MAX_FUNKTIONEN = 16;

	public function __construct(
		private IAppConfig $appConfig,
		private IConfig $config,
		private IAppManager $appManager,
		private IUserManager $nutzer,
		private IFactory $l10n,
		private ITimeFactory $zeit,
		private Lizenz $lizenz,
		private Client $client,
		private LoggerInterface $logger,
		private ?DiagnoseQuelle $quelle = null,
	) {
	}

	public function istAn(): bool {
		return $this->appConfig->getValueBool(Paket::APP_ID, self::AN, false, true) && $this->kennung() !== null;
	}

	public function kennung(): ?string {
		$k = $this->appConfig->getValueString(Paket::APP_ID, self::KENNUNG, '', true);
		return preg_match('/^[A-Za-z0-9_-]{43}$/D', $k) === 1 ? $k : null;
	}

	/** Einschalten (Admin). Eine Kennung entsteht erst jetzt. */
	public function einschalten(): void {
		if ($this->kennung() === null) {
			$this->neueKennungSetzen();
		}
		$this->appConfig->setValueBool(Paket::APP_ID, self::AN, true, true);
	}

	/** Ausschalten (Admin, Deinstallation): sofort Schluss, Kennung und Zeiten weg. */
	public function ausschalten(): void {
		foreach (self::ALLE as $k) {
			$this->appConfig->deleteKey(Paket::APP_ID, $k);
		}
	}

	/** Neue Kennung (nur wenn eingeschaltet); die alte taucht beim Server danach nicht mehr auf. */
	public function neueKennung(): void {
		if ($this->istAn()) {
			$this->neueKennungSetzen();
			$this->appConfig->deleteKey(Paket::APP_ID, self::GESENDET);
		}
	}

	private function neueKennungSetzen(): void {
		$this->appConfig->setValueString(Paket::APP_ID, self::KENNUNG, Instanz::b64url(random_bytes(32)), true);
	}

	/**
	 * Genau die Daten, die gesendet würden. Ausgeschaltet gibt es noch keine Kennung; dann steht dort ein Platzhalter
	 * (gesendet wird ausgeschaltet ohnehin nichts).
	 *
	 * @return array{v: int, kennung: string, app: string, app_version: string, nc: int, php: string, db: string, sprache: string, plus: bool, nutzer: string, werte: array<string, string>, funktionen: array<string, bool>}
	 */
	public function daten(): array {
		$werte = [];
		$funktionen = [];
		try {
			foreach ($this->quelle?->nutzung() ?? [] as $name => $n) {
				if (preg_match(self::NAME, $name) === 1 && count($werte) < self::MAX_WERTE) {
					$werte[$name] = Bereich::klein($n);
				}
			}
			foreach ($this->quelle?->nutzungGross() ?? [] as $name => $n) {
				if (preg_match(self::NAME, $name) === 1 && count($werte) < self::MAX_WERTE) {
					$werte[$name] = Bereich::gross($n);
				}
			}
			foreach ($this->quelle?->funktionenAktiv() ?? [] as $name => $an) {
				if (preg_match(self::NAME, $name) === 1 && count($funktionen) < self::MAX_FUNKTIONEN) {
					$funktionen[$name] = $an;
				}
			}
		} catch (\Throwable) {
			// z. B. Tabelle fehlt mitten im Update: dann nur die Grunddaten
			$werte = [];
			$funktionen = [];
		}
		ksort($werte);
		ksort($funktionen);
		return [
			'v' => 1,
			'kennung' => $this->kennung() ?? '(new random identifier)',
			'app' => Paket::APP_ID,
			'app_version' => $this->appVersion(),
			'nc' => $this->ncHaupt(),
			'php' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
			'db' => $this->datenbank(),
			'sprache' => $this->sprache(),
			'plus' => $this->lizenz->zustand()->plusAn(),
			'nutzer' => Bereich::klein($this->nutzerZahl()),
			'werte' => $werte,
			'funktionen' => $funktionen,
		];
	}

	/**
	 * Stand für die Einstellungsseite.
	 *
	 * @return array{an: bool, ziel: string, gesendet: string|null, fehler: string|null}
	 */
	public function stand(): array {
		$gesendet = $this->appConfig->getValueInt(Paket::APP_ID, self::GESENDET, 0, true);
		$fehler = $this->appConfig->getValueString(Paket::APP_ID, self::FEHLER, '', true);
		return [
			'an' => $this->istAn(),
			'ziel' => $this->client->zielHost(),
			'gesendet' => $gesendet > 0 ? Uebersicht::iso($gesendet) : null,
			'fehler' => $fehler !== '' ? $fehler : null,
		];
	}

	/** Ist eine Sendung fällig? Nur eingeschaltet, einmal je ISO-Woche, frühestens 3 Tage nach der letzten. */
	public function faellig(int $jetzt): bool {
		$kennung = $this->kennung();
		if ($kennung === null || !$this->istAn()) {
			return false;
		}
		$gesendet = $this->appConfig->getValueInt(Paket::APP_ID, self::GESENDET, 0, true);
		$versucht = $this->appConfig->getValueInt(Paket::APP_ID, self::VERSUCHT, 0, true);
		return self::faelligNach($jetzt, $gesendet, $versucht, $kennung);
	}

	/** Reine Rechnung (für Tests): siehe faellig(). */
	public static function faelligNach(int $jetzt, int $gesendet, int $versucht, string $kennung): bool {
		if ($gesendet > 0 && (self::woche($jetzt) === self::woche($gesendet) || $jetzt - $gesendet < self::MIN_ABSTAND)) {
			return false;
		}
		if ($versucht > $gesendet && $jetzt - $versucht < self::WIEDERHOLEN) {
			return false;
		}
		return self::seitWochenbeginn($jetzt) >= self::versatz($kennung);
	}

	public static function woche(int $t): string {
		return gmdate('o-\WW', $t);
	}

	public static function seitWochenbeginn(int $t): int {
		return ((int)gmdate('N', $t) - 1) * 86400 + $t % 86400;
	}

	/** Fester Versatz je Kennung (0 bis 3 Tage), damit nicht alle Nextclouds montags um 0 Uhr senden. */
	public static function versatz(string $kennung): int {
		return hexdec(substr(hash('sha256', 'nh-statistik-versatz-v1' . "\n" . $kennung), 0, 7)) % self::VERSATZ_MAX;
	}

	/**
	 * Aus dem Hintergrundjob: sendet, wenn eingeschaltet und fällig. Fehler landen nur im Speicher (und als Hinweis
	 * im Log), nie als Ausnahme – die Lizenzprüfung im selben Job läuft davon unberührt.
	 */
	public function imHintergrund(): void {
		$jetzt = $this->zeit->getTime();
		if (!$this->faellig($jetzt)) {
			return;
		}
		$this->appConfig->setValueInt(Paket::APP_ID, self::VERSUCHT, $jetzt, true);
		try {
			$antwort = $this->client->senden('statistik', $this->daten());
			if (($antwort['ok'] ?? null) !== true) {
				throw new LizenzFehler('server_antwort');
			}
		} catch (LizenzFehler $e) {
			$this->appConfig->setValueString(Paket::APP_ID, self::FEHLER, $e->grund, true);
			$this->logger->info('Nutzungsstatistik nicht gesendet: {grund}', ['app' => Paket::APP_ID, 'grund' => $e->grund]);
			return;
		}
		// Zwischen Senden und hier ausgeschaltet? Dann nichts mehr merken (ausschalten() hat alles gelöscht).
		if (!$this->istAn()) {
			return;
		}
		$this->appConfig->setValueInt(Paket::APP_ID, self::GESENDET, $jetzt, true);
		$this->appConfig->setValueString(Paket::APP_ID, self::FEHLER, '', true);
	}

	private function appVersion(): string {
		$v = $this->appManager->getAppVersion(Paket::APP_ID);
		return preg_match('/^\d{1,3}\.\d{1,3}\.\d{1,3}(-[a-z0-9.]{1,16})?$/D', $v) === 1 ? $v : '0.0.0';
	}

	private function ncHaupt(): int {
		$haupt = (int)explode('.', $this->config->getSystemValueString('version', '0'))[0];
		return $haupt >= 20 && $haupt <= 99 ? $haupt : 0;
	}

	/** Aus config.php (dbtype); MariaDB läuft dort als „mysql“. */
	private function datenbank(): string {
		return self::datenbankTyp($this->config->getSystemValueString('dbtype', 'sqlite'));
	}

	public static function datenbankTyp(string $dbtype): string {
		return match ($dbtype) {
			'mysql' => 'mysql',
			'pgsql' => 'pgsql',
			'sqlite', 'sqlite3' => 'sqlite',
			'oci' => 'oracle',
			default => 'andere',
		};
	}

	private function sprache(): string {
		try {
			$s = $this->l10n->findGenericLanguage();
		} catch (\Throwable) {
			$s = '';
		}
		return preg_match('/^[a-z]{2,3}(_[A-Za-z]{2,4})?$/D', $s) === 1 ? $s : 'en';
	}

	private function nutzerZahl(): int {
		try {
			return max(0, $this->nutzer->countSeenUsers());
		} catch (\Throwable) {
			return 0;
		}
	}
}
