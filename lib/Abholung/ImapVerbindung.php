<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Abholung;

/**
 * Schlanker IMAP-Client (RFC 3501/9051) nur für das, was das Archiv braucht: verbinden (TLS Pflicht, Zertifikat
 * wird geprüft), anmelden (LOGIN oder SASL XOAUTH2), Ordner auflisten, Ordner nur lesend öffnen (EXAMINE, setzt kein
 * „gelesen“), UIDs suchen, Kopfdaten und Rohdaten (BODY.PEEK[]) holen. Rohdaten werden als Strom an eine Senke
 * gegeben und nie ganz in den Speicher geladen. Verändert wird auf dem Server nichts – außer loeschen() für das
 * Journal-Postfach (nur nach gesicherter und nachgeprüfter Archivierung).
 *
 * Bewusst kein Horde-Client: dieselben globalen Horde-Klassen bringt die Nextcloud-Mail-App in eigener Version mit.
 * Zugangsdaten tauchen nie in Ausnahmen oder Log-Meldungen auf.
 */
class ImapVerbindung {
	/** Längste erlaubte Antwortzeile (ohne Literale) */
	public const MAX_ZEILE = 1024 * 1024;
	/** Größte Antwort ohne Mail-Inhalt (Zeilen plus kleine Literale zusammen) */
	public const MAX_ANTWORT = 16 * 1024 * 1024;

	/** @var resource|null */
	private $sock = null;
	/** Größter erlaubter Mail-Inhalt bei roh(): der Server darf nicht mehr schicken, als die App annimmt */
	private int $maxKoerper = PHP_INT_MAX;
	private int $tagNr = 0;
	/** @var list<string> */
	private array $faehigkeiten = [];
	private bool $schreibend = false;

	public function __construct(
		private string $cafile,
		private int $timeout = 60,
	) {
	}

	public function __destruct() {
		if (is_resource($this->sock)) {
			@fclose($this->sock);
		}
	}

	/**
	 * @param string|null $ip geprüfte IP aus Serveradresse::pruefen(); verbunden wird nur mit ihr, $host dient für SNI und Zertifikat
	 */
	public function verbinden(string $host, int $port, string $sicherheit, ?string $ip = null): void {
		if (!in_array($sicherheit, ['ssl', 'starttls'], true)) {
			throw new ImapFehler('unverschluesselt');
		}
		$kontext = stream_context_create(['ssl' => [
			'verify_peer' => true,
			'verify_peer_name' => true,
			'allow_self_signed' => false,
			'peer_name' => $host,
			'SNI_enabled' => true,
			'cafile' => $this->cafile,
			'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
		]]);
		$ziel = ($sicherheit === 'ssl' ? 'ssl://' : 'tcp://') . ($ip !== null ? Serveradresse::ziel($ip) : $host) . ':' . $port;
		$fehlerNr = 0;
		$fehlerText = '';
		$sock = @stream_socket_client($ziel, $fehlerNr, $fehlerText, $this->timeout, STREAM_CLIENT_CONNECT, $kontext);
		if (!is_resource($sock)) {
			$letzter = error_get_last();
			$text = $fehlerText !== '' ? $fehlerText : ($letzter['message'] ?? '');
			throw new ImapFehler(str_contains(strtolower($text), 'certificate') || str_contains(strtolower($text), 'ssl') ? 'tls' : 'verbindung', $text);
		}
		$this->sock = $sock;
		stream_set_timeout($sock, $this->timeout);
		$gruss = $this->zeile();
		if (!str_starts_with($gruss, '* OK') && !str_starts_with($gruss, '* PREAUTH')) {
			// Antwort nicht zurückgeben: sonst ließe sich mit dem Verbindungstest erkunden, welcher Dienst dort läuft
			throw new ImapFehler('gruss');
		}
		$this->faehigkeitenLesen($gruss);
		if ($sicherheit === 'starttls') {
			if ($this->faehigkeiten === []) {
				$this->faehigkeitenHolen();
			}
			if (!$this->kann('STARTTLS')) {
				throw new ImapFehler('kein_starttls');
			}
			$this->befehl('STARTTLS');
			// Klartext, der nach dem OK schon im Lesepuffer liegt, wäre sonst später als „verschlüsselte“ Antwort gelesen
			// worden (Einschleusen vor dem TLS-Handshake): abbrechen
			if (stream_get_meta_data($sock)['unread_bytes'] > 0) {
				throw new ImapFehler('tls');
			}
			$ok = @stream_socket_enable_crypto($sock, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT);
			if ($ok !== true) {
				$letzter = error_get_last();
				throw new ImapFehler('tls', $letzter['message'] ?? '');
			}
			$this->faehigkeiten = [];
		}
		$this->faehigkeitenHolen();
	}

	public function kann(string $faehigkeit): bool {
		return in_array(strtoupper($faehigkeit), $this->faehigkeiten, true);
	}

	public function anmeldenPasswort(string $benutzer, #[\SensitiveParameter] string $passwort): void {
		if ($this->kann('LOGINDISABLED')) {
			throw new ImapFehler('login_deaktiviert');
		}
		try {
			$this->befehl('LOGIN', [$benutzer, $passwort]);
		} catch (ImapFehler $e) {
			throw new ImapFehler('anmeldung', $e->serverText());
		}
		$this->faehigkeitenHolen();
	}

	public static function xoauth2(string $benutzer, #[\SensitiveParameter] string $token): string {
		return base64_encode('user=' . $benutzer . "\x01auth=Bearer " . $token . "\x01\x01");
	}

	public function anmeldenXoauth2(string $benutzer, #[\SensitiveParameter] string $token): void {
		$tag = $this->naechsterTag();
		$this->schreiben($tag . ' AUTHENTICATE XOAUTH2 ' . self::xoauth2($benutzer, $token) . "\r\n");
		while (true) {
			$z = $this->antwort();
			if (str_starts_with($z, '+')) {
				// Fehlerbeschreibung des Servers (base64-JSON): leere Zeile senden, dann kommt NO
				$this->schreiben("\r\n");
				continue;
			}
			if (str_starts_with($z, $tag . ' ')) {
				if (!preg_match('/^\S+ OK/i', $z)) {
					throw new ImapFehler('anmeldung', substr($z, strlen($tag) + 1));
				}
				break;
			}
		}
		$this->faehigkeitenHolen();
	}

	/** @return list<array{pfad: string, anzeige: string, attribute: list<string>}> */
	public function ordner(): array {
		$aus = [];
		foreach ($this->befehl('LIST', ['', '*']) as $z) {
			$t = ImapLeser::zerlegen($z);
			if (count($t) < 5 || $t[0] !== '*' || !is_string($t[1]) || strtoupper($t[1]) !== 'LIST') {
				continue;
			}
			$attribute = [];
			if (is_array($t[2])) {
				foreach ($t[2] as $a) {
					if (is_string($a)) {
						$attribute[] = strtolower($a);
					}
				}
			}
			if (in_array('\\noselect', $attribute, true) || in_array('\\nonexistent', $attribute, true)) {
				continue;
			}
			$pfad = $t[4];
			if (!is_string($pfad) || $pfad === '') {
				continue;
			}
			$aus[] = ['pfad' => $pfad, 'anzeige' => ImapLeser::ordnerAnzeige($pfad), 'attribute' => $attribute];
		}
		return $aus;
	}

	/** Zahl der Mails im Ordner (STATUS, öffnet den Ordner nicht). */
	public function anzahl(string $pfad): int {
		foreach ($this->befehl('STATUS', [$pfad], ' (MESSAGES)') as $z) {
			if (preg_match('/MESSAGES (\d+)/i', $z, $m) === 1) {
				return (int)$m[1];
			}
		}
		return 0;
	}

	/** @return list<int> UIDs mit Eingang vor dem Datum (nur im geöffneten Ordner) */
	public function uidsVor(int $zeit): array {
		$aus = [];
		foreach ($this->befehl('UID SEARCH BEFORE ' . gmdate('j-M-Y', $zeit)) as $z) {
			if (preg_match('/^\* SEARCH\b(.*)$/i', rtrim($z), $m) === 1) {
				foreach (preg_split('/\s+/', trim($m[1])) ?: [] as $u) {
					if (ctype_digit($u)) {
						$aus[] = (int)$u;
					}
				}
			}
		}
		return $aus;
	}

	/** @return array{uidvalidity: int, exists: int} */
	public function oeffnen(string $pfad, bool $schreibend = false): array {
		$zeilen = $this->befehl($schreibend ? 'SELECT' : 'EXAMINE', [$pfad]);
		$this->schreibend = $schreibend;
		$uidvalidity = 0;
		$exists = 0;
		foreach ($zeilen as $z) {
			if (preg_match('/\[UIDVALIDITY (\d+)\]/i', $z, $m) === 1) {
				$uidvalidity = (int)$m[1];
			}
			if (preg_match('/^\* (\d+) EXISTS/i', $z, $m) === 1) {
				$exists = (int)$m[1];
			}
		}
		return ['uidvalidity' => $uidvalidity, 'exists' => $exists];
	}

	/** @return list<int> alle UIDs ab $ab (aufsteigend) */
	public function uids(int $ab): array {
		$aus = [];
		foreach ($this->befehl('UID SEARCH UID ' . max(1, $ab) . ':*') as $z) {
			if (preg_match('/^\* SEARCH\b(.*)$/i', rtrim($z), $m) === 1) {
				foreach (preg_split('/\s+/', trim($m[1])) ?: [] as $u) {
					if (ctype_digit($u) && (int)$u >= $ab) {
						$aus[] = (int)$u;
					}
				}
			}
		}
		sort($aus);
		return array_values(array_unique($aus));
	}

	/**
	 * Größe, Eingangszeit und Message-ID je UID (ohne den Inhalt zu laden).
	 *
	 * @param list<int> $uids
	 * @return array<int, array{groesse: int, eingang: ?int, msgid: ?string}>
	 */
	public function kopfdaten(array $uids): array {
		if ($uids === []) {
			return [];
		}
		$aus = [];
		$menge = implode(',', array_map('strval', $uids));
		foreach ($this->befehl('UID FETCH ' . $menge . ' (UID RFC822.SIZE INTERNALDATE BODY.PEEK[HEADER.FIELDS (MESSAGE-ID)])') as $z) {
			$t = ImapLeser::zerlegen($z);
			if (count($t) < 4 || !is_string($t[2]) || strtoupper($t[2]) !== 'FETCH' || !is_array($t[3])) {
				continue;
			}
			$p = ImapLeser::paare($t[3]);
			$uid = isset($p['UID']) && is_string($p['UID']) ? (int)$p['UID'] : 0;
			if ($uid <= 0) {
				continue;
			}
			$msgid = null;
			foreach ($p as $k => $v) {
				if (str_starts_with($k, 'BODY[') && is_string($v) && preg_match('/^Message-ID:\s*(.+?)\s*$/im', preg_replace('/\r?\n[ \t]+/', ' ', $v) ?? '', $m) === 1) {
					$msgid = trim($m[1]);
				}
			}
			$aus[$uid] = [
				'groesse' => isset($p['RFC822.SIZE']) && is_string($p['RFC822.SIZE']) ? (int)$p['RFC822.SIZE'] : 0,
				'eingang' => ImapLeser::datum($p['INTERNALDATE'] ?? null),
				'msgid' => $msgid,
			];
		}
		return $aus;
	}

	/**
	 * Rohdaten einer Mail byte-genau an die Senke geben (Strom in Stücken).
	 *
	 * @param callable(string): void $senke
	 * @return bool false, wenn der Server die UID nicht (mehr) kennt
	 */
	/**
	 * @param int $max größter angenommener Inhalt; kündigt der Server mehr an, bricht die Verbindung mit „zu_gross“ ab
	 *                 (die Größe aus FETCH RFC822.SIZE allein reicht nicht, der Server könnte mehr schicken)
	 */
	public function roh(int $uid, callable $senke, int $max = PHP_INT_MAX): bool {
		$gefunden = false;
		$tag = $this->naechsterTag();
		$this->schreiben($tag . ' UID FETCH ' . $uid . " (UID BODY.PEEK[])\r\n");
		$this->maxKoerper = $max;
		try {
			while (true) {
				$z = $this->antwort(function (string $teil) use ($senke, &$gefunden): void {
					$gefunden = true;
					$senke($teil);
				}, true);
				if (str_starts_with($z, $tag . ' ')) {
					if (!preg_match('/^\S+ OK/i', $z)) {
						throw new ImapFehler('fetch', substr($z, strlen($tag) + 1));
					}
					return $gefunden;
				}
			}
		} finally {
			$this->maxKoerper = PHP_INT_MAX;
		}
	}

	/** Nur Journal-Postfach: Mail auf dem Server löschen (Ordner muss schreibend geöffnet sein). */
	public function loeschen(int $uid): void {
		if (!$this->schreibend) {
			throw new ImapFehler('nur_lesend');
		}
		$this->befehl('UID STORE ' . $uid . ' +FLAGS.SILENT (\\Deleted)');
		if ($this->kann('UIDPLUS')) {
			$this->befehl('UID EXPUNGE ' . $uid);
		} else {
			$this->befehl('EXPUNGE');
		}
	}

	public function abmelden(): void {
		if (is_resource($this->sock)) {
			try {
				$this->befehl('LOGOUT');
			} catch (\Throwable) {
			}
		}
		$s = $this->sock;
		$this->sock = null;
		if (is_resource($s)) {
			@fclose($s);
		}
	}

	// ----- Grundbausteine -----

	private function naechsterTag(): string {
		$this->tagNr++;
		return 'm' . $this->tagNr;
	}

	private function faehigkeitenLesen(string $zeile): void {
		if (preg_match('/\[CAPABILITY ([^\]]+)\]/i', $zeile, $m) === 1) {
			$this->faehigkeiten = self::woerterGross($m[1]);
		}
	}

	/** @return list<string> */
	private static function woerterGross(string $s): array {
		$w = preg_split('/\s+/', trim($s), -1, PREG_SPLIT_NO_EMPTY);
		return is_array($w) ? array_map('strtoupper', $w) : [];
	}

	private function faehigkeitenHolen(): void {
		foreach ($this->befehl('CAPABILITY') as $z) {
			if (preg_match('/^\* CAPABILITY (.+)$/i', rtrim($z), $m) === 1) {
				$this->faehigkeiten = self::woerterGross($m[1]);
			}
		}
	}

	/**
	 * Befehl mit Argumenten senden (als quoted string oder synchronisierendes Literal) und auf die getaggte Antwort warten.
	 *
	 * @param list<string> $argumente
	 * @return list<string> ungetaggte Antworten
	 */
	private function befehl(string $befehl, array $argumente = [], string $nachsatz = ''): array {
		$tag = $this->naechsterTag();
		$teile = [$tag . ' ' . $befehl];
		$puffer = $teile[0];
		foreach ($argumente as $a) {
			if (preg_match('/^[\x20-\x7e]*$/', $a) === 1) {
				$puffer .= ' "' . addcslashes($a, '"\\') . '"';
			} else {
				$this->schreiben($puffer . ' {' . strlen($a) . "}\r\n");
				$weiter = $this->antwort();
				if (!str_starts_with($weiter, '+')) {
					throw new ImapFehler('literal', $weiter);
				}
				$this->schreiben($a);
				$puffer = '';
			}
		}
		$this->schreiben($puffer . $nachsatz . "\r\n");
		$ungetaggt = [];
		while (true) {
			$z = $this->antwort();
			if (str_starts_with($z, $tag . ' ')) {
				$rest = substr($z, strlen($tag) + 1);
				if (preg_match('/^OK\b/i', $rest) !== 1) {
					throw new ImapFehler(strtolower(explode(' ', $befehl)[0]), $rest);
				}
				$this->faehigkeitenLesen($rest);
				return $ungetaggt;
			}
			if (str_starts_with($z, '* BYE')) {
				if ($befehl === 'LOGOUT') {
					continue;
				}
				throw new ImapFehler('bye', $z);
			}
			if (str_starts_with($z, '+')) {
				continue;
			}
			$ungetaggt[] = $z;
		}
	}

	/**
	 * Eine vollständige Antwort lesen: Zeile samt aller Literale. Bei $nurKoerper geht das Literal von BODY[] an die Senke
	 * (im Text steht dann ein leeres Literal).
	 *
	 * @param (callable(string): void)|null $senke
	 */
	private function antwort(?callable $senke = null, bool $nurKoerper = false): string {
		$gesamt = '';
		while (true) {
			$z = $this->zeile();
			if (strlen($gesamt) + strlen($z) > self::MAX_ANTWORT) {
				throw new ImapFehler('antwort_zu_gross');
			}
			if (preg_match('/\{(\d+)\+?\}\r\n$/', $z, $m) !== 1) {
				return $gesamt . $z;
			}
			$n = (int)$m[1];
			$istKoerper = $senke !== null && (!$nurKoerper || preg_match('/BODY\[\]\s*\{\d+\+?\}\r\n$/i', $z) === 1);
			if ($istKoerper) {
				if ($n > $this->maxKoerper) {
					throw new ImapFehler('zu_gross');
				}
				$gesamt .= substr($z, 0, -strlen($m[0])) . "{0}\r\n";
				$this->literalLesen($n, $senke);
			} else {
				if ($n > 4 * 1024 * 1024) {
					throw new ImapFehler('literal_zu_gross');
				}
				$puffer = '';
				$this->literalLesen($n, function (string $t) use (&$puffer): void {
					$puffer .= $t;
				});
				$gesamt .= $z . $puffer;
			}
		}
	}

	/** @param callable(string): void $senke */
	private function literalLesen(int $n, callable $senke): void {
		$rest = $n;
		while ($rest > 0) {
			$teil = fread($this->socket(), min(65536, $rest));
			if ($teil === false || $teil === '') {
				$this->zeitPruefen();
				throw new ImapFehler('abbruch');
			}
			$rest -= strlen($teil);
			$senke($teil);
		}
	}

	private function zeile(): string {
		$z = fgets($this->socket(), self::MAX_ZEILE + 1);
		if ($z === false) {
			$this->zeitPruefen();
			throw new ImapFehler('abbruch');
		}
		if (strlen($z) >= self::MAX_ZEILE && !str_ends_with($z, "\n")) {
			throw new ImapFehler('zeile_zu_lang');
		}
		return $z;
	}

	private function schreiben(string $daten): void {
		$rest = $daten;
		while ($rest !== '') {
			$n = fwrite($this->socket(), $rest);
			if ($n === false || $n === 0) {
				throw new ImapFehler('schreiben');
			}
			$rest = substr($rest, $n);
		}
	}

	/** @return resource */
	private function socket() {
		if (!is_resource($this->sock)) {
			throw new ImapFehler('nicht_verbunden');
		}
		return $this->sock;
	}

	private function zeitPruefen(): void {
		if (is_resource($this->sock)) {
			$meta = stream_get_meta_data($this->sock);
			if ($meta['timed_out']) {
				throw new ImapFehler('zeitueberschreitung');
			}
		}
	}
}
