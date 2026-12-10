<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Export;

/**
 * Schreibt ein ZIP als Datenstrom (ohne Kompression, „stored“), Namen in UTF-8, ZIP64 wenn nötig.
 * Die Mails werden unverändert Byte für Byte abgelegt, damit ihre SHA-256 im Export dieselbe bleibt.
 * Kein Zurückspulen: Für Dateien rechnet der Schreiber CRC32 in einem ersten Lesedurchgang (die Quelle wird zweimal
 * geöffnet) und schreibt danach vollständige lokale Köpfe ohne Datendeskriptor – das lesen alle gängigen Programme.
 */
final class ZipSchreiber {
	private const MAX32 = 0xFFFFFFFF;

	/** @var callable(string): void */
	private $senke;
	private int $position = 0;
	/** @var list<array{name: string, crc: int, groesse: int, offset: int, zeit: int, datum: int}> */
	private array $eintraege = [];
	private bool $fertig = false;

	/** @param callable(string): void $senke */
	public function __construct(callable $senke) {
		$this->senke = $senke;
	}

	private function schreiben(string $daten): void {
		($this->senke)($daten);
		$this->position += strlen($daten);
	}

	public function text(string $name, string $inhalt, ?int $zeit = null): void {
		$crc = (int)hexdec(hash('crc32b', $inhalt));
		$this->kopf($name, $crc, strlen($inhalt), $zeit ?? time());
		$this->schreiben($inhalt);
	}

	/**
	 * @param callable(): resource $oeffnen liefert jedes Mal einen frischen Lesestrom derselben Daten
	 */
	public function datei(string $name, callable $oeffnen, ?int $zeit = null): void {
		$s = $oeffnen();
		$ctx = hash_init('crc32b');
		$groesse = 0;
		while (!feof($s)) {
			$b = fread($s, 1048576);
			if ($b === false) {
				break;
			}
			hash_update($ctx, $b);
			$groesse += strlen($b);
		}
		fclose($s);
		$this->kopf($name, (int)hexdec(hash_final($ctx)), $groesse, $zeit ?? time());
		$s = $oeffnen();
		$geschrieben = 0;
		while (!feof($s)) {
			$b = fread($s, 1048576);
			if ($b === false || $b === '') {
				break;
			}
			$geschrieben += strlen($b);
			$this->schreiben($b);
		}
		fclose($s);
		if ($geschrieben !== $groesse) {
			throw new \RuntimeException('zip_quelle_veraendert');
		}
	}

	private function kopf(string $name, int $crc, int $groesse, int $zeit): void {
		if ($this->fertig) {
			throw new \LogicException('zip_fertig');
		}
		$name = self::name($name);
		[$dosZeit, $dosDatum] = self::dos($zeit);
		$zip64 = $groesse >= self::MAX32;
		$extra = $zip64 ? pack('vvPP', 0x0001, 16, $groesse, $groesse) : '';
		$offset = $this->position;
		$this->schreiben(pack('VvvvvvVVVvv', 0x04034b50, $zip64 ? 45 : 20, 0x0800, 0, $dosZeit, $dosDatum, $crc,
			$zip64 ? self::MAX32 : $groesse, $zip64 ? self::MAX32 : $groesse, strlen($name), strlen($extra)) . $name . $extra);
		$this->eintraege[] = ['name' => $name, 'crc' => $crc, 'groesse' => $groesse, 'offset' => $offset, 'zeit' => $dosZeit, 'datum' => $dosDatum];
	}

	public function abschliessen(): void {
		if ($this->fertig) {
			return;
		}
		$this->fertig = true;
		$cdStart = $this->position;
		foreach ($this->eintraege as $e) {
			$grossG = $e['groesse'] >= self::MAX32;
			$grossO = $e['offset'] >= self::MAX32;
			$extra = '';
			if ($grossG || $grossO) {
				$felder = ($grossG ? pack('PP', $e['groesse'], $e['groesse']) : '') . ($grossO ? pack('P', $e['offset']) : '');
				$extra = pack('vv', 0x0001, strlen($felder)) . $felder;
			}
			$v = ($grossG || $grossO) ? 45 : 20;
			$this->schreiben(pack('VvvvvvvVVVvvvvvVV', 0x02014b50, (3 << 8) | $v, $v, 0x0800, 0, $e['zeit'], $e['datum'], $e['crc'],
				$grossG ? self::MAX32 : $e['groesse'], $grossG ? self::MAX32 : $e['groesse'], strlen($e['name']), strlen($extra), 0, 0, 0,
				0100644 << 16, $grossO ? self::MAX32 : $e['offset']) . $e['name'] . $extra);
		}
		$cdGroesse = $this->position - $cdStart;
		$anzahl = count($this->eintraege);
		if ($anzahl >= 0xFFFF || $cdStart >= self::MAX32 || $cdGroesse >= self::MAX32) {
			$z64 = $this->position;
			$this->schreiben(pack('VPvvVVPPPP', 0x06064b50, 44, 45, 45, 0, 0, $anzahl, $anzahl, $cdGroesse, $cdStart));
			$this->schreiben(pack('VVPV', 0x07064b50, 0, $z64, 1));
		}
		$this->schreiben(pack('VvvvvVVv', 0x06054b50, 0, 0, min($anzahl, 0xFFFF), min($anzahl, 0xFFFF),
			min($cdGroesse, self::MAX32), min($cdStart, self::MAX32), 0));
	}

	/** Pfad im ZIP: nur Vorwärtsschrägstriche, keine „..“, keine absoluten Pfade, keine Steuerzeichen. */
	public static function name(string $name): string {
		$teile = [];
		foreach (explode('/', str_replace('\\', '/', $name)) as $t) {
			$t = preg_replace('/[\x00-\x1f\x7f:*?"<>|]/u', '_', $t) ?? '';
			if ($t === '' || $t === '.' || $t === '..') {
				continue;
			}
			$teile[] = mb_substr($t, 0, 120);
		}
		return $teile === [] ? 'datei' : implode('/', $teile);
	}

	/** @return array{0: int, 1: int} */
	private static function dos(int $zeit): array {
		$d = getdate(max($zeit, 315532800));
		return [
			($d['hours'] << 11) | ($d['minutes'] << 5) | intdiv($d['seconds'], 2),
			(($d['year'] - 1980) << 9) | ($d['mon'] << 5) | $d['mday'],
		];
	}
}
