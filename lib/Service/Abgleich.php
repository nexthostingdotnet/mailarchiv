<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Service;

/**
 * Abgleich Protokoll ↔ Mail-Tabelle in beide Richtungen (Teil der Integritätsprüfung):
 * - jede Mail-Zeile braucht genau einen Anlage-Eintrag („archiviert“/„importiert“/„bestand_uebernommen“) mit gleicher
 *   Prüfsumme,
 * - jeder Anlage-Eintrag braucht seine Zeile (gelöschte Mails bleiben als Grabstein stehen),
 * - gelöscht nur mit „geloescht“-Eintrag und umgekehrt,
 * - die Frist der Zeile ist die zuletzt protokollierte Frist (Anlage oder Klassenwechsel),
 * - Zähler: angelegt − gelöscht = Zahl der aktiven Zeilen.
 * So fällt auf, wenn jemand mit Datenbankzugriff eine Mail samt Datei entfernt, eine Mail unterschiebt oder eine Frist
 * verkürzt, ohne das Protokoll passend neu zu schreiben. Änderungen an alten Protokollzeilen selbst findet die
 * Kettenprüfung (täglich ganz, rollierend); wer die ganze Kette neu rechnet, fällt über die extern hinterlegten
 * Tagessiegel bzw. den Zeitanker auf.
 *
 * Arbeitet in einem Fenster von Mail-IDs [von, bis] mit gepackten Feldern (41 Byte je Mail statt PHP-Arrays), damit
 * auch große Bestände in den Speicher passen; der Aufrufer geht seitenweise über die IDs.
 */
final class Abgleich {
	public const ANLAGE = ['archiviert', 'importiert', 'bestand_uebernommen'];
	public const ARTEN = ['archiviert', 'importiert', 'bestand_uebernommen', 'klasse', 'geloescht', 'loeschung_abgebrochen'];
	public const MAX_FEHLER = 100;
	/** Größtes Fenster (Mail-IDs); 41 Byte je ID */
	public const MAX_FENSTER = 2_000_000;

	private const F_ANGELEGT = 1;
	private const F_GELOESCHT = 2;
	private const F_GESEHEN = 4;
	private const F_SHA_UNLESBAR = 8;
	private const F_FRIST = 16;
	/** Löschung bzw. Klassenwechsel vor dem Anlage-Eintrag: nur bei übernommenem Altbestand zulässig */
	private const F_LOESCH_VORAB = 32;
	private const F_KLASSE_VORAB = 64;

	private int $n;
	/** 32 Byte Prüfsumme je ID */
	private string $sha;
	/** 8 Byte Frist je ID (nur gültig mit F_FRIST) */
	private string $frist;
	/** 1 Byte Merker je ID */
	private string $merker;
	private int $angelegt = 0;
	private int $geloeschtZahl = 0;
	private int $aktiv = 0;
	private int $fehlerZahl = 0;
	/** @var list<array{art: string, mail: int}> */
	private array $fehler = [];

	/**
	 * @param int $bisId nur Mails bis zu dieser ID abgleichen (später angelegte gehören zum nächsten Lauf)
	 * @param int $vonId erste ID des Fensters
	 */
	public function __construct(
		private int $bisId,
		private int $vonId = 1,
	) {
		$this->n = max(0, $bisId - $vonId + 1);
		if ($this->n > self::MAX_FENSTER) {
			throw new \InvalidArgumentException('fenster');
		}
		$this->sha = str_repeat("\0", 32 * $this->n);
		$this->frist = str_repeat("\0", 8 * $this->n);
		$this->merker = str_repeat("\0", $this->n);
	}

	/** @param array<array-key, mixed> $daten */
	public function eintrag(string $art, ?string $bezug, array $daten): void {
		$id = $daten['mail'] ?? null;
		if (!is_int($id) || $id < $this->vonId || $id > $this->bisId) {
			return;
		}
		$i = $id - $this->vonId;
		$m = ord($this->merker[$i]);
		$frist = $daten['frist_bis'] ?? null;
		if (in_array($art, self::ANLAGE, true)) {
			if (($m & self::F_ANGELEGT) !== 0) {
				$this->fehler('doppelt', $id);
				return;
			}
			$bestand = $art === 'bestand_uebernommen';
			if (!$bestand && ($m & self::F_LOESCH_VORAB) !== 0) {
				$this->fehler('loeschung_ohne_anlage', $id);
			}
			if (!$bestand && ($m & self::F_KLASSE_VORAB) !== 0) {
				$this->fehler('klasse_ohne_anlage', $id);
			}
			$bin = is_string($bezug) && preg_match('/^[0-9a-f]{64}$/D', $bezug) === 1 ? hex2bin($bezug) : false;
			if ($bin === false) {
				$m |= self::F_SHA_UNLESBAR;
			} else {
				$this->schreibe($this->sha, 32 * $i, $bin);
			}
			$m |= self::F_ANGELEGT;
			$m = $this->fristSetzen($i, $m, $frist);
			$this->angelegt++;
			// Übernommener Altbestand (Version 0.4.0) kann schon gelöscht sein, auch mit älterem Löscheintrag
			if ($bestand && (($daten['geloescht'] ?? false) === true || ($m & self::F_LOESCH_VORAB) !== 0)) {
				$m |= self::F_GELOESCHT;
				$this->geloeschtZahl++;
			}
			$m &= ~(self::F_LOESCH_VORAB | self::F_KLASSE_VORAB);
		} elseif ($art === 'klasse') {
			if (($m & self::F_ANGELEGT) === 0) {
				// Vielleicht Altbestand, dessen Übernahme-Eintrag später kommt; sonst meldet ergebnis() den Fehler
				$this->merker[$i] = chr($m | self::F_KLASSE_VORAB);
				return;
			}
			$m = $this->fristSetzen($i, $m, $frist);
		} elseif ($art === 'geloescht') {
			if (($m & self::F_ANGELEGT) === 0 && ($m & self::F_LOESCH_VORAB) === 0) {
				$this->merker[$i] = chr($m | self::F_LOESCH_VORAB);
				return;
			}
			if (($m & self::F_ANGELEGT) === 0 || ($m & self::F_GELOESCHT) !== 0) {
				$this->fehler('loeschung_ohne_anlage', $id);
				return;
			}
			$m |= self::F_GELOESCHT;
			$this->geloeschtZahl++;
		} elseif ($art === 'loeschung_abgebrochen') {
			// Löschung protokolliert, aber nicht ausgeführt (Hold dazwischen): zählt nicht
			if (($m & self::F_GELOESCHT) === 0) {
				$this->fehler('abbruch_ohne_loeschung', $id);
				return;
			}
			$m &= ~self::F_GELOESCHT;
			$this->geloeschtZahl--;
		}
		$this->merker[$i] = chr($m);
	}

	public function zeile(int $id, string $sha, ?int $frist, bool $geloescht): void {
		if ($id < $this->vonId || $id > $this->bisId) {
			return;
		}
		$i = $id - $this->vonId;
		$m = ord($this->merker[$i]);
		$this->merker[$i] = chr($m | self::F_GESEHEN);
		if (!$geloescht) {
			$this->aktiv++;
		}
		if (($m & self::F_ANGELEGT) === 0) {
			$this->fehler('ohne_protokoll', $id);
			return;
		}
		$bin = preg_match('/^[0-9a-f]{64}$/D', $sha) === 1 ? hex2bin($sha) : false;
		if (($m & self::F_SHA_UNLESBAR) !== 0 || $bin === false || !hash_equals(substr($this->sha, 32 * $i, 32), $bin)) {
			$this->fehler('pruefsumme', $id);
		}
		$protokolliertGeloescht = ($m & self::F_GELOESCHT) !== 0;
		if ($geloescht !== $protokolliertGeloescht) {
			$this->fehler($geloescht ? 'geloescht_ohne_protokoll' : 'loeschung_nicht_ausgefuehrt', $id);
		} elseif (!$geloescht && $frist !== $this->fristLesen($i, $m)) {
			$this->fehler('frist', $id);
		}
	}

	/** @return array{ok: bool, angelegt: int, geloescht: int, aktiv: int, fehler_zahl: int, fehler: list<array{art: string, mail: int}>} */
	public function ergebnis(): array {
		for ($i = 0; $i < $this->n; $i++) {
			$m = ord($this->merker[$i]);
			if (($m & self::F_ANGELEGT) !== 0 && ($m & self::F_GESEHEN) === 0) {
				$this->fehler('zeile_fehlt', $i + $this->vonId);
			}
			if (($m & self::F_LOESCH_VORAB) !== 0) {
				$this->fehler('loeschung_ohne_anlage', $i + $this->vonId);
			}
			if (($m & self::F_KLASSE_VORAB) !== 0) {
				$this->fehler('klasse_ohne_anlage', $i + $this->vonId);
			}
		}
		if ($this->angelegt - $this->geloeschtZahl !== $this->aktiv && $this->fehlerZahl === 0) {
			$this->fehler('zaehler', 0);
		}
		return [
			'ok' => $this->fehlerZahl === 0,
			'angelegt' => $this->angelegt,
			'geloescht' => $this->geloeschtZahl,
			'aktiv' => $this->aktiv,
			'fehler_zahl' => $this->fehlerZahl,
			'fehler' => $this->fehler,
		];
	}

	private function fristSetzen(int $i, int $m, mixed $frist): int {
		if (is_int($frist)) {
			$this->schreibe($this->frist, 8 * $i, pack('q', $frist));
			return $m | self::F_FRIST;
		}
		return $m & ~self::F_FRIST;
	}

	private function fristLesen(int $i, int $m): ?int {
		if (($m & self::F_FRIST) === 0) {
			return null;
		}
		$w = unpack('q', substr($this->frist, 8 * $i, 8));
		return is_array($w) && is_int($w[1] ?? null) ? $w[1] : null;
	}

	private function fehler(string $art, int $mail): void {
		$this->fehlerZahl++;
		if (count($this->fehler) < self::MAX_FEHLER) {
			$this->fehler[] = ['art' => $art, 'mail' => $mail];
		}
	}

	/** Bytes an Ort und Stelle ersetzen (substr_replace würde den ganzen Puffer kopieren) */
	private function schreibe(string &$puffer, int $ab, string $bytes): void {
		$l = strlen($bytes);
		for ($k = 0; $k < $l; $k++) {
			$puffer[$ab + $k] = $bytes[$k];
		}
	}
}
