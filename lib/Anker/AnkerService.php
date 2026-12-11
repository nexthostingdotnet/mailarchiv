<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Anker;

use OCA\MailArchiv\AppInfo\Application;
use OCA\MailArchiv\Lizenz\Anker;
use OCA\MailArchiv\Lizenz\AnkerSchluessel;
use OCA\MailArchiv\Lizenz\Client;
use OCA\MailArchiv\Lizenz\Lizenz;
use OCA\MailArchiv\Lizenz\LizenzDienst;
use OCA\MailArchiv\Lizenz\LizenzFehler;
use OCA\MailArchiv\Lizenz\Paket;
use OCA\MailArchiv\Lizenz\Schluessel as LizenzSchluessel;
use OCA\MailArchiv\Lizenz\Sodium;
use OCA\MailArchiv\Lizenz\Speicher as LizenzSpeicher;
use OCA\MailArchiv\Service\Konfig;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IConfig;

/**
 * Externer Zeitstempel-Anker (Plus „anker“, SCHNITTSTELLE 3.13) für die Tagessiegel des Mail-Archivs, über die
 * gemeinsame Klasse Lizenz\Anker (Standardkette, ohne Kettennamen). Gesendet: Schlüssel, Kennung, Instanz, Adresse,
 * Versionen, Tag, seq, Kopf-Hash – kein Inhalt, keine Personendaten. Höchstens 10 Aufrufe je Tag, einzeln abschaltbar
 * (Seite „Integrität“). Quittungen prüft nur noch der eingebaute Anker-Schlüssel; Testschlüssel gibt es allein im
 * Testmodus des Lizenzpakets (nh_lizenz.test_pubkeys), nicht mehr über eine eigene config.php-Einstellung.
 *
 * Datei-Anker (Zusatzbaustein Dateiarchiv, Kette „dateien“) schickt zusätzlich Anzahl und Bytes und prüft die Quittung
 * mit Beleg (Lizenz\Anker kennt keine Zusatzfelder je Kette).
 *
 * Bis 0.5 baute diese Klasse die Anfrage selbst – mit Feldern, die der Lizenzserver nicht annahm (es kam nie ein Beleg).
 */
class AnkerService {
	public const MAX_TAG = 10;

	public function __construct(
		private Anker $anker,
		private AnkerSchluessel $ankerSchluessel,
		private Konfig $konfig,
		private IAppConfig $appConfig,
		private ITimeFactory $zeit,
		private ?Client $client = null,
		private ?LizenzSpeicher $lizenzSpeicher = null,
		private ?LizenzDienst $lizenzDienst = null,
		private ?Lizenz $lizenz = null,
		private ?IConfig $config = null,
	) {
	}

	public function moeglich(): bool {
		return $this->konfig->ankerAn() && $this->anker->moeglich();
	}

	/** @return string|null Beleg (Umschlag als JSON) oder null (dann versucht es der Siegel-Job bis zu 7 Tage lang erneut) */
	public function verankern(string $tag, int $seq, string $kopfHash): ?string {
		if (!$this->moeglich() || !$this->zaehlen()) {
			return null;
		}
		try {
			$u = $this->anker->verankern('', $tag, $seq, $kopfHash);
		} catch (LizenzFehler $e) {
			$this->appConfig->setValueString(Application::APP_ID, 'anker_fehler', substr($e->grund . ($e->detail !== '' ? ':' . $e->detail : ''), 0, 64), true);
			return null;
		} catch (\InvalidArgumentException) {
			return null;
		}
		$this->appConfig->deleteKey(Application::APP_ID, 'anker_fehler');
		$j = json_encode($u, JSON_UNESCAPED_SLASHES);
		return $j === false ? null : $j;
	}

	/** Letzter Grund, warum ein Anker nicht kam (für die Seite „Integrität“), oder null. */
	public function letzterFehler(): ?string {
		$f = $this->appConfig->getValueString(Application::APP_ID, 'anker_fehler', '', true);
		return $f === '' ? null : $f;
	}

	/**
	 * Zeitanker-Beleg gegen die Kette prüfen: Die extern signierten Werte (Tag, seq, Kopf-Hash) müssen zum heutigen
	 * Stand der Kette passen, die Quittung muss am Tag oder kurz danach ausgestellt sein. Ein Beleg zu einem unbekannten
	 * Anker-Schlüssel lässt sich nicht prüfen und zählt als Abweichung (Prüfung Plus-Server, Befund 2: sonst wäre jeder
	 * Datenmüll mit erfundener kid „passend“; neue Schlüssel kommen mit einem App-Update vor ihrem ersten Einsatz).
	 * Als verankert markiert, aber ohne Beleg: entfernt.
	 */
	public function belegPasst(?string $ankerArt, ?string $beleg, string $tag, int $seq, string $kettenHash): bool {
		if ($beleg === null || $beleg === '') {
			return $ankerArt === null;
		}
		$u = json_decode($beleg, true);
		if (!is_array($u) || !is_string($u['kid'] ?? null)) {
			return false;
		}
		if ($this->ankerSchluessel->fuer($u['kid']) === null) {
			return false;
		}
		return $this->anker->pruefen($u, '', $tag, $seq, $kettenHash) !== null;
	}

	/**
	 * Datei-Anker (Plus-Zusatzbaustein „dateiarchiv“): Kopf der Kette nach neuen Dateien, mit Zahl und Summe der Bytes
	 * des Dateiarchivs. Der Server stellt ihn nur mit dem Zusatzbaustein und innerhalb des gebuchten Kontingents aus
	 * (kette „dateien“, eigene Plätze, höchstens 24 je Tag) und signiert Zahl, Bytes und Kontingent mit.
	 *
	 * @return array{beleg: ?string, grund: ?string, daten: ?array<array-key, mixed>} grund bei Ablehnung: anker_vergeben,
	 *                                                                                kontingent, falsche_app, … oder netz
	 */
	public function verankernDateien(string $tag, int $seq, string $kopfHash, int $dateien, int $bytes): array {
		$leer = ['beleg' => null, 'grund' => 'netz', 'daten' => null];
		$schluessel = $this->lizenzSpeicher?->schluessel();
		if ($this->client === null || $this->lizenzDienst === null || $this->lizenz === null || $schluessel === null
			|| !$this->lizenz->hat('dateiarchiv') || !Sodium::vorhanden()) {
			return ['grund' => 'aus'] + $leer;
		}
		if (!$this->zaehlen('datei_anker_zaehler', self::MAX_TAG_DATEIEN)) {
			return ['grund' => 'anker_limit'] + $leer;
		}
		$instanz = $this->lizenzDienst->aktuelleInstanz();
		$nonce = LizenzDienst::nonce();
		// Gemeinsame Felder der Server-Leistungen (SCHNITTSTELLE 3.13), dazu Kette, Anzahl und Bytes
		$anfrage = $this->lizenzDienst->leistungsFelder($schluessel, $instanz, $nonce)
			+ ['tag' => $tag, 'seq' => $seq, 'kopf_hash' => $kopfHash, 'kette' => 'dateien', 'dateien' => $dateien, 'bytes' => $bytes];
		try {
			$umschlag = $this->client->senden('anker', $anfrage);
		} catch (LizenzFehler) {
			return $leer;
		}
		if (!is_string($umschlag['kid'] ?? null) || !is_string($umschlag['daten'] ?? null) || !is_string($umschlag['signatur'] ?? null)) {
			return $leer;
		}
		if (!str_starts_with($umschlag['kid'], 'anker-')) {
			// Ablehnung: kommt als Lizenz-Antwort (anderer Schlüssel). Nur der Grund wird gelesen, und nur bekannte
			// Werte – er steuert allein den Hinweis auf der Seite, nie eine Entscheidung.
			$d = json_decode((string)base64_decode(strtr($umschlag['daten'], '-_', '+/'), true), true);
			$g = is_array($d) && is_string($d['grund'] ?? null) ? $d['grund'] : 'netz';
			return ['grund' => in_array($g, self::GRUENDE, true) ? $g : 'netz'] + $leer;
		}
		$daten = Beleg::pruefen($umschlag, $this->schluessel());
		// Der Tag darf vom gesendeten abweichen, wenn der Server denselben Stand schon kennt (Wiederholung nach Mitternacht:
		// ursprünglicher Tag und ursprüngliche Zeit); DateiAnker::pruefen verlangt dann, dass Tag und Zeit zusammenpassen.
		if ($daten === null || !is_string($daten['tag'] ?? null) || !self::tagNah($daten['tag'], $tag) || ($daten['seq'] ?? null) !== $seq
			|| ($daten['kopf_hash'] ?? null) !== $kopfHash || ($daten['nonce'] ?? null) !== $nonce || ($daten['instanz'] ?? null) !== $instanz->instanz
			|| ($daten['kette'] ?? null) !== 'dateien' || ($daten['dateien'] ?? null) !== $dateien || ($daten['bytes'] ?? null) !== $bytes
			|| ($daten['v'] ?? null) !== 1 || ($daten['app'] ?? null) !== Application::APP_ID
			|| ($daten['schluessel_fp'] ?? null) !== LizenzSchluessel::fingerabdruck($schluessel)
			|| !is_int($daten['kontingent_gb'] ?? null) || !is_string($daten['zeit'] ?? null)) {
			return $leer;
		}
		// Die Quittungszeit darf nicht in der Zukunft liegen (10 Minuten Spiel). Älter ist erlaubt: Derselbe Platz ein
		// zweites Mal (Wiederholung nach Netzfehler oder nach dem Zurückspielen) liefert die ursprüngliche Zeit.
		$t = strtotime($daten['zeit']);
		if ($t === false || $t > $this->zeit->getTime() + 600) {
			return $leer;
		}
		$j = json_encode(['kid' => $umschlag['kid'], 'daten' => $umschlag['daten'], 'signatur' => $umschlag['signatur']], JSON_UNESCAPED_SLASHES);
		return ['beleg' => $j === false ? null : $j, 'grund' => $j === false ? 'netz' : null, 'daten' => $daten];
	}

	/** Zwei Tage „JJJJ-MM-TT“ höchstens einen Tag auseinander */
	public static function tagNah(string $a, string $b): bool {
		$x = preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $a) === 1 ? strtotime($a . ' 00:00:00 UTC') : false;
		$y = preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/', $b) === 1 ? strtotime($b . ' 00:00:00 UTC') : false;
		return $x !== false && $y !== false && abs($x - $y) <= 86400;
	}

	/** Bekannte Ablehnungsgründe des Anker-Endpunkts (alles andere zählt als „netz“) */
	public const GRUENDE = ['anker_vergeben', 'anker_tag', 'anker_limit', 'kontingent', 'falsche_app', 'abgelaufen', 'gesperrt', 'instanz_belegt',
		'keine_pruefung', 'unbekannt', 'format', 'aus'];
	public const MAX_TAG_DATEIEN = 24;

	/**
	 * Anker-Schlüssel für Datei-Quittungen: eingebaute (AnkerSchluessel::EINGEBAUT) und – nur im Testmodus des
	 * Lizenzpakets – Testschlüssel aus nh_lizenz.test_pubkeys. Quittungen mit Testschlüsseln zeigt das Dateiarchiv als
	 * Abweichung (DateiAnker::belegFehler).
	 *
	 * @return array<string, string> kid → öffentlicher Schlüssel (base64)
	 */
	public function schluessel(): array {
		$aus = AnkerSchluessel::EINGEBAUT;
		if ($this->config === null || !Paket::testmodus()) {
			return $aus;
		}
		$nh = (array)$this->config->getSystemValue('nh_lizenz', []);
		foreach (is_array($nh['test_pubkeys'] ?? null) ? $nh['test_pubkeys'] : [] as $kid => $pub) {
			if (is_string($kid) && is_string($pub) && !isset($aus[$kid]) && $this->ankerSchluessel->fuer($kid) !== null) {
				$aus[$kid] = $pub;
			}
		}
		return $aus;
	}

	private function zaehlen(string $name = 'anker_zaehler', int $max = self::MAX_TAG): bool {
		$heute = gmdate('Y-m-d', $this->zeit->getTime());
		$stand = $this->appConfig->getValueString(Application::APP_ID, $name, '');
		[$tag, $n] = array_pad(explode(':', $stand), 2, '0');
		$n = $tag === $heute ? (int)$n : 0;
		if ($n >= $max) {
			return false;
		}
		$this->appConfig->setValueString(Application::APP_ID, $name, $heute . ':' . ($n + 1));
		return true;
	}
}
