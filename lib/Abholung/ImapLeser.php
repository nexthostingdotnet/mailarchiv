<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Abholung;

/**
 * Zerlegt eine vollständige IMAP-Antwort (Zeilen samt eingebetteter Literale) in Token:
 * Atome und Zeichenketten als string, Klammerlisten als array, NIL als null.
 * Atome dürfen eckige Klammern mit Leerzeichen enthalten (BODY[HEADER.FIELDS (MESSAGE-ID)], [UIDVALIDITY 5]).
 */
final class ImapLeser {
	private int $pos = 0;
	private int $laenge;

	public function __construct(
		private string $text,
	) {
		$this->laenge = strlen($text);
	}

	/** @return list<string|array|null> */
	public static function zerlegen(string $text): array {
		$l = new self(rtrim($text, "\r\n"));
		return $l->liste(false);
	}

	/** @return list<string|array|null> */
	private function liste(bool $inKlammer): array {
		$aus = [];
		while ($this->pos < $this->laenge) {
			$c = $this->text[$this->pos];
			if ($c === ' ' || $c === "\r" || $c === "\n") {
				$this->pos++;
				continue;
			}
			if ($c === ')') {
				$this->pos++;
				if ($inKlammer) {
					return $aus;
				}
				continue;
			}
			if ($c === '(') {
				$this->pos++;
				$aus[] = $this->liste(true);
				continue;
			}
			if ($c === '"') {
				$aus[] = $this->zitat();
				continue;
			}
			if ($c === '{' && preg_match('/\G\{(\d+)\+?\}\r\n/', $this->text, $m, 0, $this->pos) === 1) {
				$n = (int)$m[1];
				$this->pos += strlen($m[0]);
				$aus[] = substr($this->text, $this->pos, $n);
				$this->pos += $n;
				continue;
			}
			$atom = $this->atom();
			$aus[] = strtoupper($atom) === 'NIL' ? null : $atom;
		}
		return $aus;
	}

	private function zitat(): string {
		$this->pos++;
		$aus = '';
		while ($this->pos < $this->laenge) {
			$c = $this->text[$this->pos++];
			if ($c === '\\' && $this->pos < $this->laenge) {
				$aus .= $this->text[$this->pos++];
				continue;
			}
			if ($c === '"') {
				return $aus;
			}
			$aus .= $c;
		}
		return $aus;
	}

	private function atom(): string {
		$aus = '';
		$tiefe = 0;
		while ($this->pos < $this->laenge) {
			$c = $this->text[$this->pos];
			if ($c === '[') {
				$tiefe++;
			} elseif ($c === ']') {
				$tiefe = max(0, $tiefe - 1);
			} elseif ($tiefe === 0 && ($c === ' ' || $c === '(' || $c === ')' || $c === "\r" || $c === "\n" || $c === '"')) {
				break;
			}
			$aus .= $c;
			$this->pos++;
		}
		if ($aus === '') {
			$this->pos++;
		}
		return $aus;
	}

	/**
	 * Paare einer FETCH-Liste (UID 5 RFC822.SIZE 12 …) als Wörterbuch mit großgeschriebenen Schlüsseln.
	 *
	 * @param array<array-key, mixed> $liste
	 * @return array<string, mixed>
	 */
	public static function paare(array $liste): array {
		$aus = [];
		$werte = array_values($liste);
		for ($i = 0; $i + 1 < count($werte); $i += 2) {
			if (is_string($werte[$i])) {
				$aus[strtoupper($werte[$i])] = $werte[$i + 1];
			}
		}
		return $aus;
	}

	/** INTERNALDATE "17-Jul-1996 02:44:25 -0700" → Unix-Zeit */
	public static function datum(mixed $wert): ?int {
		if (!is_string($wert)) {
			return null;
		}
		$d = \DateTimeImmutable::createFromFormat('d-M-Y H:i:s O', trim($wert));
		if ($d === false) {
			$t = strtotime($wert);
			return $t === false ? null : $t;
		}
		return $d->getTimestamp();
	}

	/** Mailbox-Namen (modifiziertes UTF-7) für die Anzeige. */
	public static function ordnerAnzeige(string $roh): string {
		if (!str_contains($roh, '&')) {
			return $roh;
		}
		$d = @mb_convert_encoding($roh, 'UTF-8', 'UTF7-IMAP');
		return is_string($d) && $d !== '' ? $d : $roh;
	}
}
