<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.1.0 – erzeugt aus pakete/lizenz/php/Anker.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Lizenz;

use OCP\AppFramework\Utility\ITimeFactory;

/**
 * Zeitstempel-Anker (SCHNITTSTELLE 3.13): Kopf-Hash einer Hash-Kette der App an den Lizenzserver, signierte Quittung
 * (Anker-Schlüssel, Zweckzeile nh-lizenz-anker-v1) zurück. Gesendet werden nur Schlüssel, Kennung, Instanz, Adresse,
 * Versionen, Tag, laufende Nummer, Kopf-Hash und Kettenname – kein Inhalt, keine Personendaten.
 *
 *   $quittung = $anker->verankern('nachweis', '2026-12-11', 0, $kopfHash);   // Umschlag {kid, daten, signatur}
 *   $daten = $anker->pruefen($quittung, 'nachweis', '2026-12-11', 0, $kopfHash); // später: null = ungültig
 *
 * Die App speichert den unveränderten Umschlag neben dem Kettenglied und prüft ihn später nur noch über Signatur,
 * App, Kette, Tag, Nummer und Kopf-Hash (die Instanz darf sich bis dahin ändern).
 *
 * @psalm-api
 */
class Anker {
	public const KETTE = '/^[a-z][a-z0-9_]{1,30}$/D';

	public function __construct(
		private Client $client,
		private AnkerSchluessel $ankerSchluessel,
		private OeffentlicheSchluessel $lizenzSchluessel,
		private Speicher $speicher,
		private LizenzDienst $dienst,
		private Lizenz $lizenz,
		private ITimeFactory $zeit,
	) {
	}

	/** Darf diese Nextcloud jetzt verankern? (Plus „anker“, Schlüssel gespeichert, sodium da) */
	public function moeglich(): bool {
		return $this->lizenz->hat('anker') && $this->speicher->schluessel() !== null && Sodium::vorhanden();
	}

	/**
	 * Einen Kettenkopf verankern. Liefert die geprüfte Quittung als Umschlag.
	 *
	 * @param string $kette '' = Standardkette (Feld wird nicht gesendet), sonst Name aus apps.<app>.anker_ketten
	 * @return array{kid: string, daten: string, signatur: string}
	 * @throws LizenzFehler kein_schluessel, ohne_plus, sodium_fehlt, netz, server_429, server_5xx, server_antwort,
	 *                      antwort_ungueltig, anker_abgelehnt (Detail = Grund des Servers)
	 */
	public function verankern(string $kette, string $tag, int $seq, string $kopfHash): array {
		if ($kette !== '' && preg_match(self::KETTE, $kette) !== 1) {
			throw new \InvalidArgumentException('Kettenname');
		}
		if (self::tagBeginn($tag) === null || $seq < 0 || $seq > 4294967295 || preg_match('/^[0-9a-f]{64}$/D', $kopfHash) !== 1) {
			throw new \InvalidArgumentException('Tag, Nummer oder Kopf-Hash');
		}
		$schluessel = $this->speicher->schluessel();
		if ($schluessel === null) {
			throw new LizenzFehler('kein_schluessel');
		}
		if (!Sodium::vorhanden()) {
			throw new LizenzFehler('sodium_fehlt');
		}
		if (!$this->lizenz->hat('anker')) {
			throw new LizenzFehler('ohne_plus');
		}
		$instanz = $this->dienst->aktuelleInstanz();
		$nonce = LizenzDienst::nonce();
		$felder = $this->dienst->leistungsFelder($schluessel, $instanz, $nonce) + ['tag' => $tag, 'seq' => $seq, 'kopf_hash' => $kopfHash];
		if ($kette !== '') {
			$felder['kette'] = $kette;
		}
		$u = $this->client->senden('anker', $felder);
		if (array_keys($u) !== ['kid', 'daten', 'signatur'] || !is_string($u['kid']) || !is_string($u['daten']) || !is_string($u['signatur'])) {
			throw new LizenzFehler('antwort_ungueltig', 'umschlag');
		}
		/** @var array{kid: string, daten: string, signatur: string} $u */
		if (!str_starts_with($u['kid'], 'anker-')) {
			// Ablehnung: Lizenzantwort (Zweckzeile nh-lizenz-antwort-v1) mit Grund
			throw new LizenzFehler('anker_abgelehnt', $this->ablehnungsGrund($u, $instanz, $nonce));
		}
		$d = $this->pruefen($u, $kette, $tag, $seq, $kopfHash);
		if ($d === null
			|| !hash_equals($instanz->instanz, (string)($d['instanz'] ?? ''))
			|| !hash_equals(Schluessel::fingerabdruck($schluessel), (string)($d['schluessel_fp'] ?? ''))
			|| !hash_equals($nonce, (string)($d['nonce'] ?? ''))) {
			throw new LizenzFehler('antwort_ungueltig', 'anker_bindung');
		}
		$zeit = Antwort::zeitLesen((string)($d['zeit'] ?? ''));
		if ($zeit === null || abs($zeit - $this->zeit->getTime()) > Paket::ANKER_ZEIT_TOLERANZ) {
			throw new LizenzFehler('antwort_ungueltig', 'anker_zeit');
		}
		return $u;
	}

	/** Beginn eines Tages JJJJ-MM-TT um 00:00 UTC, oder null, wenn es den Tag nicht gibt. */
	public static function tagBeginn(string $tag): ?int {
		if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $tag, $m) !== 1 || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
			return null;
		}
		return gmmktime(0, 0, 0, (int)$m[2], (int)$m[3], (int)$m[1]);
	}

	/**
	 * Quittung prüfen (sofort und Jahre später): Signatur mit einem eingebauten Anker-Schlüssel, v, App, Kette, Zeit
	 * im Fenster des Tages (Paket::ANKER_TAG_SPAETESTENS) und – wenn angegeben – Tag, Nummer und Kopf-Hash. Liefert
	 * die Daten oder null.
	 *
	 * @param mixed $umschlag dekodiertes JSON {kid, daten, signatur}
	 * @return array<array-key, mixed>|null
	 */
	public function pruefen(mixed $umschlag, string $kette, ?string $tag = null, ?int $seq = null, ?string $kopfHash = null): ?array {
		if (!is_array($umschlag) || !Sodium::vorhanden()) {
			return null;
		}
		$kid = $umschlag['kid'] ?? null;
		$daten = $umschlag['daten'] ?? null;
		$sig = $umschlag['signatur'] ?? null;
		if (!is_string($kid) || !is_string($daten) || !is_string($sig) || strlen($daten) > 4000) {
			return null;
		}
		$pk = $this->ankerSchluessel->fuer($kid);
		$s = Antwort::b64urlDekodieren($sig);
		$roh = Antwort::b64urlDekodieren($daten);
		if ($pk === null || $s === null || strlen($s) !== 64 || $roh === null) {
			return null;
		}
		try {
			if (!sodium_crypto_sign_verify_detached($s, Paket::ZWECK_ANKER . "\n" . $kid . "\n" . $daten, $pk)) {
				return null;
			}
			$d = json_decode($roh, true, 4, JSON_THROW_ON_ERROR);
		} catch (\SodiumException|\JsonException) {
			return null;
		}
		$felder = ['v', 'app', 'instanz', 'schluessel_fp', 'tag', 'seq', 'kopf_hash', 'zeit', 'nonce'];
		if ($kette !== '') {
			$felder[] = 'kette';
		}
		if (!is_array($d) || array_keys($d) !== $felder || $d['v'] !== 1 || $d['app'] !== Paket::APP_ID
			|| ($kette !== '' && $d['kette'] !== $kette)
			|| !is_string($d['tag']) || !is_int($d['seq']) || !is_string($d['kopf_hash']) || !is_string($d['zeit'])) {
			return null;
		}
		// Befund 1: ausgestellt am Tag selbst oder kurz danach (einen Tag Spielraum davor: der Tag kann ein lokaler sein,
		// die Serverzeit ist UTC), nie Monate später
		$zeit = Antwort::zeitLesen($d['zeit']);
		$beginn = self::tagBeginn($d['tag']);
		if ($zeit === null || $beginn === null || $zeit < $beginn - 86400 || $zeit >= $beginn + (Paket::ANKER_TAG_SPAETESTENS + 1) * 86400) {
			return null;
		}
		if (($tag !== null && $d['tag'] !== $tag) || ($seq !== null && $d['seq'] !== $seq)
			|| ($kopfHash !== null && !hash_equals($kopfHash, $d['kopf_hash']))) {
			return null;
		}
		return $d;
	}

	/**
	 * Grund einer Ablehnung, nur aus einer gültig signierten Lizenzantwort zu genau dieser Anfrage; sonst
	 * „unbestaetigt“ (dann ändert die Antwort nichts, es war wie kein Kontakt).
	 *
	 * @param array{kid: string, daten: string, signatur: string} $u
	 */
	private function ablehnungsGrund(array $u, Instanz $instanz, string $nonce): string {
		$pk = $this->lizenzSchluessel->fuer($u['kid']);
		$s = Antwort::b64urlDekodieren($u['signatur']);
		$roh = Antwort::b64urlDekodieren($u['daten']);
		if ($pk === null || $s === null || strlen($s) !== 64 || $roh === null || strlen($u['daten']) > 12000) {
			return 'unbestaetigt';
		}
		try {
			if (!sodium_crypto_sign_verify_detached($s, Paket::ZWECK_ANTWORT . "\n" . $u['kid'] . "\n" . $u['daten'], $pk)) {
				return 'unbestaetigt';
			}
			$d = json_decode($roh, true, 4, JSON_THROW_ON_ERROR);
		} catch (\SodiumException|\JsonException) {
			return 'unbestaetigt';
		}
		if (!is_array($d) || ($d['gueltig'] ?? null) !== false || ($d['app'] ?? null) !== Paket::APP_ID
			|| !hash_equals($nonce, (string)($d['nonce'] ?? '')) || !hash_equals($instanz->instanz, (string)($d['instanz'] ?? ''))
			|| !is_string($d['grund'] ?? null)) {
			return 'unbestaetigt';
		}
		$grund = (string)$d['grund'];
		return preg_match('/^[a-z_]{1,32}$/D', $grund) === 1 ? $grund : 'unbestaetigt';
	}
}
