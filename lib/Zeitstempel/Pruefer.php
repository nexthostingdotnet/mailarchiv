<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Zeitstempel;

/**
 * RFC 3161: Anfrage bauen und Antwort (.tsr) lokal prüfen, ohne Nextcloud-Abhängigkeiten.
 *
 * Geprüft wird alles, was „openssl ts -verify“ auch prüft:
 * - Status granted/grantedWithMods, Token ist signedData mit id-ct-TSTInfo;
 * - CMS-Signatur über TSTInfo (openssl_cms_verify; Zertifikatskette getrennt, weil CMS sonst den S/MIME-Zweck verlangt);
 * - Unterzeichner führt zu einer der vertrauten Wurzeln und darf Zeitstempel ausstellen (X509_PURPOSE_TIMESTAMP_SIGN:
 *   kritische erweiterte Schlüsselverwendung „timeStamping“);
 * - Hash-Verfahren SHA-256 und Hash = Kopf-Hash, Nonce = gesendete Nonce, Zeit im erwarteten Fenster.
 * Beim Abruf wird die Kette gegen die heutige Zeit geprüft (wie openssl ohne -attime). Bei der späteren Nachprüfung zählt
 * die Zeit des Stempels ($zurZeit): Das Zertifikat der Stelle läuft irgendwann ab, der Stempel bleibt ein Beleg. Sonst
 * meldete die Integritätsprüfung ab diesem Tag jedes alte Siegel als verändert.
 *
 * Die Richtlinie (Policy-OID) wird nur angezeigt und protokolliert, nie verlangt: jede Stelle hat ihre eigene.
 */
final class Pruefer {
	/** X509_PURPOSE_TIMESTAMP_SIGN (OpenSSL), PHP kennt dafür keine eigene Konstante */
	public const ZWECK_ZEITSTEMPEL = 9;
	/** Größte Antwort in Bytes; als Base64 passt sie so noch in eine TEXT-Spalte von MySQL (65.535 Bytes) */
	public const MAX_GROESSE = 48000;

	/** Nonce: 8 Zufallsbytes, positiv und nicht 0; als Hex (so wie sie in TSTInfo zurückkommt) */
	public static function nonce(): string {
		do {
			$b = random_bytes(8);
			$b[0] = chr(ord($b[0]) & 0x7f);
		} while (ltrim($b, "\0") === '');
		return Der::hex($b);
	}

	/**
	 * TimeStampReq (DER) über einen SHA-256-Hash, mit Nonce und certReq = TRUE.
	 *
	 * @throws ZeitstempelFehler
	 */
	public static function anfrage(string $kopfHex, string $nonceHex): string {
		$hash = self::hashBytes($kopfHex);
		$nonce = hex2bin(strlen($nonceHex) % 2 === 1 ? '0' . $nonceHex : $nonceHex);
		if ($nonce === false || ltrim($nonce, "\0") === '') {
			throw new ZeitstempelFehler('format', 'nonce');
		}
		$alg = Der::element(Der::SEQUENCE, Der::element(Der::OID, Der::OID_SHA256) . Der::element(Der::NULL, ''));
		$imprint = Der::element(Der::SEQUENCE, $alg . Der::element(Der::OCTET_STRING, $hash));
		return Der::element(Der::SEQUENCE, Der::ganzzahl("\x01") . $imprint . Der::ganzzahl($nonce) . Der::element(Der::BOOLEAN, "\xff"));
	}

	/**
	 * Antwort prüfen.
	 *
	 * @param list<string> $wurzeln vertraute Wurzelzertifikate (PEM)
	 * @param int|null $nichtVor frühester erlaubter Zeitpunkt (Unix), null = keine Untergrenze
	 * @param int|null $nichtNach spätester erlaubter Zeitpunkt (Unix), null = keine Obergrenze
	 * @param bool $zurZeit Nachprüfung: abgelaufene Zertifikate sind in Ordnung, wenn sie zur Zeit des Stempels galten
	 * @throws ZeitstempelFehler
	 */
	public static function pruefen(string $tsr, string $kopfHex, ?string $nonceHex, array $wurzeln, ?int $nichtVor = null, ?int $nichtNach = null, bool $zurZeit = false): Stempel {
		if (!function_exists('openssl_cms_verify') || !function_exists('openssl_x509_checkpurpose')) {
			throw new ZeitstempelFehler('openssl');
		}
		if (strlen($tsr) > self::MAX_GROESSE) {
			throw new ZeitstempelFehler('groesse');
		}
		$wurzeln = array_values(array_filter($wurzeln, static fn (string $p): bool => str_contains($p, '-----BEGIN CERTIFICATE-----')));
		if ($wurzeln === []) {
			throw new ZeitstempelFehler('keine_wurzel');
		}
		$token = self::token($tsr);
		$tst = self::tstInfo($token);
		$info = self::tstLesen($tst);

		$dateien = [];
		$tmp = static function (string $inhalt = '') use (&$dateien): string {
			$f = tempnam(sys_get_temp_dir(), 'ma_ts');
			if ($f === false) {
				throw new ZeitstempelFehler('openssl', 'temp');
			}
			$dateien[] = $f;
			file_put_contents($f, $inhalt);
			return $f;
		};
		try {
			$unterzeichner = $tmp();
			$inhalt = $tmp();
			// Signatur und Inhalt; die Kette folgt unten mit dem richtigen Zweck
			$ok = @openssl_cms_verify($tmp($token), OPENSSL_CMS_BINARY | OPENSSL_CMS_NOVERIFY, $unterzeichner, [], null, $inhalt, null, null, OPENSSL_ENCODING_DER);
			while (openssl_error_string() !== false) {
				// Fehlerpuffer leeren, sonst landen alte Meldungen in späteren Aufrufen
			}
			if ($ok !== true || !hash_equals($tst, (string)file_get_contents($inhalt))) {
				throw new ZeitstempelFehler('signatur');
			}
			$signer = (string)file_get_contents($unterzeichner);
			if (substr_count($signer, '-----BEGIN CERTIFICATE-----') !== 1) {
				throw new ZeitstempelFehler('signatur', 'unterzeichner');
			}
			// Zwischenzertifikate aus dem Token (certReq), nur als nicht vertrauenswürdige Kettenglieder
			$alle = [];
			$pem = "-----BEGIN PKCS7-----\n" . chunk_split(base64_encode($token), 64, "\n") . "-----END PKCS7-----\n";
			@openssl_pkcs7_read($pem, $alle);
			$zwischen = $tmp(implode("\n", $alle));
			$wurzelDatei = $tmp(implode("\n", $wurzeln));
			$kette = @openssl_x509_checkpurpose($signer, self::ZWECK_ZEITSTEMPEL, [$wurzelDatei], $zwischen);
			while (openssl_error_string() !== false) {
			}
			if ($kette !== true && !($zurZeit && self::ketteZurZeit($signer, array_values(array_filter($alle, 'is_string')), $wurzeln, $info['zeit']))) {
				// Kette zur Wurzel passt, nur der Zweck nicht? Dann ist es kein Zeitstempel-Zertifikat.
				throw new ZeitstempelFehler(@openssl_x509_checkpurpose($signer, X509_PURPOSE_ANY, [$wurzelDatei], $zwischen) === true ? 'zweck' : 'wurzel');
			}
			$x = openssl_x509_parse($signer);
			$eku = is_array($x) && is_string($x['extensions']['extendedKeyUsage'] ?? null) ? $x['extensions']['extendedKeyUsage'] : '';
			if (strcasecmp(trim($eku), 'Time Stamping') !== 0) {
				throw new ZeitstempelFehler('zweck');
			}
			$aussteller = is_array($x) && is_string($x['subject']['CN'] ?? null) ? $x['subject']['CN'] : '';
		} finally {
			foreach ($dateien as $f) {
				@unlink($f);
			}
		}

		if ($info['alg'] !== Der::OID_SHA256 || !hash_equals(self::hashBytes($kopfHex), $info['hash'])) {
			throw new ZeitstempelFehler('hash');
		}
		if ($nonceHex !== null && ($info['nonce'] === null || strtolower(ltrim($nonceHex, '0')) !== $info['nonce'])) {
			throw new ZeitstempelFehler('nonce');
		}
		if (($nichtVor !== null && $info['zeit'] < $nichtVor) || ($nichtNach !== null && $info['zeit'] > $nichtNach)) {
			throw new ZeitstempelFehler('zeit');
		}
		return new Stempel($info['zeit'], $info['serien'], mb_substr($aussteller, 0, 120), $info['policy']);
	}

	/**
	 * Token (ContentInfo) aus der TimeStampResp; Status muss granted (0) oder grantedWithMods (1) sein.
	 *
	 * @throws ZeitstempelFehler
	 */
	public static function token(string $tsr): string {
		$resp = Der::lesen($tsr, 0);
		if ($resp['tag'] !== Der::SEQUENCE || $resp['ende'] !== strlen($tsr)) {
			throw new ZeitstempelFehler('format');
		}
		$teile = Der::kinder($resp['wert']);
		if ($teile === [] || $teile[0]['tag'] !== Der::SEQUENCE) {
			throw new ZeitstempelFehler('format');
		}
		$status = Der::kinder($teile[0]['wert']);
		if ($status === [] || $status[0]['tag'] !== Der::INTEGER || !in_array($status[0]['wert'], ["\x00", "\x01"], true)) {
			throw new ZeitstempelFehler('abgelehnt');
		}
		if (!isset($teile[1]) || $teile[1]['tag'] !== Der::SEQUENCE) {
			throw new ZeitstempelFehler('format', 'kein_token');
		}
		return $teile[1]['roh'];
	}

	/**
	 * TSTInfo (DER) aus dem Token, nach Prüfung der Inhaltsarten.
	 *
	 * @throws ZeitstempelFehler
	 */
	public static function tstInfo(string $token): string {
		$ci = Der::kinder(Der::lesen($token, 0)['wert']);
		if (count($ci) < 2 || $ci[0]['tag'] !== Der::OID || $ci[0]['wert'] !== Der::OID_SIGNED_DATA || $ci[1]['tag'] !== 0xa0) {
			throw new ZeitstempelFehler('format', 'signed_data');
		}
		$sd = Der::kinder($ci[1]['wert']);
		if ($sd === [] || $sd[0]['tag'] !== Der::SEQUENCE) {
			throw new ZeitstempelFehler('format');
		}
		$felder = Der::kinder($sd[0]['wert']);
		if (count($felder) < 3 || $felder[2]['tag'] !== Der::SEQUENCE) {
			throw new ZeitstempelFehler('format');
		}
		$encap = Der::kinder($felder[2]['wert']);
		if (count($encap) < 2 || $encap[0]['tag'] !== Der::OID || $encap[0]['wert'] !== Der::OID_TST_INFO || $encap[1]['tag'] !== 0xa0) {
			throw new ZeitstempelFehler('format', 'tst_info');
		}
		$oktett = Der::kinder($encap[1]['wert']);
		if (count($oktett) !== 1 || $oktett[0]['tag'] !== Der::OCTET_STRING) {
			throw new ZeitstempelFehler('format');
		}
		return $oktett[0]['wert'];
	}

	/**
	 * @return array{alg: string, hash: string, serien: string, zeit: int, nonce: ?string, policy: string}
	 * @throws ZeitstempelFehler
	 */
	public static function tstLesen(string $tst): array {
		$f = Der::kinder(Der::lesen($tst, 0)['wert']);
		if (count($f) < 5 || $f[0]['tag'] !== Der::INTEGER || $f[0]['wert'] !== "\x01" || $f[1]['tag'] !== Der::OID
			|| $f[2]['tag'] !== Der::SEQUENCE || $f[3]['tag'] !== Der::INTEGER || $f[4]['tag'] !== Der::GENERALIZED_TIME) {
			throw new ZeitstempelFehler('format', 'tst_info');
		}
		$imprint = Der::kinder($f[2]['wert']);
		if (count($imprint) !== 2 || $imprint[0]['tag'] !== Der::SEQUENCE || $imprint[1]['tag'] !== Der::OCTET_STRING) {
			throw new ZeitstempelFehler('format', 'imprint');
		}
		$alg = Der::kinder($imprint[0]['wert']);
		if ($alg === [] || $alg[0]['tag'] !== Der::OID) {
			throw new ZeitstempelFehler('format', 'imprint');
		}
		$nonce = null;
		foreach (array_slice($f, 5) as $e) {
			if ($e['tag'] === Der::INTEGER) {
				$nonce = Der::hex($e['wert']);
			}
		}
		return [
			'alg' => $alg[0]['wert'],
			'hash' => $imprint[1]['wert'],
			'serien' => Der::hex($f[3]['wert']),
			'zeit' => self::zeit($f[4]['wert']),
			'nonce' => $nonce,
			'policy' => self::oidText($f[1]['wert']),
		];
	}

	/**
	 * Führt der Unterzeichner zu einer der Wurzeln, wenn man die Uhr auf $zeit stellt? PHP kennt für
	 * openssl_x509_checkpurpose keine Prüfzeit, deshalb hier Glied für Glied: gültig zu dieser Zeit, vom nächsten Zertifikat
	 * unterschrieben, Aussteller ist eine Zertifizierungsstelle, am Ende eine vertraute Wurzel. Den Zweck „timeStamping“ des
	 * Unterzeichners prüft der Aufrufer. Wurzeln aus der Antwort selbst zählen nie als vertraut.
	 *
	 * @param list<string> $ausAntwort Zertifikate aus dem Token (PEM)
	 * @param list<string> $wurzeln vertraute Wurzeln (PEM, je Eintrag auch mehrere)
	 */
	private static function ketteZurZeit(string $signer, array $ausAntwort, array $wurzeln, int $zeit): bool {
		preg_match_all('/-----BEGIN CERTIFICATE-----.+?-----END CERTIFICATE-----/s', implode("\n", $wurzeln), $m);
		$vertraut = $m[0];
		$glied = $signer;
		for ($tiefe = 0; $tiefe < 6; $tiefe++) {
			if (!self::galt($glied, $zeit)) {
				return false;
			}
			foreach ($vertraut as $w) {
				if (self::ausgestelltVon($glied, $w) && self::galt($w, $zeit)) {
					return true;
				}
			}
			$naechstes = null;
			foreach ($ausAntwort as $z) {
				if (openssl_x509_fingerprint($z, 'sha256') !== openssl_x509_fingerprint($glied, 'sha256') && self::ausgestelltVon($glied, $z)) {
					$naechstes = $z;
					break;
				}
			}
			if ($naechstes === null) {
				return false;
			}
			$glied = $naechstes;
		}
		return false;
	}

	private static function galt(string $zert, int $zeit): bool {
		$x = @openssl_x509_parse($zert);
		return is_array($x) && $x['validFrom_time_t'] <= $zeit && $zeit <= $x['validTo_time_t'];
	}

	private static function ausgestelltVon(string $zert, string $aussteller): bool {
		$a = @openssl_x509_parse($aussteller);
		$ok = is_array($a) && str_contains((string)($a['extensions']['basicConstraints'] ?? ''), 'CA:TRUE')
			&& @openssl_x509_verify($zert, $aussteller) === 1;
		while (openssl_error_string() !== false) {
		}
		return $ok;
	}

	/** GeneralizedTime „JJJJMMTTHHMMSS[.f…]Z“ → Unix-Zeit */
	public static function zeit(string $g): int {
		if (preg_match('/^(\d{4})(\d{2})(\d{2})(\d{2})(\d{2})(\d{2})(?:\.\d{1,9})?Z$/', $g, $m) !== 1) {
			throw new ZeitstempelFehler('format', 'zeit');
		}
		$t = gmmktime((int)$m[4], (int)$m[5], (int)$m[6], (int)$m[2], (int)$m[3], (int)$m[1]);
		if ($t === false) {
			throw new ZeitstempelFehler('format', 'zeit');
		}
		return $t;
	}

	/**
	 * Inhalt einer OID als Text. Die Teile dürfen beliebig groß sein (2.25.<UUID> hat 128 Bit), deshalb Rechnung mit
	 * Dezimalzeichenketten statt mit int; gmp und bcmath sind in Nextcloud nicht garantiert.
	 */
	public static function oidText(string $b): string {
		// Obergrenze gegen präparierte Antworten: so lange OIDs gibt es nicht
		if ($b === '' || strlen($b) > 128 || (ord($b[strlen($b) - 1]) & 0x80) !== 0) {
			return '';
		}
		$teile = [];
		$v = '0';
		for ($i = 0, $n = strlen($b); $i < $n; $i++) {
			$v = self::dezimalMalPlus($v, 128, ord($b[$i]) & 0x7f);
			if ((ord($b[$i]) & 0x80) === 0) {
				$teile[] = $v;
				$v = '0';
			}
		}
		// Die ersten beiden Teile stecken in einer Zahl: 40 * erster + zweiter, der erste ist höchstens 2
		$kopf = $teile[0] ?? '0';
		if (strlen($kopf) > 2 || (int)$kopf >= 80) {
			$teile[0] = '2.' . self::dezimalMinus($kopf, 80);
		} else {
			$teile[0] = intdiv((int)$kopf, 40) . '.' . ((int)$kopf % 40);
		}
		return implode('.', $teile);
	}

	/** $zahl * $faktor + $plus, Dezimalzeichenkette */
	private static function dezimalMalPlus(string $zahl, int $faktor, int $plus): string {
		$aus = '';
		$rest = $plus;
		for ($i = strlen($zahl) - 1; $i >= 0; $i--) {
			$x = (int)$zahl[$i] * $faktor + $rest;
			$aus = ($x % 10) . $aus;
			$rest = intdiv($x, 10);
		}
		return ltrim(($rest > 0 ? (string)$rest : '') . $aus, '0') ?: '0';
	}

	/** $zahl - $minus für $zahl >= $minus, Dezimalzeichenkette */
	private static function dezimalMinus(string $zahl, int $minus): string {
		$aus = '';
		for ($i = strlen($zahl) - 1; $i >= 0; $i--) {
			$x = (int)$zahl[$i] - $minus % 10;
			$minus = intdiv($minus, 10);
			if ($x < 0) {
				$x += 10;
				$minus++;
			}
			$aus = $x . $aus;
		}
		return ltrim($aus, '0') ?: '0';
	}

	/** @throws ZeitstempelFehler */
	private static function hashBytes(string $hex): string {
		if (preg_match('/^[0-9a-f]{64}$/', $hex) !== 1) {
			throw new ZeitstempelFehler('format', 'hash');
		}
		return (string)hex2bin($hex);
	}
}
