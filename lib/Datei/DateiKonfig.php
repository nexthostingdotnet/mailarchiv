<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Datei;

use OCA\MailArchiv\AppInfo\Application;
use OCP\IAppConfig;

/**
 * Einstellungen des Dateiarchivs (IAppConfig, feste Wertebereiche). Ändern dürfen nur volle Administratoren
 * (DateiVerwaltungController); wer hier eine Gruppe einträgt, gibt ihr Lesezugriff auf das ganze Dateiarchiv.
 */
class DateiKonfig {
	public const MAX_ORDNER = 20;
	public const MAX_MB_STANDARD = 512;
	public const MAX_MB_GRENZE = 4096;

	public function __construct(
		private IAppConfig $appConfig,
	) {
	}

	/** Gruppe mit Lese- und Ablagerecht im Dateiarchiv (neben den Archivverwaltern); leer = nur Verwalter */
	public function gruppe(): string {
		return $this->appConfig->getValueString(Application::APP_ID, 'datei_gruppe', '');
	}

	public function ankerAn(): bool {
		return $this->appConfig->getValueBool(Application::APP_ID, 'datei_anker_an', true);
	}

	/** Größte Datei in Bytes */
	public function maxGroesse(): int {
		$mb = $this->appConfig->getValueInt(Application::APP_ID, 'datei_max_mb', self::MAX_MB_STANDARD);
		return max(1, min(self::MAX_MB_GRENZE, $mb)) * 1024 * 1024;
	}

	/** @return array<string, int> Art => Jahre */
	public function jahre(): array {
		$roh = json_decode($this->appConfig->getValueString(Application::APP_ID, 'datei_jahre', ''), true);
		$aus = DateiArt::JAHRE;
		if (is_array($roh)) {
			foreach (DateiArt::ARTEN as $art) {
				if (isset($roh[$art]) && is_int($roh[$art]) && $roh[$art] >= 0 && $roh[$art] <= DateiArt::JAHRE_MAX) {
					$aus[$art] = $roh[$art];
				}
			}
		}
		return $aus;
	}

	/** @return list<array{nutzer: string, pfad: string, art: string}> Eingangsordner */
	public function ordner(): array {
		$roh = json_decode($this->appConfig->getValueString(Application::APP_ID, 'datei_ordner', ''), true);
		$aus = [];
		if (is_array($roh)) {
			foreach ($roh as $o) {
				$n = is_array($o) ? self::ordnerLesen($o) : null;
				if ($n !== null) {
					$aus[] = $n;
				}
			}
		}
		return array_slice($aus, 0, self::MAX_ORDNER);
	}

	/**
	 * Ein Eingangsordner aus der Eingabe, oder null. Pfad relativ zu den Dateien des Nutzers, ohne „..“, ohne
	 * Steuerzeichen, mit „/“ getrennt, ohne führenden und abschließenden Schrägstrich; leer = alle Dateien des Nutzers
	 * ist nicht erlaubt (zu breit).
	 *
	 * @param array<array-key, mixed> $o
	 * @return array{nutzer: string, pfad: string, art: string}|null
	 */
	public static function ordnerLesen(array $o): ?array {
		$nutzer = is_string($o['nutzer'] ?? null) ? trim($o['nutzer']) : '';
		$pfad = is_string($o['pfad'] ?? null) ? self::pfad($o['pfad']) : null;
		$art = is_string($o['art'] ?? null) ? $o['art'] : DateiArt::AUTO;
		if ($nutzer === '' || strlen($nutzer) > 64 || preg_match('/[\x00-\x1F\x7F\/]/', $nutzer) === 1 || $pfad === null || !DateiArt::gueltig($art)) {
			return null;
		}
		return ['nutzer' => $nutzer, 'pfad' => $pfad, 'art' => $art];
	}

	public static function pfad(string $p): ?string {
		$p = trim(str_replace('\\', '/', $p));
		if ($p === '' || strlen($p) > 500 || preg_match('/[\x00-\x1F\x7F]/', $p) === 1) {
			return null;
		}
		$teile = [];
		foreach (explode('/', $p) as $t) {
			if ($t === '' || $t === '.') {
				continue;
			}
			if ($t === '..') {
				return null;
			}
			$teile[] = $t;
		}
		return $teile === [] ? null : implode('/', $teile);
	}

	/** @return array<string, mixed> */
	public function alle(): array {
		return [
			'gruppe' => $this->gruppe(),
			'anker_an' => $this->ankerAn(),
			'max_mb' => intdiv($this->maxGroesse(), 1024 * 1024),
			'jahre' => $this->jahre(),
			'ordner' => $this->ordner(),
		];
	}

	/** Gruppe gelöscht: Ist sie die Dateiarchiv-Gruppe, wird die Einstellung geleert. @return bool war sie es? */
	public function gruppeEntfernt(string $gid): bool {
		if ($gid === '' || $this->gruppe() !== $gid) {
			return false;
		}
		$this->appConfig->setValueString(Application::APP_ID, 'datei_gruppe', '');
		return true;
	}

	/** Konto gelöscht: seine Eingangsordner entfernen. @return int Zahl entfernter Ordner */
	public function nutzerEntfernt(string $uid): int {
		$alle = $this->ordner();
		$bleiben = array_values(array_filter($alle, static fn (array $o): bool => $o['nutzer'] !== $uid));
		if (count($bleiben) !== count($alle)) {
			$this->appConfig->setValueString(Application::APP_ID, 'datei_ordner', (string)json_encode($bleiben, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
		}
		return count($alle) - count($bleiben);
	}

	/**
	 * @param array<array-key, mixed> $w
	 * @return list<string> Namen ungültiger Felder (dann wurde nichts gespeichert)
	 */
	public function setzen(array $w): array {
		$fehler = [];
		$neu = [];
		if (array_key_exists('gruppe', $w)) {
			$g = is_string($w['gruppe']) ? trim($w['gruppe']) : null;
			if ($g === null || strlen($g) > 64) {
				$fehler[] = 'gruppe';
			} else {
				$neu['datei_gruppe'] = $g;
			}
		}
		if (array_key_exists('anker_an', $w)) {
			if (!is_bool($w['anker_an'])) {
				$fehler[] = 'anker_an';
			} else {
				$neu['datei_anker_an'] = $w['anker_an'];
			}
		}
		if (array_key_exists('max_mb', $w)) {
			if (!is_int($w['max_mb']) || $w['max_mb'] < 1 || $w['max_mb'] > self::MAX_MB_GRENZE) {
				$fehler[] = 'max_mb';
			} else {
				$neu['datei_max_mb'] = $w['max_mb'];
			}
		}
		if (array_key_exists('jahre', $w)) {
			$j = is_array($w['jahre']) ? $w['jahre'] : null;
			$aus = [];
			foreach (DateiArt::ARTEN as $art) {
				$v = $j[$art] ?? DateiArt::JAHRE[$art];
				if (!is_int($v) || $v < 0 || $v > DateiArt::JAHRE_MAX) {
					$fehler[] = 'jahre';
					break;
				}
				$aus[$art] = $v;
			}
			$neu['datei_jahre'] = json_encode($aus);
		}
		if (array_key_exists('ordner', $w)) {
			$liste = is_array($w['ordner']) && array_is_list($w['ordner']) && count($w['ordner']) <= self::MAX_ORDNER ? $w['ordner'] : null;
			$aus = [];
			foreach ($liste ?? [] as $o) {
				$n = is_array($o) ? self::ordnerLesen($o) : null;
				if ($n === null) {
					$liste = null;
					break;
				}
				$aus[] = $n;
			}
			if ($liste === null) {
				$fehler[] = 'ordner';
			} else {
				$neu['datei_ordner'] = json_encode($aus, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
			}
		}
		if ($fehler !== []) {
			return $fehler;
		}
		foreach ($neu as $k => $v) {
			if (is_bool($v)) {
				$this->appConfig->setValueBool(Application::APP_ID, $k, $v);
			} elseif (is_int($v)) {
				$this->appConfig->setValueInt(Application::APP_ID, $k, $v);
			} else {
				$this->appConfig->setValueString(Application::APP_ID, $k, $v);
			}
		}
		return [];
	}
}
