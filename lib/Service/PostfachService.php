<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Service;

use OCA\MailArchiv\Abholung\ImapLeser;
use OCA\MailArchiv\Abholung\Serveradresse;
use OCA\MailArchiv\Db\Zeile;
use OCA\MailArchiv\Lizenz\Lizenz;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Postfächer anlegen, ändern, Zustände, Kontingent und Leihsperre.
 * Kontingent (serverseitig): ohne Plus „postfaecher“ genau 1 abgeholtes Postfach, mit Plus so viele wie die signierte
 * Lizenz in „plaetze“ nennt (0 = unbegrenzt). Gezählt werden nicht stillgelegte IMAP-Postfächer und beim Journal jede
 * zugeordnete Person (mindestens 1). Stillgelegte und Import-Postfächer zählen nicht.
 */
class PostfachService {
	public const ARTEN = ['imap', 'journal', 'import'];
	public const AUTH = ['passwort', 'ms_app', 'ms_nutzer', 'google_dienst', 'google_nutzer'];
	public const ZUSTAENDE = ['aktiv', 'pausiert', 'pausiert_lizenz', 'stillgelegt', 'fehler'];
	public const SPERRE_SEK = 900;
	/** Fehlercodes der Abholung, die fehlende Zugangsdaten bedeuten */
	public const ZUGANG_FEHLER = ['kein_passwort', 'anmeldung_noetig', 'zugang_fehlt'];
	/**
	 * Anmeldearten, die Plus „konto_anmeldung“ brauchen: Einzelanmeldung bei Google oder Microsoft und der
	 * Microsoft-App-Zugang. Das Google-Dienstkonto hat sein eigenes Merkmal („google_dienstkonto“), das Passwort ist frei.
	 */
	public const KONTO_ANMELDUNG = ['ms_app', 'ms_nutzer', 'google_nutzer'];
	/** Einzelanmeldungen: das Token kommt aus einer Anmeldung im Browser; läuft es ab, muss jemand neu anmelden. */
	public const EINZELANMELDUNG = ['ms_nutzer', 'google_nutzer'];

	public function __construct(
		private IDBConnection $db,
		private Lizenz $lizenz,
		private GeheimnisService $geheimnis,
		private ProtokollService $protokoll,
		private ZugriffService $zugriff,
		private Konfig $konfig,
		private ITimeFactory $zeit,
	) {
	}

	/** @return array<string, mixed>|null */
	public function roh(int $id): ?array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ma_postfach')->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		return Zeile::eine($qb->executeQuery());
	}

	/** Anzahl aller angebundenen Postfächer (für das Leerbild der Verwalter, ohne Namen oder Adressen) */
	public function anzahl(): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id', 'anzahl'))->from('ma_postfach');
		$z = Zeile::eine($qb->executeQuery());
		return $z === null ? 0 : Zeile::int($z, 'anzahl');
	}

	/** @return list<array<string, mixed>> */
	public function alleRoh(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ma_postfach')->orderBy('id');
		return Zeile::alle($qb->executeQuery());
	}

	/**
	 * Darstellung für die Verwaltung – nie mit Geheimnis, nur „gesetzt“.
	 *
	 * @param array<string, mixed> $z
	 * @return array<string, mixed>
	 */
	public function fuerVerwaltung(array $z): array {
		$id = Zeile::int($z, 'id');
		return [
			'id' => $id,
			'name' => Zeile::str($z, 'name'),
			'adresse' => Zeile::str($z, 'adresse'),
			'art' => Zeile::str($z, 'art'),
			'host' => Zeile::str($z, 'host'),
			'port' => Zeile::intOderNull($z, 'port'),
			'sicherheit' => Zeile::str($z, 'sicherheit'),
			'benutzer' => Zeile::str($z, 'benutzer'),
			'auth_art' => Zeile::str($z, 'auth_art'),
			'geheimnis_gesetzt' => Zeile::str($z, 'geheimnis') !== '',
			'zugang_fehlt' => $this->zugangFehlt($z),
			'oauth_id' => Zeile::intOderNull($z, 'oauth_id'),
			'zustand' => Zeile::str($z, 'zustand'),
			'fehler_text' => Zeile::strOderNull($z, 'fehler_text'),
			'fehler_seit' => Zeile::intOderNull($z, 'fehler_seit'),
			'takt_min' => Zeile::int($z, 'takt_min'),
			'letzter_lauf' => Zeile::intOderNull($z, 'letzter_lauf'),
			'letzter_erfolg' => Zeile::intOderNull($z, 'letzter_erfolg'),
			'naechster_lauf' => Zeile::int($z, 'naechster_lauf'),
			'oauth_bestand' => Zeile::int($z, 'oauth_bestand') === 1,
			// Ohne Plus pausiert (Anmeldung mit Google oder Microsoft) bzw. Anmeldung abgelaufen oder widerrufen
			'plus_pause' => $this->anmeldungErlaubt($z) ? null : 'konto_anmeldung',
			'neu_anmelden' => self::neuAnmeldenIn($z),
			'ordner_aus' => ZugriffService::strListe(Zeile::json($z, 'ordner_aus')),
			'klasse_id' => Zeile::intOderNull($z, 'klasse_id'),
			'server_loeschen_tage' => Zeile::intOderNull($z, 'server_loeschen_tage'),
			'mails' => Zeile::int($z, 'mails'),
			'bytes' => Zeile::int($z, 'bytes'),
			'uebersprungen' => Zeile::int($z, 'uebersprungen'),
			'heute' => Zeile::str($z, 'tag') === $this->heute() ? Zeile::int($z, 'tag_zahl') : 0,
			'zugriffe' => $this->zugriff->zugriffe($id),
		];
	}

	/**
	 * Fehlen die Zugangsdaten, ohne die das Postfach nicht abgeholt werden kann (Passwort, Anmeldung beim Anbieter,
	 * Client-Geheimnis der App-Verbindung, Dienstkonto-Schlüssel)? Das ist nach `occ mailarchiv:zugangsdaten-entfernen`
	 * so (Sicherheit-6 Nr. 126); die Verwaltung zeigt es deutlich an.
	 *
	 * @param array<string, mixed> $z Zeile aus ma_postfach
	 */
	public function zugangFehlt(array $z): bool {
		$oauthId = Zeile::intOderNull($z, 'oauth_id');
		$v = null;
		if ($oauthId !== null) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('client_geheimnis', 'dienstkonto')->from('ma_oauth')
				->where($qb->expr()->eq('id', $qb->createNamedParameter($oauthId, IQueryBuilder::PARAM_INT)));
			$v = Zeile::eine($qb->executeQuery());
		}
		return self::zugangFehltIn($z, $v);
	}

	/**
	 * Rein (für den Test): siehe zugangFehlt(). Import-Postfächer brauchen keine Zugangsdaten. Gezählt wird nur, was
	 * sicher nötig ist: Bei den Einzelanmeldungen (ms_nutzer, google_nutzer) das Token aus der Anmeldung, bei App-Zugang
	 * und Dienstkonto das Geheimnis der Verbindung.
	 *
	 * @param array<string, mixed> $p Zeile aus ma_postfach
	 * @param array<string, mixed>|null $v Zeile aus ma_oauth (client_geheimnis, dienstkonto) oder null
	 */
	public static function zugangFehltIn(array $p, ?array $v): bool {
		if (Zeile::str($p, 'art') === 'import') {
			return false;
		}
		$leer = static fn (?array $zeile, string $k): bool => $zeile === null || Zeile::str($zeile, $k) === '';
		return match (Zeile::str($p, 'auth_art')) {
			'passwort', 'ms_nutzer', 'google_nutzer' => $leer($p, 'geheimnis'),
			'ms_app' => $leer($v, 'client_geheimnis'),
			'google_dienst' => $leer($v, 'dienstkonto'),
			default => false,
		};
	}

	/**
	 * Darf dieses Postfach mit seiner Anmeldeart abgeholt werden und sich beim Anbieter anmelden? Passwort, Dienstkonto
	 * und Import immer; Google- und Microsoft-Anmeldung nur mit Plus „konto_anmeldung“ oder mit Bestandsschutz.
	 *
	 * @param array<string, mixed> $z Zeile aus ma_postfach
	 */
	public function anmeldungErlaubt(array $z): bool {
		return self::anmeldungErlaubtIn($z, $this->lizenz->hat('konto_anmeldung'));
	}

	/**
	 * Rein (für den Test): siehe anmeldungErlaubt().
	 *
	 * @param array<string, mixed> $z Zeile aus ma_postfach
	 */
	public static function anmeldungErlaubtIn(array $z, bool $plus): bool {
		if (Zeile::str($z, 'art') === 'import' || !in_array(Zeile::str($z, 'auth_art'), self::KONTO_ANMELDUNG, true)) {
			return true;
		}
		return $plus || Zeile::int($z, 'oauth_bestand') === 1;
	}

	/**
	 * Muss jemand sich beim Anbieter neu anmelden? Einzelanmeldung ohne Token, oder der Anbieter hat das Token
	 * abgelehnt (abgelaufen, widerrufen, Passwort geändert).
	 *
	 * @param array<string, mixed> $z Zeile aus ma_postfach
	 */
	public static function neuAnmeldenIn(array $z): bool {
		if (Zeile::str($z, 'art') === 'import' || !in_array(Zeile::str($z, 'auth_art'), self::EINZELANMELDUNG, true)) {
			return false;
		}
		return Zeile::str($z, 'geheimnis') === '' || str_starts_with(Zeile::str($z, 'fehler_text'), 'anmeldung_noetig');
	}

	/** @return array{genutzt: int, erlaubt: ?int, plus: bool} erlaubt null = unbegrenzt */
	public function kontingent(): array {
		$plus = $this->lizenz->hat('postfaecher');
		$erlaubt = 1;
		if ($plus) {
			$p = $this->lizenz->plaetze();
			// 0 = unbegrenzt; fehlt die Zahl trotz Plus, gilt vorsichtshalber 1 (nie unbegrenzt aus Versehen)
			$erlaubt = $p === 0 ? null : ($p ?? 1);
		}
		return ['genutzt' => $this->genutzt(), 'erlaubt' => $erlaubt, 'plus' => $plus];
	}

	/**
	 * Ein stillgelegtes Postfach belegt seinen Platz noch SPERRFRIST Sekunden. Sonst ließen sich mit einem Platz viele
	 * Postfächer archivieren, indem man sie abwechselnd stilllegt und wieder aufnimmt (beim Wiederaufnehmen holt die App
	 * alles Verpasste nach).
	 */
	public const SPERRFRIST = 30 * 86400;

	/** @param array<string, mixed> $z */
	private function belegtPlatz(array $z): bool {
		if (Zeile::str($z, 'zustand') !== 'stillgelegt') {
			return true;
		}
		$seit = Zeile::intOderNull($z, 'stillgelegt_am');
		return $seit !== null && $seit > $this->zeit->getTime() - self::SPERRFRIST;
	}

	public function genutzt(): int {
		$imap = 0;
		$journal = 0;
		$kontoPlus = $this->lizenz->hat('konto_anmeldung');
		foreach ($this->alleRoh() as $z) {
			// Ohne Plus pausierte Google-/Microsoft-Postfächer belegen keinen Platz: das eine freie Postfach per Passwort
			// bleibt möglich. Mit Plus zählen sie wieder.
			if (!$this->belegtPlatz($z) || !self::anmeldungErlaubtIn($z, $kontoPlus)) {
				continue;
			}
			$art = Zeile::str($z, 'art');
			if ($art === 'imap') {
				$imap++;
			} elseif ($art === 'journal') {
				$journal++;
			}
		}
		if ($journal > 0) {
			$journal = max($journal, $this->kennungPersonen());
		}
		return $imap + $journal;
	}

	/** Passt ein weiterer Platz (bzw. $mehr weitere) ins Kontingent? */
	public function platzFrei(int $mehr = 1): bool {
		$k = $this->kontingent();
		return $k['erlaubt'] === null || $k['erlaubt'] >= $k['genutzt'] + $mehr;
	}

	/**
	 * @param array<array-key, mixed> $d
	 * @return int neue ID
	 * @throws PlusNoetig|\InvalidArgumentException
	 */
	public function anlegen(array $d, string $akteur): int {
		$art = is_string($d['art'] ?? null) ? $d['art'] : 'imap';
		if (!in_array($art, self::ARTEN, true)) {
			throw new \InvalidArgumentException('art');
		}
		if ($art === 'journal' && !$this->lizenz->hat('journal')) {
			throw new PlusNoetig('journal');
		}
		if ($art === 'import' && !$this->lizenz->hat('postfaecher')) {
			throw new PlusNoetig('postfaecher');
		}
		if ($art !== 'import' && !$this->platzFrei()) {
			throw new PlusNoetig('postfaecher');
		}
		$werte = $this->pruefen($d, $art, null);
		$qb = $this->db->getQueryBuilder();
		$qb->insert('ma_postfach');
		foreach ($werte as $k => $v) {
			$qb->setValue($k, $qb->createNamedParameter($v, is_int($v) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR));
		}
		$qb->setValue('art', $qb->createNamedParameter($art));
		$qb->setValue('zustand', $qb->createNamedParameter('aktiv'));
		$qb->setValue('erstellt', $qb->createNamedParameter($this->zeit->getTime(), IQueryBuilder::PARAM_INT));
		$qb->setValue('naechster_lauf', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT));
		$qb->executeStatement();
		$id = $qb->getLastInsertId();
		$this->protokoll->schreiben('postfach_angelegt', $akteur, null, ['postfach' => $id, 'art' => $art, 'auth' => $werte['auth_art'] ?? '']);
		return $id;
	}

	/** @param array<array-key, mixed> $d */
	public function aendern(int $id, array $d, string $akteur): void {
		$alt = $this->roh($id) ?? throw new \InvalidArgumentException('unbekannt');
		$art = Zeile::str($alt, 'art');
		$werte = $this->pruefen($d, $art, $alt);
		// Ein Postfach mit archivierten Mails bleibt dieses Postfach: ein anderes Konto braucht einen eigenen Platz
		// (sonst ließe sich ein Platz nacheinander für beliebig viele Postfächer nutzen). Port, Verfahren und Passwort darf
		// man ändern; ein anderer Server mit gleichem Benutzernamen ist ein anderes Konto (Sicherheit-3, Rest von Nr. 51).
		if ($art !== 'import' && Zeile::int($alt, 'mails') > 0 && ((isset($werte['benutzer']) && strtolower((string)$werte['benutzer']) !== strtolower(Zeile::str($alt, 'benutzer')))
			|| (isset($werte['host']) && strtolower((string)$werte['host']) !== strtolower(Zeile::str($alt, 'host')))
			|| (array_key_exists('adresse', $werte) && $werte['adresse'] !== Zeile::strOderNull($alt, 'adresse')))) {
			throw new \InvalidArgumentException('identitaet');
		}
		if (isset($werte['klasse_id']) && $werte['klasse_id'] !== Zeile::intOderNull($alt, 'klasse_id') && !$this->lizenz->hat('fristen')) {
			throw new PlusNoetig('fristen');
		}
		$qb = $this->db->getQueryBuilder();
		$qb->update('ma_postfach');
		foreach ($werte as $k => $v) {
			$qb->set($k, $qb->createNamedParameter($v, is_int($v) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR));
		}
		// Nach geänderten Zugangsdaten: Fehler zurücksetzen und bald neu versuchen
		$qb->set('fehler_zahl', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT));
		$qb->set('fehler_text', $qb->createNamedParameter(null));
		$qb->set('fehler_seit', $qb->createNamedParameter(null));
		$qb->set('naechster_lauf', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT));
		if (Zeile::str($alt, 'zustand') === 'fehler') {
			$qb->set('zustand', $qb->createNamedParameter('aktiv'));
		}
		$qb->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
		$geaendert = array_keys($werte);
		$this->protokoll->schreiben('postfach_geaendert', $akteur, null, ['postfach' => $id, 'felder' => array_values(array_filter($geaendert, fn (string $k): bool => $k !== 'geheimnis'))]
			+ (in_array('geheimnis', $geaendert, true) ? ['zugang_neu' => true] : []));
	}

	/**
	 * Eingaben prüfen und in Spalten übersetzen. Geheimnisse werden nur gesetzt, wenn neu übergeben.
	 *
	 * @param array<array-key, mixed> $d
	 * @param array<string, mixed>|null $alt
	 * @return array<string, string|int|null>
	 */
	private function pruefen(array $d, string $art, ?array $alt): array {
		$w = [];
		$name = is_string($d['name'] ?? null) ? trim($d['name']) : ($alt === null ? '' : Zeile::str($alt, 'name'));
		if ($name === '' || mb_strlen($name) > 128) {
			throw new \InvalidArgumentException('name');
		}
		$w['name'] = $name;
		if (array_key_exists('adresse', $d) || $alt === null) {
			$adresse = is_string($d['adresse'] ?? null) ? strtolower(trim($d['adresse'])) : '';
			if ($adresse !== '' && filter_var($adresse, FILTER_VALIDATE_EMAIL) === false) {
				throw new \InvalidArgumentException('adresse');
			}
			$w['adresse'] = $adresse === '' ? null : $adresse;
		}
		if ($art !== 'import') {
			$host = is_string($d['host'] ?? null) ? strtolower(trim($d['host'])) : ($alt === null ? '' : Zeile::str($alt, 'host'));
			if ($host === '' || strlen($host) > 253 || preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$|^\[[0-9a-f:]+\]$/', $host) !== 1) {
				throw new \InvalidArgumentException('host');
			}
			// Früher Hinweis beim Speichern; die eigentliche Sperre (mit DNS-Auflösung) greift bei jeder Verbindung
			$literal = trim($host, '[]');
			if (!$this->konfig->lokaleServerErlaubt() && ($host === 'localhost' || str_ends_with($host, '.localhost')
				|| (filter_var($literal, FILTER_VALIDATE_IP) !== false && Serveradresse::gesperrt($literal)))) {
				throw new \InvalidArgumentException('lokal');
			}
			$port = isset($d['port']) && is_numeric($d['port']) ? (int)$d['port'] : ($alt === null ? 993 : Zeile::int($alt, 'port'));
			if (!in_array($port, $this->konfig->erlaubtePorts(), true)) {
				throw new \InvalidArgumentException('port');
			}
			$sicherheit = is_string($d['sicherheit'] ?? null) ? $d['sicherheit'] : ($alt === null ? 'ssl' : Zeile::str($alt, 'sicherheit'));
			if (!in_array($sicherheit, ['ssl', 'starttls'], true)) {
				throw new \InvalidArgumentException('sicherheit');
			}
			$auth = is_string($d['auth_art'] ?? null) ? $d['auth_art'] : ($alt === null ? 'passwort' : Zeile::str($alt, 'auth_art'));
			if (!in_array($auth, self::AUTH, true)) {
				throw new \InvalidArgumentException('auth_art');
			}
			if ($auth === 'google_dienst' && !$this->lizenz->hat('google_dienstkonto') && ($alt === null || Zeile::str($alt, 'auth_art') !== 'google_dienst')) {
				throw new PlusNoetig('google_dienstkonto');
			}
			// Neu mit Google oder Microsoft anmelden braucht Plus. Ein Postfach, das seine Anmeldeart behält, darf man
			// weiter bearbeiten; ohne Plus und ohne Bestandsschutz bleibt dann die Abholung pausiert (kontingentDurchsetzen).
			$authNeu = $alt === null || $auth !== Zeile::str($alt, 'auth_art');
			if ($authNeu && in_array($auth, self::KONTO_ANMELDUNG, true) && !$this->lizenz->hat('konto_anmeldung')) {
				throw new PlusNoetig('konto_anmeldung');
			}
			if ($alt !== null && $authNeu) {
				// Bestandsschutz gilt nur für die Anmeldeart, mit der das Postfach vor 0.8.0 lief
				$w['oauth_bestand'] = 0;
			}
			$benutzer = is_string($d['benutzer'] ?? null) ? trim($d['benutzer']) : ($alt === null ? '' : Zeile::str($alt, 'benutzer'));
			if ($benutzer === '' || mb_strlen($benutzer) > 255) {
				throw new \InvalidArgumentException('benutzer');
			}
			// OAuth: Server fest vorgegeben, das Token geht nie an einen anderen Server
			$festerHost = $this->konfig->oauthHost($auth);
			if ($festerHost !== null) {
				$host = $festerHost;
				$port = 993;
				$sicherheit = 'ssl';
			}
			$w += ['host' => $host, 'port' => $port, 'sicherheit' => $sicherheit, 'auth_art' => $auth, 'benutzer' => $benutzer];
			if (in_array($auth, ['ms_app', 'ms_nutzer', 'google_dienst', 'google_nutzer'], true)) {
				$oauth = isset($d['oauth_id']) && is_numeric($d['oauth_id']) ? (int)$d['oauth_id'] : ($alt === null ? 0 : Zeile::int($alt, 'oauth_id'));
				if ($oauth <= 0) {
					throw new \InvalidArgumentException('oauth_id');
				}
				$w['oauth_id'] = $oauth;
			} else {
				$w['oauth_id'] = null;
			}
			// Ziel geändert (Server, Port, Verfahren, Benutzer, Anmeldeart oder Verbindung): gespeicherte Zugangsdaten
			// gelten nicht mehr. Ein Passwort muss im selben Schritt neu eingegeben werden, Tokens werden verworfen.
			$zielNeu = $alt !== null && ($host !== Zeile::str($alt, 'host') || $port !== Zeile::int($alt, 'port')
				|| $sicherheit !== Zeile::str($alt, 'sicherheit') || $benutzer !== Zeile::str($alt, 'benutzer')
				|| $auth !== Zeile::str($alt, 'auth_art') || $w['oauth_id'] !== Zeile::intOderNull($alt, 'oauth_id'));
			$neuesPasswort = isset($d['passwort']) && is_string($d['passwort']) && $d['passwort'] !== '' ? $d['passwort'] : null;
			if ($auth === 'passwort' && $neuesPasswort !== null) {
				$w['geheimnis'] = $this->geheimnis->verschluesseln(['passwort' => $neuesPasswort, 'ziel' => self::ziel($host, $port, $sicherheit, $benutzer)]);
			} elseif ($alt === null && $auth === 'passwort') {
				throw new \InvalidArgumentException('passwort');
			} elseif ($zielNeu && $auth === 'passwort') {
				throw new \InvalidArgumentException('passwort_neu');
			} elseif ($zielNeu) {
				$w['geheimnis'] = null;
			}
			$takt = isset($d['takt_min']) && is_numeric($d['takt_min']) ? (int)$d['takt_min'] : ($alt === null ? 15 : Zeile::int($alt, 'takt_min'));
			$w['takt_min'] = in_array($takt, Konfig::TAKTE, true) ? $takt : 15;
			if (array_key_exists('ordner_aus', $d)) {
				$w['ordner_aus'] = Kette::json(array_slice(ZugriffService::strListe($d['ordner_aus']), 0, 200));
			} elseif ($alt === null) {
				$w['ordner_aus'] = null;
			}
		}
		if ($art === 'journal' && array_key_exists('server_loeschen_tage', $d)) {
			$t = $d['server_loeschen_tage'];
			$w['server_loeschen_tage'] = is_numeric($t) && (int)$t > 0 ? min(3650, (int)$t) : null;
		}
		if (array_key_exists('klasse_id', $d)) {
			$k = $d['klasse_id'];
			$w['klasse_id'] = is_numeric($k) && (int)$k > 0 ? (int)$k : null;
			if ($alt === null && $w['klasse_id'] !== null && !$this->lizenz->hat('fristen')) {
				throw new PlusNoetig('fristen');
			}
		}
		return $w;
	}

	/** Bindet ein Passwort an Server, Port, Verfahren und Benutzer: an ein anderes Ziel wird es nie geschickt. */
	public static function ziel(string $host, int $port, string $sicherheit, string $benutzer): string {
		return hash('sha256', strtolower($host) . "\n" . $port . "\n" . $sicherheit . "\n" . $benutzer);
	}

	public function zustandSetzen(int $id, string $zustand, string $akteur): void {
		if (!in_array($zustand, ['aktiv', 'pausiert', 'stillgelegt'], true)) {
			throw new \InvalidArgumentException('zustand');
		}
		$alt = $this->roh($id) ?? throw new \InvalidArgumentException('unbekannt');
		$vorher = Zeile::str($alt, 'zustand');
		$zaehlt = Zeile::str($alt, 'art') !== 'import' && $zustand !== 'stillgelegt';
		// Stillgelegt zählt nach der Sperrfrist nicht mehr: dann braucht die Wiederaufnahme einen freien Platz
		if ($zaehlt && $vorher === 'stillgelegt' && !$this->platzFrei($this->belegtPlatz($alt) ? 0 : 1)) {
			throw new PlusNoetig('postfaecher');
		}
		// „pausiert (Paket)“ zählt schon mit: nur freigeben, wenn das Paket nicht überbucht ist
		if ($zaehlt && $vorher === 'pausiert_lizenz' && !$this->platzFrei(0)) {
			throw new PlusNoetig('postfaecher');
		}
		if ($zustand === 'aktiv' && !$this->anmeldungErlaubt($alt)) {
			throw new PlusNoetig('konto_anmeldung');
		}
		$qb = $this->db->getQueryBuilder();
		$qb->update('ma_postfach')->set('zustand', $qb->createNamedParameter($zustand))
			->set('naechster_lauf', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT))
			->set('fehler_zahl', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT));
		if ($zustand === 'stillgelegt' && $vorher !== 'stillgelegt') {
			$qb->set('stillgelegt_am', $qb->createNamedParameter($this->zeit->getTime(), IQueryBuilder::PARAM_INT));
		}
		$qb->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
		$this->protokoll->schreiben('postfach_zustand', $akteur, null, ['postfach' => $id, 'von' => $vorher, 'nach' => $zustand]);
	}

	/**
	 * Kontingent durchsetzen: die ältesten K Postfächer laufen, alle weiteren „pausiert (Lizenz)“. Journal braucht
	 * zusätzlich die Funktion „journal“, Google- und Microsoft-Anmeldung die Funktion „konto_anmeldung“ (außer mit
	 * Bestandsschutz). Ein so pausiertes Postfach belegt keinen Platz. Nichts wird gelöscht; Bestand bleibt lesbar.
	 * Kommt Plus zurück, laufen die Postfächer beim nächsten Durchlauf von selbst wieder an.
	 *
	 * @return array{aktiv: int, pausiert: int, neu_pausiert: int, neu_pausiert_anmeldung: int, pausiert_anmeldung: int}
	 */
	public function kontingentDurchsetzen(): array {
		$k = $this->kontingent();
		$erlaubt = $k['erlaubt'];
		$journalErlaubt = $this->lizenz->hat('journal');
		$kontoPlus = $this->lizenz->hat('konto_anmeldung');
		$platz = 0;
		$pausiert = 0;
		$neu = 0;
		$neuAnmeldung = 0;
		$pausiertAnmeldung = 0;
		$aktiv = 0;
		foreach ($this->alleRoh() as $z) {
			$art = Zeile::str($z, 'art');
			$zustand = Zeile::str($z, 'zustand');
			if ($art === 'import') {
				continue;
			}
			if ($zustand === 'stillgelegt') {
				// in der Sperrfrist belegt es seinen Platz weiter
				if ($this->belegtPlatz($z)) {
					$platz += $art === 'journal' ? max(1, $this->kennungPersonen()) : 1;
				}
				continue;
			}
			$gewicht = $art === 'journal' ? max(1, $this->kennungPersonen()) : 1;
			$anmeldung = self::anmeldungErlaubtIn($z, $kontoPlus);
			if (!$anmeldung) {
				$pausiertAnmeldung++;
			}
			$darf = $anmeldung && ($erlaubt === null || $platz + $gewicht <= $erlaubt) && ($art !== 'journal' || $journalErlaubt);
			if ($darf) {
				$platz += $gewicht;
			}
			$id = Zeile::int($z, 'id');
			if (!$darf && $zustand !== 'pausiert_lizenz' && $zustand !== 'pausiert') {
				$this->zustandRoh($id, 'pausiert_lizenz');
				if ($anmeldung) {
					$neu++;
				} else {
					$neuAnmeldung++;
				}
				$this->protokoll->schreiben('postfach_zustand', 'system', null, ['postfach' => $id, 'von' => $zustand, 'nach' => 'pausiert_lizenz']);
			} elseif ($darf && $zustand === 'pausiert_lizenz') {
				$this->zustandRoh($id, 'aktiv');
				$this->protokoll->schreiben('postfach_zustand', 'system', null, ['postfach' => $id, 'von' => $zustand, 'nach' => 'aktiv']);
			}
			if ($darf) {
				$aktiv++;
			} else {
				$pausiert++;
			}
		}
		return ['aktiv' => $aktiv, 'pausiert' => $pausiert, 'neu_pausiert' => $neu, 'neu_pausiert_anmeldung' => $neuAnmeldung, 'pausiert_anmeldung' => $pausiertAnmeldung];
	}

	/** protected nur für den Test (KontoAnmeldungTest) */
	protected function zustandRoh(int $id, string $zustand): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update('ma_postfach')->set('zustand', $qb->createNamedParameter($zustand))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
	}

	/**
	 * Fällige Postfächer (aktiv oder im Fehler mit abgelaufener Wartezeit).
	 *
	 * @return list<int>
	 */
	public function faellige(int $jetzt): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from('ma_postfach')
			->where($qb->expr()->in('zustand', $qb->createNamedParameter(['aktiv', 'fehler'], IQueryBuilder::PARAM_STR_ARRAY)))
			->andWhere($qb->expr()->in('art', $qb->createNamedParameter(['imap', 'journal'], IQueryBuilder::PARAM_STR_ARRAY)))
			->andWhere($qb->expr()->lte('naechster_lauf', $qb->createNamedParameter($jetzt, IQueryBuilder::PARAM_INT)))
			->orderBy('naechster_lauf')->addOrderBy('id');
		return array_map(fn (array $z): int => Zeile::int($z, 'id'), Zeile::alle($qb->executeQuery()));
	}

	// ----- Leihsperre: ein Lauf je Postfach; ein abgestürzter Lauf gibt nach 15 min von selbst frei -----

	public function sperren(int $id, string $marke): bool {
		$jetzt = $this->zeit->getTime();
		$qb = $this->db->getQueryBuilder();
		$qb->update('ma_postfach')
			->set('sperre_bis', $qb->createNamedParameter($jetzt + self::SPERRE_SEK, IQueryBuilder::PARAM_INT))
			->set('sperre_von', $qb->createNamedParameter($marke))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lt('sperre_bis', $qb->createNamedParameter($jetzt, IQueryBuilder::PARAM_INT)));
		return $qb->executeStatement() === 1;
	}

	public function sperreVerlaengern(int $id, string $marke): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->update('ma_postfach')
			->set('sperre_bis', $qb->createNamedParameter($this->zeit->getTime() + self::SPERRE_SEK, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('sperre_von', $qb->createNamedParameter($marke)));
		return $qb->executeStatement() === 1;
	}

	public function entsperren(int $id, string $marke): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update('ma_postfach')
			->set('sperre_bis', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT))
			->set('sperre_von', $qb->createNamedParameter(null))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('sperre_von', $qb->createNamedParameter($marke)))
			->executeStatement();
	}

	/** Ergebnis eines Laufs festhalten: Erfolg setzt Fehler zurück, Fehler zählt hoch (Wartezeit 15 min → 6 h). */
	public function laufErgebnis(int $id, ?string $fehler, int $neu): void {
		$z = $this->roh($id);
		if ($z === null) {
			return;
		}
		$jetzt = $this->zeit->getTime();
		$qb = $this->db->getQueryBuilder();
		$qb->update('ma_postfach')->set('letzter_lauf', $qb->createNamedParameter($jetzt, IQueryBuilder::PARAM_INT));
		$tag = $this->heute();
		$tagZahl = Zeile::str($z, 'tag') === $tag ? Zeile::int($z, 'tag_zahl') : 0;
		$qb->set('tag', $qb->createNamedParameter($tag))->set('tag_zahl', $qb->createNamedParameter($tagZahl + $neu, IQueryBuilder::PARAM_INT));
		if ($fehler === null) {
			$qb->set('fehler_zahl', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT))
				->set('fehler_text', $qb->createNamedParameter(null))
				->set('fehler_seit', $qb->createNamedParameter(null))
				->set('letzter_erfolg', $qb->createNamedParameter($jetzt, IQueryBuilder::PARAM_INT))
				->set('naechster_lauf', $qb->createNamedParameter($jetzt + 60 * max(5, Zeile::int($z, 'takt_min')) - 30, IQueryBuilder::PARAM_INT));
			if (Zeile::str($z, 'zustand') === 'fehler') {
				$qb->set('zustand', $qb->createNamedParameter('aktiv'));
			}
		} else {
			$zahl = Zeile::int($z, 'fehler_zahl') + 1;
			$warten = min(6 * 3600, 900 * (2 ** min(5, max(0, $zahl - 1))));
			$qb->set('fehler_zahl', $qb->createNamedParameter($zahl, IQueryBuilder::PARAM_INT))
				->set('fehler_text', $qb->createNamedParameter(mb_substr($fehler, 0, 255)))
				->set('naechster_lauf', $qb->createNamedParameter($jetzt + $warten, IQueryBuilder::PARAM_INT));
			if (Zeile::intOderNull($z, 'fehler_seit') === null) {
				$qb->set('fehler_seit', $qb->createNamedParameter($jetzt, IQueryBuilder::PARAM_INT));
			}
			// Fehlende Zugangsdaten heilen nicht von selbst: sofort Zustand „fehler“, damit die Verwalter gleich eine
			// Benachrichtigung bekommen (AbholJob), statt erst nach drei Läufen
			$sofort = in_array(explode(':', $fehler, 2)[0], self::ZUGANG_FEHLER, true);
			if (($zahl >= 3 || $sofort) && Zeile::str($z, 'zustand') === 'aktiv') {
				$qb->set('zustand', $qb->createNamedParameter('fehler'));
			}
		}
		$qb->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
	}

	public function uebersprungenZaehlen(int $id): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update('ma_postfach')->set('uebersprungen', $qb->func()->add('uebersprungen', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
	}

	/** Wie viele Mails hat der Hintergrundabruf heute schon geholt (Tagesgrenze)? */
	public function heuteGeholt(int $id): int {
		$z = $this->roh($id);
		return $z !== null && Zeile::str($z, 'tag') === $this->heute() ? Zeile::int($z, 'tag_zahl') : 0;
	}

	public function heute(): string {
		return gmdate('Y-m-d', $this->zeit->getTime());
	}

	// ----- Ordner -----

	/** @return array{id: int, uidvalidity: ?int, letzte_uid: int} */
	public function ordner(int $postfachId, string $pfad): array {
		$hash = hash('sha256', $pfad);
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ma_ordner')
			->where($qb->expr()->eq('postfach_id', $qb->createNamedParameter($postfachId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('pfad_hash', $qb->createNamedParameter($hash)));
		$z = Zeile::eine($qb->executeQuery());
		if ($z === null) {
			$this->db->insertIgnoreConflict('ma_ordner', [
				'postfach_id' => $postfachId, 'pfad' => $pfad, 'pfad_hash' => $hash, 'letzte_uid' => 0, 'zustand' => 'aktiv',
			]);
			$z = Zeile::eine($qb->executeQuery()) ?? throw new \RuntimeException('ordner');
		}
		return ['id' => Zeile::int($z, 'id'), 'uidvalidity' => Zeile::intOderNull($z, 'uidvalidity'), 'letzte_uid' => Zeile::int($z, 'letzte_uid')];
	}

	public function ordnerStand(int $ordnerId, ?int $uidvalidity, int $letzteUid): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update('ma_ordner')
			->set('uidvalidity', $qb->createNamedParameter($uidvalidity, IQueryBuilder::PARAM_INT))
			->set('letzte_uid', $qb->createNamedParameter($letzteUid, IQueryBuilder::PARAM_INT))
			->set('zuletzt', $qb->createNamedParameter($this->zeit->getTime(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($ordnerId, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	/**
	 * Postfächer mit Ordnern für die Navigation eines Nutzers.
	 *
	 * @param list<int> $ids
	 * @return list<array{id: int, name: string, adresse: string, art: string, ordner: list<array{id: int, name: string}>}>
	 */
	public function fuerNutzer(array $ids): array {
		if ($ids === []) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'name', 'adresse', 'art')->from('ma_postfach')->where($qb->expr()->in('id', $qb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))->orderBy('name');
		$aus = [];
		foreach (Zeile::alle($qb->executeQuery()) as $z) {
			$id = Zeile::int($z, 'id');
			$oq = $this->db->getQueryBuilder();
			$oq->select('id', 'pfad')->from('ma_ordner')->where($oq->expr()->eq('postfach_id', $oq->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->orderBy('pfad');
			$ordner = array_map(fn (array $o): array => ['id' => Zeile::int($o, 'id'), 'name' => ImapLeser::ordnerAnzeige(Zeile::str($o, 'pfad'))], Zeile::alle($oq->executeQuery()));
			$aus[] = ['id' => $id, 'name' => Zeile::str($z, 'name'), 'adresse' => Zeile::str($z, 'adresse'), 'art' => Zeile::str($z, 'art'), 'ordner' => $ordner];
		}
		return $aus;
	}

	/**
	 * Geheimnis lesen (nur intern für die Verbindung).
	 *
	 * @return array<string, string|int|null>
	 */
	public function geheimnis(int $id): array {
		$z = $this->roh($id);
		return $z === null ? [] : $this->geheimnis->entschluesseln(Zeile::strOderNull($z, 'geheimnis'));
	}

	/** @param array<string, string|int|null> $werte */
	public function geheimnisSetzen(int $id, #[\SensitiveParameter] array $werte): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update('ma_postfach')->set('geheimnis', $qb->createNamedParameter($this->geheimnis->verschluesseln($werte)))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
	}

	/** @return list<array{nutzer: string, adresse: string}> */
	public function kennungen(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('nutzer', 'adresse')->from('ma_kennung')->orderBy('nutzer')->addOrderBy('adresse');
		return array_map(fn (array $z): array => ['nutzer' => Zeile::str($z, 'nutzer'), 'adresse' => Zeile::str($z, 'adresse')], Zeile::alle($qb->executeQuery()));
	}

	/**
	 * Journal-Zuordnung Adresse → Nextcloud-Nutzer ersetzen. Jede Person zählt als Platz.
	 *
	 * @param list<array{nutzer: string, adresse: string}> $liste
	 */
	public function kennungenSetzen(array $liste, string $akteur): void {
		$personen = count(array_unique(array_map(fn (array $k): string => $k['nutzer'], $liste)));
		$ohneJournal = $this->genutzt() - $this->journalPlaetze();
		$k = $this->kontingent();
		if ($k['erlaubt'] !== null && $ohneJournal + max(1, $personen) > $k['erlaubt']) {
			throw new PlusNoetig('postfaecher');
		}
		$this->db->beginTransaction();
		try {
			$this->db->getQueryBuilder()->delete('ma_kennung')->executeStatement();
			foreach ($liste as $e) {
				$this->db->insertIgnoreConflict('ma_kennung', ['nutzer' => $e['nutzer'], 'adresse' => $e['adresse']]);
			}
			$this->db->commit();
		} catch (\Throwable $ex) {
			$this->db->rollBack();
			throw $ex;
		}
		$this->protokoll->schreiben('kennungen', $akteur, null, ['personen' => $personen, 'adressen' => count($liste)]);
	}

	private function journalPlaetze(): int {
		$journal = 0;
		foreach ($this->alleRoh() as $z) {
			if (Zeile::str($z, 'art') === 'journal' && Zeile::str($z, 'zustand') !== 'stillgelegt') {
				$journal++;
			}
		}
		if ($journal === 0) {
			return 0;
		}
		return max($journal, $this->kennungPersonen());
	}

	private function kennungPersonen(): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->createFunction('COUNT(DISTINCT nutzer) AS anzahl'))->from('ma_kennung');
		$z = Zeile::eine($qb->executeQuery());
		return $z === null ? 0 : Zeile::int($z, 'anzahl');
	}
}
