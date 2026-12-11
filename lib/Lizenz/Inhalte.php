<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.1.0 – erzeugt aus pakete/lizenz/php/Inhalte.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Lizenz;

use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use Psr\Log\LoggerInterface;

/**
 * Gepflegte Inhaltspakete vom Lizenzserver (SCHNITTSTELLE 3.15).
 *
 *   $profile = $inhalte->aktuell('laenderprofile');  // array oder null → eingebauten Grundstand nehmen
 *
 * Ein Paket gilt nur, wenn (bei jedem Lesen neu geprüft) die Lieferung gültig signiert ist (Lizenzschlüssel, Zweckzeile
 * nh-lizenz-inhalt-v1), zu genau dieser Nextcloud und diesem Schlüssel gehört, die Inhaltsbytes zum signierten Hash
 * passen, die Schemaprüfung der App besteht, Plus für die Funktion des Pakets an ist und nutzbar_bis nicht vorbei ist.
 * Abgeholt wird nur im Hintergrundjob (höchstens einmal am Tag) oder auf Klick des Admins; nie beim Seitenaufruf.
 * Nichts wird gelöscht: Eine Ablehnung oder ein Ausfall ändert nur die Meldung, der Rückfall ist der Grundstand der App.
 *
 * @psalm-api
 */
class Inhalte {
	public const DATEN_FELDER = ['v', 'gueltig', 'grund', 'app', 'paket', 'version', 'stand', 'pruefen_bis', 'inhalt_sha256', 'inhalt_bytes',
		'stufe', 'nutzbar_bis', 'instanz', 'kennung', 'adresse', 'schluessel_fp', 'nonce', 'ausgestellt'];
	public const ZUSTAENDE = ['aktuell', 'veraltet', 'abgelaufen', 'ohne_plus', 'keins', 'ungueltig'];

	/** @var array<string, array{zustand: string, inhalt: ?array, daten: ?array}> je Paket, nur für diesen Prozess */
	private array $gelesen = [];

	public function __construct(
		private InhaltQuelle $quelle,
		private InhaltAblage $ablage,
		private Client $client,
		private OeffentlicheSchluessel $schluessel,
		private Speicher $speicher,
		private LizenzDienst $dienst,
		private Lizenz $lizenz,
		private IAppConfig $appConfig,
		private ITimeFactory $zeit,
		private LoggerInterface $logger,
	) {
	}

	/** @return array<string, string> Paket => Funktion */
	public function pakete(): array {
		$aus = [];
		foreach ($this->quelle->inhaltPakete() as $paket => $funktion) {
			/** @psalm-suppress RedundantConditionGivenDocblockType die App-Seite hält sich vielleicht nicht an den Typ */
			if (is_string($paket) && preg_match(Anker::KETTE, $paket) === 1) {
				$aus[$paket] = $funktion;
			}
		}
		return $aus;
	}

	/**
	 * Inhalt eines Pakets, wenn er jetzt verwendet werden darf, sonst null (dann gilt der eingebaute Grundstand).
	 *
	 * @return array<array-key, mixed>|null
	 */
	public function aktuell(string $paket): ?array {
		$z = $this->lesen($paket);
		return in_array($z['zustand'], ['aktuell', 'veraltet'], true) ? $z['inhalt'] : null;
	}

	/**
	 * Stand für die Plus-Seite und die Diagnose.
	 *
	 * @return array{paket: string, funktion: string, zustand: string, version: ?int, stand: ?string, pruefen_bis: ?string,
	 *               nutzbar_bis: ?string, letzter_abruf: ?string, letzter_fehler: ?string}
	 */
	public function stand(string $paket): array {
		$z = $this->lesen($paket);
		$d = $z['daten'];
		$erfolg = $this->appConfig->getValueInt(Paket::APP_ID, $this->schl($paket, 'erfolg'), 0, true);
		$fehler = $this->appConfig->getValueString(Paket::APP_ID, $this->schl($paket, 'fehler'), '', true);
		return [
			'paket' => $paket,
			'funktion' => $this->pakete()[$paket] ?? '',
			'zustand' => $z['zustand'],
			'version' => $d !== null ? (int)$d['version'] : null,
			'stand' => $d !== null ? (string)$d['stand'] : null,
			'pruefen_bis' => $d !== null && is_string($d['pruefen_bis']) ? $d['pruefen_bis'] : null,
			'nutzbar_bis' => $d !== null ? (string)$d['nutzbar_bis'] : null,
			'letzter_abruf' => $erfolg > 0 ? gmdate('Y-m-d\TH:i:s\Z', $erfolg) : null,
			'letzter_fehler' => $fehler !== '' ? $fehler : null,
		];
	}

	/** @return list<array{paket: string, funktion: string, zustand: string, version: ?int, stand: ?string, pruefen_bis: ?string, nutzbar_bis: ?string, letzter_abruf: ?string, letzter_fehler: ?string}> */
	public function alleStaende(): array {
		return array_map(fn (string $p) => $this->stand($p), array_keys($this->pakete()));
	}

	/**
	 * Alle Pakete abholen, die fällig sind (LizenzPruefJob, nach der Lizenzprüfung). Fehler nur ins Log und in den
	 * Paketstand, nie als Ausnahme.
	 */
	public function imHintergrund(): void {
		if ($this->speicher->schluessel() === null || !Sodium::vorhanden()) {
			return;
		}
		$jetzt = $this->zeit->getTime();
		foreach ($this->pakete() as $paket => $funktion) {
			if (!$this->lizenz->hat($funktion)) {
				continue;
			}
			$z = $this->lesen($paket)['zustand'];
			$versuch = $this->appConfig->getValueInt(Paket::APP_ID, $this->schl($paket, 'versuch'), 0, true);
			$erfolg = $this->appConfig->getValueInt(Paket::APP_ID, $this->schl($paket, 'erfolg'), 0, true);
			$faellig = !in_array($z, ['aktuell', 'veraltet'], true) || $jetzt - $erfolg >= Paket::INHALT_ABSTAND + $this->dienst->versatz();
			if (!$faellig || $jetzt - $versuch < Paket::INHALT_FEHLER_ABSTAND) {
				continue;
			}
			try {
				$this->holen($paket);
			} catch (LizenzFehler $e) {
				$this->logger->info('Inhaltspaket {paket}: {grund}', ['app' => Paket::APP_ID, 'paket' => $paket, 'grund' => $e->grund]);
			}
		}
	}

	/**
	 * Ein Paket beim Lizenzserver holen und nach voller Prüfung speichern.
	 *
	 * @return string neu | unveraendert | abgelehnt
	 * @throws LizenzFehler kein_schluessel, ohne_plus, sodium_fehlt, gedrosselt, netz, server_*, antwort_ungueltig, paket_unbekannt
	 */
	public function holen(string $paket, bool $sofort = false): string {
		$funktion = $this->pakete()[$paket] ?? null;
		if ($funktion === null) {
			throw new LizenzFehler('paket_unbekannt');
		}
		$schluessel = $this->speicher->schluessel();
		if ($schluessel === null) {
			throw new LizenzFehler('kein_schluessel');
		}
		if (!Sodium::vorhanden()) {
			throw new LizenzFehler('sodium_fehlt');
		}
		if (!$this->lizenz->hat($funktion)) {
			throw new LizenzFehler('ohne_plus');
		}
		$jetzt = $this->zeit->getTime();
		if ($sofort) {
			$letzte = $this->appConfig->getValueInt(Paket::APP_ID, $this->schl($paket, 'sofort'), 0, true);
			if ($jetzt - $letzte < Paket::SOFORT_ABSTAND && $jetzt >= $letzte) {
				throw new LizenzFehler('gedrosselt');
			}
			$this->appConfig->setValueInt(Paket::APP_ID, $this->schl($paket, 'sofort'), $jetzt, true);
		}
		$this->appConfig->setValueInt(Paket::APP_ID, $this->schl($paket, 'versuch'), $jetzt, true);
		try {
			$ergebnis = $this->abholen($paket, $schluessel, $jetzt);
		} catch (LizenzFehler $e) {
			$this->appConfig->setValueString(Paket::APP_ID, $this->schl($paket, 'fehler'), substr($e->grund, 0, 40), true);
			throw $e;
		}
		return $ergebnis;
	}

	/** @throws LizenzFehler */
	private function abholen(string $paket, #[\SensitiveParameter] string $schluessel, int $jetzt): string {
		$instanz = $this->dienst->aktuelleInstanz();
		$fp = Schluessel::fingerabdruck($schluessel);
		$bisher = $this->lesen($paket);
		$hatVersion = in_array($bisher['zustand'], ['aktuell', 'veraltet', 'abgelaufen', 'ohne_plus'], true) && $bisher['daten'] !== null
			? (int)$bisher['daten']['version'] : 0;
		$nonce = LizenzDienst::nonce();
		$u = $this->client->senden('inhalt', $this->dienst->leistungsFelder($schluessel, $instanz, $nonce) + ['paket' => $paket, 'version' => $hatVersion]);

		$inhaltText = null;
		if (array_key_exists('inhalt', $u)) {
			if (!is_string($u['inhalt'])) {
				throw new LizenzFehler('antwort_ungueltig', 'inhalt_typ');
			}
			$inhaltText = $u['inhalt'];
			unset($u['inhalt']);
		}
		$d = $this->datenPruefen($u, $paket, $instanz, $fp);
		if (!hash_equals($nonce, (string)$d['nonce'])) {
			throw new LizenzFehler('antwort_ungueltig', 'nonce');
		}
		$ausgestellt = (int)Antwort::zeitLesen((string)$d['ausgestellt']);
		if ($ausgestellt > $jetzt + Paket::ZUKUNFT_TOLERANZ) {
			throw new LizenzFehler('antwort_ungueltig', 'zukunft');
		}
		if ($d['gueltig'] === false) {
			if ($inhaltText !== null) {
				throw new LizenzFehler('antwort_ungueltig', 'inhalt_bei_ablehnung');
			}
			$this->appConfig->setValueString(Paket::APP_ID, $this->schl($paket, 'fehler'), 'abgelehnt_' . (string)$d['grund'], true);
			return 'abgelehnt';
		}
		$alt = $this->gespeichert($paket);
		$altDaten = $bisher['daten'];
		if ($altDaten !== null) {
			// nie zurück: keine kleinere Version, keine ältere Lieferung
			$altZeit = (int)Antwort::zeitLesen((string)$altDaten['ausgestellt']);
			if ((int)$d['version'] < (int)$altDaten['version']) {
				throw new LizenzFehler('antwort_ungueltig', 'version_zurueck');
			}
			if ($ausgestellt < $altZeit) {
				throw new LizenzFehler('antwort_ungueltig', 'veraltet');
			}
		}
		/** @var array{kid: string, daten: string, signatur: string} $u */
		if ($d['inhalt_sha256'] === null) {
			// „unverändert“: nur mit gültig gespeicherter Lieferung derselben Version
			if ($inhaltText !== null || $alt === null || $altDaten === null || (int)$d['version'] !== (int)$altDaten['version']
				|| !in_array($bisher['zustand'], ['aktuell', 'veraltet', 'abgelaufen', 'ohne_plus'], true)) {
				throw new LizenzFehler('antwort_ungueltig', 'unveraendert_ohne_stand');
			}
			$this->speichern($paket, $alt['lieferung'], $alt['inhalt'], $u);
			$ergebnis = 'unveraendert';
		} else {
			if ($inhaltText === null) {
				throw new LizenzFehler('antwort_ungueltig', 'inhalt_fehlt');
			}
			$bytes = Antwort::b64urlDekodieren($inhaltText);
			if ($bytes === null || strlen($bytes) > Paket::MAX_PAKET_BYTES || strlen($bytes) !== $d['inhalt_bytes']
				|| !hash_equals((string)$d['inhalt_sha256'], hash('sha256', $bytes))) {
				throw new LizenzFehler('antwort_ungueltig', 'inhalt_hash');
			}
			if ($this->inhaltLesen($paket, $bytes) === null) {
				throw new LizenzFehler('antwort_ungueltig', 'inhalt_schema');
			}
			$this->speichern($paket, $u, $inhaltText, null);
			$ergebnis = 'neu';
		}
		$this->appConfig->setValueInt(Paket::APP_ID, $this->schl($paket, 'erfolg'), $jetzt, true);
		$this->appConfig->deleteKey(Paket::APP_ID, $this->schl($paket, 'fehler'));
		unset($this->gelesen[$paket]);
		$this->logger->info('Inhaltspaket {paket}: {ergebnis}, Version {version}', ['app' => Paket::APP_ID, 'paket' => $paket, 'ergebnis' => $ergebnis, 'version' => $d['version']]);
		return $ergebnis;
	}

	/** Alles vergessen (Deinstallation; nicht beim Entfernen des Schlüssels – dann greift ohnehin der Grundstand). */
	public function allesLoeschen(): void {
		$this->ablage->allesLoeschen();
		foreach ($this->appConfig->getKeys(Paket::APP_ID) as $k) {
			if (str_starts_with($k, 'inhalt_')) {
				$this->appConfig->deleteKey(Paket::APP_ID, $k);
			}
		}
		$this->gelesen = [];
	}

	// ---------------------------------------------------------------- Lesen und Prüfen

	/** @return array{zustand: string, inhalt: ?array, daten: ?array} */
	private function lesen(string $paket): array {
		if (isset($this->gelesen[$paket])) {
			return $this->gelesen[$paket];
		}
		$z = $this->lesenOhneCache($paket);
		// Plus und Zeit können sich innerhalb eines Prozesses ändern (Job, Klick): nur den Inhalt merken
		$this->gelesen[$paket] = $z;
		return $z;
	}

	/** @return array{zustand: string, inhalt: ?array, daten: ?array} */
	private function lesenOhneCache(string $paket): array {
		$funktion = $this->pakete()[$paket] ?? null;
		$g = $this->gespeichert($paket);
		if ($funktion === null || $g === null) {
			return ['zustand' => 'keins', 'inhalt' => null, 'daten' => null];
		}
		$schluessel = $this->speicher->schluessel();
		if ($schluessel === null || !Sodium::vorhanden()) {
			return ['zustand' => 'ohne_plus', 'inhalt' => null, 'daten' => null];
		}
		$instanz = $this->dienst->aktuelleInstanz();
		$fp = Schluessel::fingerabdruck($schluessel);
		try {
			$d = $this->datenPruefen($g['lieferung'], $paket, $instanz, $fp);
			$bytes = Antwort::b64urlDekodieren($g['inhalt']);
			if ($d['gueltig'] !== true || $bytes === null || $d['inhalt_sha256'] === null || strlen($bytes) !== $d['inhalt_bytes']
				|| !hash_equals((string)$d['inhalt_sha256'], hash('sha256', $bytes))) {
				throw new LizenzFehler('antwort_ungueltig', 'gespeichert');
			}
			$nutzbar = (int)Antwort::zeitLesen((string)$d['nutzbar_bis']);
			if ($g['erneuerung'] !== null) {
				$e = $this->datenPruefen($g['erneuerung'], $paket, $instanz, $fp);
				if ($e['gueltig'] !== true || $e['version'] !== $d['version'] || $e['inhalt_sha256'] !== null) {
					throw new LizenzFehler('antwort_ungueltig', 'erneuerung');
				}
				$nutzbar = max($nutzbar, (int)Antwort::zeitLesen((string)$e['nutzbar_bis']));
				/** @psalm-suppress MixedAssignment geprüft in datenPruefen */
				$d['nutzbar_bis'] = $e['nutzbar_bis'];
				/** @psalm-suppress MixedAssignment geprüft in datenPruefen */
				$d['ausgestellt'] = $e['ausgestellt'];
			}
		} catch (LizenzFehler) {
			return ['zustand' => 'ungueltig', 'inhalt' => null, 'daten' => null];
		}
		$inhalt = $this->inhaltLesen($paket, $bytes);
		if ($inhalt === null) {
			return ['zustand' => 'ungueltig', 'inhalt' => null, 'daten' => null];
		}
		if (!$this->lizenz->hat($funktion)) {
			return ['zustand' => 'ohne_plus', 'inhalt' => null, 'daten' => $d];
		}
		// gegen eine zurückgestellte Uhr: die höchste je gesehene Zeit zählt (Speicher::zeitMax, Befund 9)
		$jetzt = max($this->zeit->getTime(), $this->speicher->zeitMax());
		if ($jetzt > $nutzbar) {
			return ['zustand' => 'abgelaufen', 'inhalt' => null, 'daten' => $d];
		}
		$pruefenBis = is_string($d['pruefen_bis']) ? $d['pruefen_bis'] : null;
		$veraltet = $pruefenBis !== null && gmdate('Y-m-d', $this->zeit->getTime()) > $pruefenBis;
		return ['zustand' => $veraltet ? 'veraltet' : 'aktuell', 'inhalt' => $inhalt, 'daten' => $d];
	}

	/** @return array<array-key, mixed>|null */
	private function inhaltLesen(string $paket, string $bytes): ?array {
		try {
			/** @var mixed $j */
			$j = json_decode($bytes, true, 32, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return null;
		}
		if (!is_array($j) || ($j !== [] && array_is_list($j))) {
			return null;
		}
		/** @var array<array-key, mixed> $j */
		try {
			return $this->quelle->inhaltPruefen($paket, $j) ? $j : null;
		} catch (\Throwable) {
			return null;
		}
	}

	/**
	 * Signatur und Bindung einer Lieferung (ohne Nonce, die prüft nur der Abruf).
	 *
	 * @param array<array-key, mixed> $u
	 * @return array<string, mixed>
	 * @throws LizenzFehler antwort_ungueltig
	 */
	private function datenPruefen(array $u, string $paket, Instanz $instanz, string $fp): array {
		if (array_keys($u) !== ['kid', 'daten', 'signatur'] || !is_string($u['kid']) || !is_string($u['daten']) || !is_string($u['signatur'])) {
			throw new LizenzFehler('antwort_ungueltig', 'umschlag');
		}
		if (preg_match('/^[a-z0-9-]{1,32}$/D', $u['kid']) !== 1 || strlen($u['daten']) > 6000) {
			throw new LizenzFehler('antwort_ungueltig', 'umschlag_format');
		}
		$pk = $this->schluessel->fuer($u['kid']);
		$sig = Antwort::b64urlDekodieren($u['signatur']);
		$roh = Antwort::b64urlDekodieren($u['daten']);
		if ($pk === null || $sig === null || strlen($sig) !== 64 || $roh === null) {
			throw new LizenzFehler('antwort_ungueltig', 'signatur_format');
		}
		try {
			$ok = sodium_crypto_sign_verify_detached($sig, Paket::ZWECK_INHALT . "\n" . $u['kid'] . "\n" . $u['daten'], $pk);
			$d = $ok ? json_decode($roh, true, 4, JSON_THROW_ON_ERROR) : null;
		} catch (\SodiumException|\JsonException) {
			$d = null;
		}
		if (!is_array($d) || array_keys($d) !== self::DATEN_FELDER) {
			throw new LizenzFehler('antwort_ungueltig', 'signatur');
		}
		/** @var mixed $gueltig */
		$gueltig = $d['gueltig'];
		$ok = $d['v'] === 1 && is_bool($gueltig) && $d['app'] === Paket::APP_ID && $d['paket'] === $paket
			&& is_string($d['instanz']) && hash_equals($instanz->instanz, $d['instanz'])
			&& is_string($d['kennung']) && hash_equals($instanz->kennung, $d['kennung'])
			&& $d['adresse'] === $instanz->adresse()
			&& is_string($d['schluessel_fp']) && hash_equals($fp, $d['schluessel_fp'])
			&& is_string($d['nonce']) && preg_match('/^[A-Za-z0-9_-]{22}$/D', $d['nonce']) === 1
			&& is_string($d['ausgestellt']) && Antwort::zeitLesen($d['ausgestellt']) !== null;
		if ($ok && $gueltig === true) {
			/** @var mixed $sha */
			$sha = $d['inhalt_sha256'];
			$ok = $d['grund'] === null
				&& is_int($d['version']) && $d['version'] >= 1 && $d['version'] <= 999999
				&& is_string($d['stand']) && self::datum($d['stand'])
				&& ($d['pruefen_bis'] === null || (is_string($d['pruefen_bis']) && self::datum($d['pruefen_bis'])))
				&& (($sha === null && $d['inhalt_bytes'] === null)
					|| (is_string($sha) && preg_match('/^[0-9a-f]{64}$/D', $sha) === 1 && is_int($d['inhalt_bytes']) && $d['inhalt_bytes'] >= 2))
				&& is_string($d['stufe']) && strlen($d['stufe']) <= 16
				&& is_string($d['nutzbar_bis']) && Antwort::zeitLesen($d['nutzbar_bis']) !== null;
		} elseif ($ok) {
			$ok = is_string($d['grund']) && preg_match('/^[a-z_]{1,32}$/D', $d['grund']) === 1 && $d['version'] === null && $d['inhalt_sha256'] === null;
		}
		if (!$ok) {
			throw new LizenzFehler('antwort_ungueltig', 'daten');
		}
		/** @var array<string, mixed> $d */
		return $d;
	}

	/** @return array{lieferung: array<array-key, mixed>, inhalt: string, erneuerung: array<array-key, mixed>|null}|null */
	private function gespeichert(string $paket): ?array {
		$text = $this->ablage->lesen($paket);
		$merk = $this->appConfig->getValueString(Paket::APP_ID, $this->schl($paket, 'datei'), '', true);
		// Die Datei liegt außerhalb der Datenbank: Ihr Hash steht in der App-Konfiguration, ein Austausch fällt auf
		if ($text === null || $merk === '' || !hash_equals($merk, hash('sha256', $text))) {
			return null;
		}
		try {
			$j = json_decode($text, true, 4, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return null;
		}
		if (!is_array($j) || !is_array($j['lieferung'] ?? null) || !is_string($j['inhalt'] ?? null)
			|| !(($j['erneuerung'] ?? null) === null || is_array($j['erneuerung']))) {
			return null;
		}
		/** @var array<array-key, mixed> $lieferung */
		$lieferung = $j['lieferung'];
		/** @var string $inhalt */
		$inhalt = $j['inhalt'];
		/** @var array<array-key, mixed>|null $erneuerung */
		$erneuerung = $j['erneuerung'] ?? null;
		return ['lieferung' => $lieferung, 'inhalt' => $inhalt, 'erneuerung' => $erneuerung];
	}

	/**
	 * @param array<array-key, mixed> $lieferung
	 * @param array<array-key, mixed>|null $erneuerung
	 */
	private function speichern(string $paket, array $lieferung, string $inhalt, ?array $erneuerung): void {
		$text = json_encode(['lieferung' => $lieferung, 'inhalt' => $inhalt, 'erneuerung' => $erneuerung], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
		$this->ablage->schreiben($paket, $text);
		$this->appConfig->setValueString(Paket::APP_ID, $this->schl($paket, 'datei'), hash('sha256', $text), true);
	}

	private function schl(string $paket, string $was): string {
		return 'inhalt_' . $paket . '_' . $was;
	}

	private static function datum(string $s): bool {
		return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $s, $m) === 1 && checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
	}
}
