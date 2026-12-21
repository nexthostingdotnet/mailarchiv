<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Mime;

/**
 * Zerlegt eine Mail (RFC 5322 / MIME) in einen MimeTeil-Baum. Mit festen Grenzen gegen MIME-Bomben:
 * höchstens 20 Ebenen, 2.000 Teile, Eingabe höchstens 40 MB (größere Mails: nur Kopfzeilen).
 * Kaputte Mails werfen keine Ausnahme, sondern ergeben einen möglichst sinnvollen Baum.
 */
final class MimeLeser {
	public const MAX_TIEFE = 20;
	public const MAX_TEILE = 2000;
	public const MAX_BYTES = 41943040;
	/** Bis zu dieser Größe wird ein nicht zerlegbarer multipart-Teil als Text gezeigt und indexiert */
	public const MAX_ROHTEXT = 4194304;
	/** Höchstens so viel vom Kopfblock auswerten (ein Teil ohne Leerzeile ist ganz Kopf) */
	public const MAX_KOPF = 1048576;

	private int $teile = 0;
	/**
	 * Bytes, die das Zerlegen noch kopieren darf. Jede Ebene (Abschnitte, eingebettete Mail) kopiert ihren Inhalt; tief
	 * verschachtelte Mails vervielfachten so den Speicher (Sicherheit-4, Klasse von Nr. 100c). Ist das Budget verbraucht,
	 * bleibt der Rest ein undurchsuchter Block statt weiter zerlegt zu werden.
	 */
	private int $budget;

	private function __construct(int $groesse) {
		$this->budget = max(8 * 1048576, 4 * $groesse);
	}

	public static function lesen(string $roh): MimeTeil {
		return (new self(strlen($roh)))->teil($roh, 0, '');
	}

	/** Nur Kopfzeilen (für sehr große Mails). */
	public static function nurKopf(string $anfang): MimeTeil {
		$t = new MimeTeil();
		[$kopf] = self::trennen($anfang);
		$t->kopf = self::kopfzeilen($kopf);
		return $t;
	}

	/** @return array{0: string, 1: string} */
	private static function trennen(string $roh): array {
		// Teil ohne Kopfzeilen (RFC 2046: leerer Kopf, dann CRLF): die Leerzeile gehört nicht zum Inhalt
		if (preg_match('/^\r?\n/', $roh, $m) === 1) {
			return ['', substr($roh, strlen($m[0]))];
		}
		if (preg_match('/\r?\n\r?\n/', $roh, $m, PREG_OFFSET_CAPTURE) === 1) {
			$pos = $m[0][1];
			return [substr($roh, 0, $pos), substr($roh, $pos + strlen($m[0][0]))];
		}
		// Nur Kopf oder nur Text: Beginnt es nicht wie eine Kopfzeile, ist alles Text
		if (preg_match('/^[!-9;-~]+:/', $roh) === 1) {
			return [$roh, ''];
		}
		return ['', $roh];
	}

	/** @return array<string, list<string>> */
	private static function kopfzeilen(string $kopf): array {
		$aus = [];
		// Erst kürzen, dann zerlegen: preg_split über 40 MB kurze Zeilen bräuchte ein Vielfaches an Speicher
		// (dieselbe Klasse wie Sicherheit-3 Nr. 71 im E-Rechnungs-Zerleger)
		$kopf = substr($kopf, 0, self::MAX_KOPF);
		$entfaltet = preg_replace('/\r?\n([ \t])/', '$1', $kopf) ?? $kopf;
		$n = 0;
		foreach (preg_split('/\r?\n/', $entfaltet) ?: [] as $z) {
			if (++$n > 1000) {
				break;
			}
			$pos = strpos($z, ':');
			if ($pos === false || $pos === 0) {
				continue;
			}
			$name = strtolower(trim(substr($z, 0, $pos)));
			if (preg_match('/^[!-9;-~]+$/', $name) !== 1) {
				continue;
			}
			$aus[$name][] = ltrim(substr($z, $pos + 1));
		}
		return $aus;
	}

	private function teil(string $roh, int $tiefe, string $pfad, string $vorgabeTyp = 'text/plain'): MimeTeil {
		$this->teile++;
		$this->budget -= strlen($roh);
		$t = new MimeTeil();
		[$kopf, $koerper] = self::trennen($roh);
		$t->kopf = self::kopfzeilen($kopf);
		$ct = $t->kopfRoh('content-type');
		if ($ct !== null) {
			[$typ, $param] = Zeichensatz::parameter($ct);
			$t->typ = preg_match('#^[a-z0-9!\#$&^_.+-]+/[a-z0-9!\#$&^_.+-]+$#', $typ) === 1 ? $typ : 'application/octet-stream';
			$t->param = $param;
		} else {
			$t->typ = $vorgabeTyp;
		}
		$cd = $t->kopfRoh('content-disposition');
		if ($cd !== null) {
			[$disp, $dparam] = Zeichensatz::parameter($cd);
			$t->disposition = in_array($disp, ['attachment', 'inline'], true) ? $disp : null;
			$t->dateiname = $dparam['filename'] ?? null;
		}
		if (($t->dateiname === null || $t->dateiname === '') && isset($t->param['name'])) {
			$t->dateiname = $t->param['name'];
		}
		if ($t->dateiname !== null) {
			$t->dateiname = self::dateiname($t->dateiname);
		}

		$grenze = $t->param['boundary'] ?? '';
		if (str_starts_with($t->typ, 'multipart/') && $grenze !== '' && $tiefe < self::MAX_TIEFE && $this->budget > strlen($koerper)) {
			$unterTyp = $t->typ === 'multipart/digest' ? 'message/rfc822' : 'text/plain';
			$nr = 0;
			foreach (self::abschnitte($koerper, $grenze) as $abschnitt) {
				if ($this->teile >= self::MAX_TEILE) {
					break;
				}
				$nr++;
				$t->teile[] = $this->teil($abschnitt, $tiefe + 1, $pfad === '' ? (string)$nr : $pfad . '.' . $nr, $unterTyp);
			}
			if ($t->teile === []) {
				$t->koerper = $koerper;
				self::alsText($t);
			}
			return $t;
		}
		$t->koerper = $koerper;
		self::alsText($t);
		if ($t->typ === 'message/rfc822' && $tiefe < self::MAX_TIEFE && $this->teile < self::MAX_TEILE && $this->budget > 2 * strlen($koerper)) {
			$innen = $t->inhalt();
			if ($innen !== '') {
				$t->nachricht = $this->teil($innen, $tiefe + 1, $pfad === '' ? '1' : $pfad . '.1');
			}
		}
		return $t;
	}

	/**
	 * multipart ohne gültige Grenze, zu tief oder zu groß verschachtelt: als Text behandeln (RFC 2045 5.2). Sonst erschiene
	 * die Mail leer und ihr Inhalt wäre weder für die Suche noch für einen Legal Hold nach Suchwort auffindbar.
	 */
	private static function alsText(MimeTeil $t): void {
		if (str_starts_with($t->typ, 'multipart/') && $t->koerper !== '' && strlen($t->koerper) <= self::MAX_ROHTEXT) {
			$t->typ = 'text/plain';
		}
	}

	/** @return list<string> */
	private static function abschnitte(string $koerper, string $grenze): array {
		// Ohne Zeilen-Array (große Anhänge hätten Hunderttausende Zeilen): Trennzeilen per strpos suchen.
		$trenn = '--' . $grenze;
		$aus = [];
		$start = null;
		$pos = 0;
		$len = strlen($koerper);
		while ($pos < $len && ($fund = strpos($koerper, $trenn, $pos)) !== false) {
			$zeilenanfang = $fund === 0 || $koerper[$fund - 1] === "\n";
			$nach = $fund + strlen($trenn);
			if (!$zeilenanfang) {
				$pos = $nach;
				continue;
			}
			$ende = substr($koerper, $nach, 2) === '--';
			$eol = strpos($koerper, "\n", $nach);
			$rest = $eol === false ? substr($koerper, $nach) : substr($koerper, $nach, $eol - $nach);
			$rest = rtrim($rest, "\r \t");
			if (!$ende && $rest !== '') {
				$pos = $nach;
				continue;
			}
			if ($start !== null) {
				$aus[] = self::ohneLetztenUmbruch(substr($koerper, $start, $fund - $start));
			}
			if ($ende) {
				return $aus;
			}
			$start = $eol === false ? $len : $eol + 1;
			$pos = $start;
		}
		if ($start !== null && $start < $len) {
			$aus[] = substr($koerper, $start);
		}
		return $aus;
	}

	private static function ohneLetztenUmbruch(string $s): string {
		if (str_ends_with($s, "\r\n")) {
			return substr($s, 0, -2);
		}
		if (str_ends_with($s, "\n")) {
			return substr($s, 0, -1);
		}
		return $s;
	}

	/** Dateinamen für Downloads unschädlich machen (keine Pfade, keine Steuerzeichen). */
	public static function dateiname(string $name): string {
		$name = str_replace(['/', '\\', "\0"], '_', $name);
		$name = preg_replace('/[\x00-\x1f\x7f]/u', '', $name) ?? '';
		$name = trim($name, " .\t");
		return mb_substr($name === '' ? 'anhang' : $name, 0, 200);
	}
}
