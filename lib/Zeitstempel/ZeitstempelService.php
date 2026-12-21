<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Zeitstempel;

use OCA\MailArchiv\AppInfo\Application;
use OCA\MailArchiv\Db\Zeile;
use OCA\MailArchiv\Lizenz\Lizenz;
use OCA\MailArchiv\Service\Konfig;
use OCA\MailArchiv\Service\ProtokollService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\LocalServerException;
use OCP\IAppConfig;
use OCP\IDBConnection;

/**
 * RFC-3161-Zeitstempel je Tagessiegel (Plus „zeitstempel“, ab 0.9.0).
 *
 * Nach außen geht nur der Kopf-Hash des Siegels (SHA-256, als messageImprint) mit Nonce und certReq, nie Inhalt. Die
 * Antwort wird vor dem Speichern vollständig geprüft (Pruefer) und mit der Wurzel abgelegt, gegen die sie geprüft wurde.
 * Standard ist timestamp.nexthosting.net (elektronischer Zeitstempel, kein qualifizierter nach eIDAS); Admins können
 * eine eigene Stelle mit eigener Wurzel eintragen, z. B. einen qualifizierten Vertrauensdiensteanbieter.
 *
 * Aufrufe: ein Stempel beim Siegeln, fehlende der letzten 7 Tage holt der Siegel-Job höchstens alle 3 Stunden nach;
 * insgesamt höchstens MAX_TAG Anfragen je UTC-Tag (die Stelle hat selbst ein Ratenlimit).
 */
class ZeitstempelService {
	public const MAX_TAG = 8;
	public const NACHHOLEN_ABSTAND = 3 * 3600;
	public const SPIEL = 300;
	public const MAX_WURZEL_BYTES = 20000;

	public function __construct(
		private IDBConnection $db,
		private IAppConfig $appConfig,
		private IClientService $clients,
		private Lizenz $lizenz,
		private Konfig $konfig,
		private ProtokollService $protokoll,
		private ITimeFactory $zeit,
	) {
	}

	// ----- Einstellungen -----

	public function an(): bool {
		return $this->appConfig->getValueBool(Application::APP_ID, 'zeitstempel_an', true);
	}

	/** Eigene Stelle eingetragen (URL und Wurzel)? Sonst gilt die eingebaute. */
	public function eigen(): bool {
		return $this->eigeneUrl() !== '' && $this->eigeneWurzel() !== '';
	}

	public function eigeneUrl(): string {
		return $this->appConfig->getValueString(Application::APP_ID, 'zeitstempel_url', '');
	}

	public function eigeneWurzel(): string {
		return $this->appConfig->getValueString(Application::APP_ID, 'zeitstempel_wurzel', '');
	}

	/** @return array{url: string, wurzel: string, name: string} aktuelle Stelle */
	public function stelle(): array {
		if ($this->eigen()) {
			$url = $this->eigeneUrl();
			return ['url' => $url, 'wurzel' => $this->eigeneWurzel(), 'name' => self::host($url)];
		}
		return ['url' => Wurzel::URL, 'wurzel' => Wurzel::NEXTHOSTING, 'name' => Wurzel::NAME];
	}

	public function moeglich(): bool {
		return $this->an() && $this->lizenz->hat('zeitstempel') && $this->stelle()['wurzel'] !== '';
	}

	/**
	 * Einstellungen setzen (Prüfung von Plus und Admin-Recht macht der Controller).
	 *
	 * @param array<array-key, mixed> $w an (bool), eigen (bool), url (string), wurzel (PEM, leer = unverändert)
	 * @return list<string> Fehlerfelder (leer = gespeichert)
	 */
	public function setzen(array $w, string $akteur): array {
		$fehler = [];
		$an = array_key_exists('an', $w) ? $w['an'] : $this->an();
		$eigen = array_key_exists('eigen', $w) ? $w['eigen'] : $this->eigen();
		if (!is_bool($an)) {
			$fehler[] = 'an';
		}
		if (!is_bool($eigen)) {
			$fehler[] = 'eigen';
		}
		$url = $this->eigeneUrl();
		$wurzel = $this->eigeneWurzel();
		if ($eigen === true) {
			$url = is_string($w['url'] ?? null) ? trim($w['url']) : $url;
			if (!self::urlGueltig($url)) {
				$fehler[] = 'url';
			}
			if (is_string($w['wurzel'] ?? null) && trim($w['wurzel']) !== '') {
				$wurzel = trim($w['wurzel']);
				if (self::wurzelName($wurzel) === null || !self::enthaeltWurzel($wurzel)) {
					$fehler[] = 'wurzel';
				}
			} elseif ($wurzel === '') {
				$fehler[] = 'wurzel';
			}
		}
		if ($fehler !== []) {
			return $fehler;
		}
		$vorher = ['an' => $this->an(), 'stelle' => $this->stelle()['url'], 'wurzel_sha256' => hash('sha256', $this->stelle()['wurzel'])];
		$this->appConfig->setValueBool(Application::APP_ID, 'zeitstempel_an', (bool)$an);
		if ($eigen === true) {
			$this->appConfig->setValueString(Application::APP_ID, 'zeitstempel_url', $url);
			$this->appConfig->setValueString(Application::APP_ID, 'zeitstempel_wurzel', $wurzel);
		} else {
			$this->appConfig->deleteKey(Application::APP_ID, 'zeitstempel_url');
			$this->appConfig->deleteKey(Application::APP_ID, 'zeitstempel_wurzel');
		}
		$nachher = ['an' => $this->an(), 'stelle' => $this->stelle()['url'], 'wurzel_sha256' => hash('sha256', $this->stelle()['wurzel'])];
		if ($vorher !== $nachher) {
			$this->protokoll->schreiben('zeitstempel_einstellung', $akteur, null, $nachher);
			$this->appConfig->deleteKey(Application::APP_ID, 'zeitstempel_fehler');
		}
		return [];
	}

	/** @return array<string, mixed> für die Seite „Integrität“ */
	public function anzeige(): array {
		$wurzel = $this->eigeneWurzel();
		return [
			'plus' => $this->lizenz->hat('zeitstempel'),
			'an' => $this->an(),
			'eigen' => $this->eigen(),
			'url' => $this->eigeneUrl(),
			'wurzel_name' => $wurzel === '' ? null : self::wurzelName($wurzel),
			'standard' => Wurzel::NAME,
			// Wurzel der eingebauten Stelle ist eingetragen (Wurzel::NEXTHOSTING)
			'standard_bereit' => true,
			'stelle' => $this->stelle()['name'],
			'fehler' => $this->letzterFehler(),
		];
	}

	public function letzterFehler(): ?string {
		$f = $this->appConfig->getValueString(Application::APP_ID, 'zeitstempel_fehler', '', true);
		return $f === '' ? null : $f;
	}

	// ----- Stempeln -----

	/**
	 * Stempel für ein Tagessiegel holen, prüfen und speichern. null = nicht möglich oder Fehler (Grund in
	 * letzterFehler(); der Siegel-Job holt ihn nach).
	 */
	public function stempeln(string $tag, int $seq, string $kopf): ?Stempel {
		if (!$this->moeglich() || $seq <= 0) {
			return null;
		}
		if (!$this->zaehlen()) {
			$this->fehler('limit');
			return null;
		}
		$stelle = $this->stelle();
		$nonce = Pruefer::nonce();
		$vorher = $this->zeit->getTime();
		try {
			$tsr = $this->abrufen($stelle['url'], Pruefer::anfrage($kopf, $nonce));
			$s = Pruefer::pruefen($tsr, $kopf, $nonce, [$stelle['wurzel']], $vorher - self::SPIEL, $this->zeit->getTime() + self::SPIEL);
		} catch (ZeitstempelFehler $e) {
			$this->fehler($e->grund);
			return null;
		}
		$d = $this->db->getQueryBuilder();
		$d->delete('ma_zeitstempel')->where($d->expr()->eq('tag', $d->createNamedParameter($tag)))->executeStatement();
		$qb = $this->db->getQueryBuilder();
		$qb->insert('ma_zeitstempel')->values([
			'tag' => $qb->createNamedParameter($tag),
			'seq_bis' => $qb->createNamedParameter($seq, IQueryBuilder::PARAM_INT),
			'kopf_hash' => $qb->createNamedParameter($kopf),
			'stelle' => $qb->createNamedParameter(mb_substr($stelle['url'], 0, 255)),
			'token' => $qb->createNamedParameter(base64_encode($tsr)),
			'wurzel' => $qb->createNamedParameter($stelle['wurzel']),
			'zeit' => $qb->createNamedParameter($s->zeit, IQueryBuilder::PARAM_INT),
			'serien' => $qb->createNamedParameter(substr($s->serien, 0, 64)),
			'aussteller' => $qb->createNamedParameter(mb_substr($s->aussteller, 0, 128)),
			'abgerufen' => $qb->createNamedParameter($this->zeit->getTime(), IQueryBuilder::PARAM_INT),
		])->executeStatement();
		$this->protokoll->schreiben('zeitstempel', 'system', null, ['tag' => $tag, 'seq_bis' => $seq, 'kopf_hash' => $kopf,
			'stelle' => $stelle['name'], 'zeit' => gmdate('Y-m-d\TH:i:s\Z', $s->zeit), 'serien' => $s->serien,
			'policy' => $s->policy, 'tsr_sha256' => hash('sha256', $tsr)]);
		$this->appConfig->deleteKey(Application::APP_ID, 'zeitstempel_fehler');
		return $s;
	}

	/**
	 * Tagessiegel der letzten 7 Tage ohne Zeitstempel nachholen, höchstens alle 3 Stunden; bricht beim ersten Fehler ab.
	 *
	 * @return int Zahl nachgeholter Stempel
	 * @psalm-suppress PossiblyUnusedReturnValue
	 */
	public function nachholen(): int {
		if (!$this->moeglich()) {
			return 0;
		}
		$jetzt = $this->zeit->getTime();
		$zuletzt = $this->appConfig->getValueInt(Application::APP_ID, 'zeitstempel_nachgeholt', 0);
		if ($jetzt - $zuletzt < self::NACHHOLEN_ABSTAND && $jetzt >= $zuletzt) {
			return 0;
		}
		$this->appConfig->setValueInt(Application::APP_ID, 'zeitstempel_nachgeholt', $jetzt);
		$ab = gmdate('Y-m-d', $jetzt - 7 * 86400);
		$sub = $this->db->getQueryBuilder();
		$sub->select('z.tag', 'z.kopf_hash')->from('ma_zeitstempel', 'z')->where($sub->expr()->gte('z.tag', $sub->createNamedParameter($ab)));
		// Fehlend heißt: kein Stempel zum jetzigen Siegel (nach „Jetzt siegeln“ kann noch der des früheren da sein)
		$schon = array_map(static fn (array $z): string => Zeile::str($z, 'tag') . ':' . Zeile::str($z, 'kopf_hash'), Zeile::alle($sub->executeQuery()));
		$qb = $this->db->getQueryBuilder();
		$qb->select('tag', 'seq_bis', 'kopf_hash')->from('ma_siegel')
			->where($qb->expr()->gte('tag', $qb->createNamedParameter($ab)))
			->andWhere($qb->expr()->gt('seq_bis', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->orderBy('tag', 'ASC')->setMaxResults(14);
		$n = 0;
		foreach (Zeile::alle($qb->executeQuery()) as $s) {
			if (in_array(Zeile::str($s, 'tag') . ':' . Zeile::str($s, 'kopf_hash'), $schon, true)) {
				continue;
			}
			if ($this->stempeln(Zeile::str($s, 'tag'), Zeile::int($s, 'seq_bis'), Zeile::str($s, 'kopf_hash')) === null) {
				break;
			}
			$n++;
		}
		return $n;
	}

	// ----- Anzeige, Prüfung, Export -----

	/** @return array<string, array{zeit: int, serien: string, stelle: string, aussteller: string, kopf: string}> Tag → Stempel */
	public function liste(int $limit = 60): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('tag', 'zeit', 'serien', 'stelle', 'aussteller', 'kopf_hash')->from('ma_zeitstempel')->orderBy('tag', 'DESC')->setMaxResults($limit);
		$aus = [];
		foreach (Zeile::alle($qb->executeQuery()) as $z) {
			$aus[Zeile::str($z, 'tag')] = ['zeit' => Zeile::int($z, 'zeit'), 'serien' => Zeile::str($z, 'serien'),
				'stelle' => self::host(Zeile::str($z, 'stelle')), 'aussteller' => Zeile::str($z, 'aussteller'), 'kopf' => Zeile::str($z, 'kopf_hash')];
		}
		return $aus;
	}

	/**
	 * Alle gespeicherten Stempel erneut prüfen: Signatur, Kette zur gespeicherten Wurzel, Hash = Kopf-Hash des Siegels
	 * dieses Tages. Für die eingebaute Stelle muss die gespeicherte Wurzel die eingebaute sein (sonst könnte, wer die
	 * Datenbank ändert, Token und Wurzel gemeinsam fälschen). Dasselbe gilt für eine eigene Stelle: Jede Zeile muss zu
	 * ihrem signierten Protokolleintrag „zeitstempel“ passen, und zu jedem Eintrag muss die Zeile noch da sein (ein
	 * gelöschter Stempel fiele sonst nicht auf). Der Stempel darf auch zu einem früheren Siegel desselben Tages gehören
	 * („Jetzt siegeln“, neuer Stempel kam nicht): dann zählt der Kopf-Hash aus dem signierten Eintrag.
	 *
	 * @param array<string, string> $siegelKopf Tag → Kopf-Hash des Siegels
	 * @return list<string> abweichende Tage
	 */
	public function pruefen(array $siegelKopf): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('tag', 'kopf_hash', 'stelle', 'token', 'wurzel', 'zeit', 'serien')->from('ma_zeitstempel')->orderBy('tag', 'DESC')->setMaxResults(4000);
		$abw = [];
		// Jüngster signierter Eintrag je Tag
		$eintraege = [];
		foreach ($this->protokoll->letzteEchte('zeitstempel', 4000) as $e) {
			$t = $e['daten']['tag'] ?? null;
			if (is_string($t)) {
				$eintraege[$t] ??= $e['daten'];
			}
		}
		foreach (Zeile::alle($qb->executeQuery()) as $z) {
			$tag = Zeile::str($z, 'tag');
			$eintrag = $eintraege[$tag] ?? [];
			unset($eintraege[$tag]);
			$kopf = isset($siegelKopf[$tag]) ? ($eintrag['kopf_hash'] ?? null) : null;
			$tsrSha = $eintrag['tsr_sha256'] ?? null;
			$tsr = base64_decode(Zeile::str($z, 'token'), true);
			$wurzel = Zeile::str($z, 'wurzel');
			if (Zeile::str($z, 'stelle') === Wurzel::URL && trim($wurzel) !== trim(Wurzel::NEXTHOSTING)) {
				$abw[] = $tag;
				continue;
			}
			try {
				if (!is_string($kopf) || $tsr === false || !hash_equals($kopf, Zeile::str($z, 'kopf_hash'))) {
					throw new ZeitstempelFehler('hash');
				}
				if (!is_string($tsrSha) || !hash_equals($tsrSha, hash('sha256', $tsr))) {
					throw new ZeitstempelFehler('signatur', 'protokoll');
				}
				$s = Pruefer::pruefen($tsr, $kopf, null, [$wurzel], zurZeit: true);
				if ($s->zeit !== Zeile::int($z, 'zeit') || $s->serien !== Zeile::str($z, 'serien')) {
					throw new ZeitstempelFehler('zeit');
				}
			} catch (ZeitstempelFehler) {
				$abw[] = $tag;
			}
		}
		// Eintrag da, Zeile weg: Stempel gelöscht
		foreach (array_keys($eintraege) as $tag) {
			if (isset($siegelKopf[$tag])) {
				$abw[] = $tag;
			}
		}
		return $abw;
	}

	/**
	 * Dateien für Export und Prüfpaket: je Tag .tsr (DER) und Kopf-Hash, die Wurzeln und eine Anleitung.
	 *
	 * @return array<string, string> Pfad im ZIP → Inhalt (leer, wenn es keine Stempel gibt)
	 */
	public function exportDateien(int $limit = 4000): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('tag', 'seq_bis', 'kopf_hash', 'stelle', 'token', 'wurzel', 'zeit', 'serien')->from('ma_zeitstempel')->orderBy('tag', 'ASC')->setMaxResults($limit);
		$aus = [];
		$wurzeln = [];
		$liste = "tag;seq_bis;kopf_hash;stelle;zeit_utc;seriennummer;tsr;wurzel\r\n";
		foreach (Zeile::alle($qb->executeQuery()) as $z) {
			$tag = Zeile::str($z, 'tag');
			if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $tag) !== 1) {
				continue;
			}
			$tsr = base64_decode(Zeile::str($z, 'token'), true);
			if ($tsr === false) {
				continue;
			}
			$w = Zeile::str($z, 'wurzel');
			$wName = 'zeitstempel/wurzel-' . substr(hash('sha256', trim($w)), 0, 12) . '.pem';
			$wurzeln[$wName] = trim($w) . "\n";
			$aus['zeitstempel/' . $tag . '.tsr'] = $tsr;
			$aus['zeitstempel/' . $tag . '.kopf'] = Zeile::str($z, 'kopf_hash') . "\n";
			$liste .= implode(';', [$tag, (string)Zeile::int($z, 'seq_bis'), Zeile::str($z, 'kopf_hash'), self::host(Zeile::str($z, 'stelle')),
				gmdate('Y-m-d H:i:s', Zeile::int($z, 'zeit')), Zeile::str($z, 'serien'), $tag . '.tsr', basename($wName)]) . "\r\n";
		}
		if ($aus === []) {
			return [];
		}
		return $aus + $wurzeln + ['zeitstempel/zeitstempel.csv' => $liste, 'zeitstempel/LIESMICH.txt' => self::liesmich()];
	}

	public static function liesmich(): string {
		return "RFC-3161-Zeitstempel der Tagessiegel / RFC 3161 timestamps of the daily seals\n"
			. "==============================================================================\n\n"
			. "<tag>.tsr        Antwort der Zeitstempelstelle (TimeStampResp, DER), unverändert gespeichert\n"
			. "<tag>.kopf       Kopf-Hash der Protokollkette an diesem Tag (SHA-256, hex) = gestempelter Wert\n"
			. "wurzel-*.pem     Wurzelzertifikat der Stelle, gegen das die App geprüft hat\n"
			. "zeitstempel.csv  Übersicht: Tag, letzter Protokolleintrag, Kopf-Hash, Stelle, Zeit (UTC), Seriennummer\n\n"
			. "Unabhängig prüfen (OpenSSL, ohne diese App):\n\n"
			. "  openssl ts -verify -digest $(cat 2026-12-21.kopf) -in 2026-12-21.tsr -CAfile wurzel-XXXXXXXXXXXX.pem\n\n"
			. "Ergebnis „Verification: OK“ heißt: Die Stelle hat bestätigt, dass dieser Kopf-Hash zur angegebenen Zeit\n"
			. "existierte. Zeit und Seriennummer zeigt:  openssl ts -reply -in 2026-12-21.tsr -text\n"
			. "Der Kopf-Hash ist der Hash des letzten Protokolleintrags dieses Tages (siehe protokoll.csv bzw. pruefbericht.txt);\n"
			. "jede spätere Änderung an der Kette bis dahin ergäbe einen anderen Kopf-Hash.\n\n"
			. "timestamp.nexthosting.net stellt elektronische Zeitstempel aus, keine qualifizierten Zeitstempel nach eIDAS.\n"
			. "Wer qualifizierte Zeitstempel braucht, trägt in der App eine eigene Zeitstempelstelle ein.\n\n"
			. "Verify independently: openssl ts -verify -digest <hash from .kopf> -in <day>.tsr -CAfile <wurzel-*.pem>\n"
			. "timestamp.nexthosting.net issues electronic timestamps, not qualified timestamps under eIDAS.\n";
	}

	// ----- intern -----

	/** @throws ZeitstempelFehler */
	private function abrufen(string $url, string $anfrage): string {
		$optionen = [
			'body' => $anfrage,
			'headers' => ['Content-Type' => 'application/timestamp-query', 'Accept' => 'application/timestamp-reply'],
			'timeout' => 20,
			'connect_timeout' => 10,
			'allow_redirects' => false,
			'http_errors' => false,
			'stream' => true,
			// Beim Laden abbrechen: Nextcloud legt sonst erst die ganze Antwort in eine Temp-Datei (ohne angekündigte Länge
			// greift das ab curl 8.4, davor begrenzt nur die Zeit)
			'curl' => [CURLOPT_MAXFILESIZE => Pruefer::MAX_GROESSE],
		];
		if ($this->konfig->lokaleServerErlaubt()) {
			$optionen['nextcloud'] = ['allow_local_address' => true];
		}
		try {
			$antwort = $this->clients->newClient()->post($url, $optionen);
			$status = $antwort->getStatusCode();
			$koerper = $antwort->getBody();
			$text = '';
			if (is_string($koerper)) {
				$text = $koerper;
			} elseif (is_resource($koerper)) {
				while (!feof($koerper) && strlen($text) <= Pruefer::MAX_GROESSE) {
					$teil = fread($koerper, 16384);
					if ($teil === false) {
						break;
					}
					$text .= $teil;
				}
			}
		} catch (LocalServerException) {
			throw new ZeitstempelFehler('lokal');
		} catch (\Throwable $e) {
			throw new ZeitstempelFehler('netz', substr(get_class($e), 0, 80));
		}
		if ($status !== 200) {
			throw new ZeitstempelFehler('http', (string)$status);
		}
		if (strlen($text) > Pruefer::MAX_GROESSE) {
			throw new ZeitstempelFehler('groesse');
		}
		return $text;
	}

	private function fehler(string $grund): void {
		$this->appConfig->setValueString(Application::APP_ID, 'zeitstempel_fehler', substr($grund, 0, 32), true);
	}

	private function zaehlen(): bool {
		$heute = gmdate('Y-m-d', $this->zeit->getTime());
		[$tag, $n] = array_pad(explode(':', $this->appConfig->getValueString(Application::APP_ID, 'zeitstempel_zaehler', '')), 2, '0');
		$n = $tag === $heute ? (int)$n : 0;
		if ($n >= self::MAX_TAG) {
			return false;
		}
		$this->appConfig->setValueString(Application::APP_ID, 'zeitstempel_zaehler', $heute . ':' . ($n + 1));
		return true;
	}

	public static function urlGueltig(string $url): bool {
		if (strlen($url) > 255 || preg_match('#^https?://[^\s/?\#@]+(?::\d{1,5})?(?:/[^\s\#]*)?$#', $url) !== 1) {
			return false;
		}
		$t = parse_url($url);
		return is_array($t) && isset($t['host']) && !isset($t['user']) && !isset($t['pass']);
	}

	/** Name (CN) des ersten Zertifikats einer PEM-Eingabe, oder null, wenn sie keine gültigen Zertifikate enthält */
	public static function wurzelName(string $pem): ?string {
		if (strlen($pem) > self::MAX_WURZEL_BYTES || preg_match_all('/-----BEGIN CERTIFICATE-----.+?-----END CERTIFICATE-----/s', $pem, $m) < 1 || count($m[0]) > 5) {
			return null;
		}
		$name = null;
		foreach ($m[0] as $zert) {
			$x = @openssl_x509_parse($zert);
			if (!is_array($x)) {
				return null;
			}
			$name ??= is_string($x['subject']['CN'] ?? null) ? $x['subject']['CN'] : (is_string($x['name'] ?? null) ? $x['name'] : '');
		}
		return $name === null ? null : mb_substr($name, 0, 120);
	}

	/**
	 * Ist eine echte Wurzel dabei (selbst unterschriebene Zertifizierungsstelle)? Oft landet versehentlich das Zertifikat
	 * des Dienstes selbst in der Maske; damit schlüge jeder Stempel erst nachts beim Siegeln fehl.
	 */
	public static function enthaeltWurzel(string $pem): bool {
		preg_match_all('/-----BEGIN CERTIFICATE-----.+?-----END CERTIFICATE-----/s', $pem, $m);
		$ok = false;
		foreach ($m[0] as $zert) {
			$x = @openssl_x509_parse($zert);
			$ok = $ok || (is_array($x) && str_contains((string)($x['extensions']['basicConstraints'] ?? ''), 'CA:TRUE') && @openssl_x509_verify($zert, $zert) === 1);
		}
		while (openssl_error_string() !== false) {
		}
		return $ok;
	}

	public static function host(string $url): string {
		$h = parse_url($url, PHP_URL_HOST);
		return is_string($h) ? $h : $url;
	}
}
