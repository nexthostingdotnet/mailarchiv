<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Zeitstempel;

/**
 * Kleinster DER-Leser und -Schreiber für RFC 3161 (TimeStampReq bauen, TimeStampResp und TSTInfo lesen). Liest nur
 * definite Längen (DER), höchstens vier Längenbytes und nie über das Ende der Eingabe hinaus; alles andere ist
 * ZeitstempelFehler('format').
 */
final class Der {
	public const SEQUENCE = 0x30;
	public const INTEGER = 0x02;
	public const OCTET_STRING = 0x04;
	public const NULL = 0x05;
	public const OID = 0x06;
	public const BOOLEAN = 0x01;
	public const GENERALIZED_TIME = 0x18;

	/** OID 2.16.840.1.101.3.4.2.1 (SHA-256) */
	public const OID_SHA256 = "\x60\x86\x48\x01\x65\x03\x04\x02\x01";
	/** OID 1.2.840.113549.1.7.2 (signedData) */
	public const OID_SIGNED_DATA = "\x2a\x86\x48\x86\xf7\x0d\x01\x07\x02";
	/** OID 1.2.840.113549.1.9.16.1.4 (id-ct-TSTInfo) */
	public const OID_TST_INFO = "\x2a\x86\x48\x86\xf7\x0d\x01\x09\x10\x01\x04";

	/**
	 * Ein Element an Stelle $o lesen.
	 *
	 * @return array{tag: int, start: int, ende: int, wert: string} start/ende: Inhalt; nächstes Element beginnt bei ende
	 * @throws ZeitstempelFehler
	 */
	public static function lesen(string $d, int $o, ?int $grenze = null): array {
		$grenze ??= strlen($d);
		if ($o + 2 > $grenze) {
			throw new ZeitstempelFehler('format');
		}
		$tag = ord($d[$o]);
		$l = ord($d[$o + 1]);
		$kopf = 2;
		if ($l & 0x80) {
			$n = $l & 0x7f;
			if ($n === 0 || $n > 4 || $o + 2 + $n > $grenze) {
				throw new ZeitstempelFehler('format');
			}
			$l = 0;
			for ($i = 0; $i < $n; $i++) {
				$l = ($l << 8) | ord($d[$o + 2 + $i]);
			}
			$kopf += $n;
		}
		$start = $o + $kopf;
		$ende = $start + $l;
		if ($ende > $grenze) {
			throw new ZeitstempelFehler('format');
		}
		return ['tag' => $tag, 'start' => $start, 'ende' => $ende, 'wert' => substr($d, $start, $l)];
	}

	/**
	 * Alle direkten Kinder eines zusammengesetzten Elements.
	 *
	 * @return list<array{tag: int, start: int, ende: int, wert: string, roh: string}>
	 * @throws ZeitstempelFehler
	 */
	public static function kinder(string $inhalt): array {
		$aus = [];
		$o = 0;
		$n = strlen($inhalt);
		while ($o < $n) {
			$e = self::lesen($inhalt, $o);
			$aus[] = $e + ['roh' => substr($inhalt, $o, $e['ende'] - $o)];
			$o = $e['ende'];
			if (count($aus) > 64) {
				throw new ZeitstempelFehler('format');
			}
		}
		return $aus;
	}

	public static function element(int $tag, string $inhalt): string {
		$l = strlen($inhalt);
		if ($l < 0x80) {
			return chr($tag) . chr($l) . $inhalt;
		}
		$b = ltrim(pack('N', $l), "\0");
		return chr($tag) . chr(0x80 | strlen($b)) . $b . $inhalt;
	}

	/** Positive Ganzzahl aus Bytes (führendes Nullbyte, wenn das oberste Bit gesetzt ist) */
	public static function ganzzahl(string $bytes): string {
		$bytes = ltrim($bytes, "\0");
		if ($bytes === '') {
			$bytes = "\0";
		} elseif (ord($bytes[0]) & 0x80) {
			$bytes = "\0" . $bytes;
		}
		return self::element(self::INTEGER, $bytes);
	}

	/** Inhalt einer INTEGER als Hex ohne führende Nullen (Seriennummer, Nonce) */
	public static function hex(string $wert): string {
		$h = ltrim(bin2hex($wert), '0');
		return $h === '' ? '0' : $h;
	}
}
