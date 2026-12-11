<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Speicher;

use OCP\Files\IAppData;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFile;
use OCP\Files\SimpleFS\ISimpleFolder;

/**
 * Mails in den App-Daten der Nextcloud: eml/<erste 3 Hex>/<sha256>.eml (4.096 Unterordner).
 * Nicht in Nutzer-Dateien, weil dort jeder Besitzer per WebDAV ändern oder löschen könnte.
 */
class AppDataSpeicher implements Speicher {
	/** Erst nach so vielen Sekunden gilt eine unvollständige Datei als Rest eines abgebrochenen Laufs. */
	public const REST_NACH = 3600;
	/** Ordner und Endung in den App-Daten (DateiSpeicher: dat/…/<sha>.bin für das Dateiarchiv) */
	protected const ORDNER = 'eml';
	protected const ENDUNG = '.eml';

	public function __construct(
		private IAppData $appData,
	) {
	}

	#[\Override]
	public function art(): string {
		return 'appdata';
	}

	public static function schluesselFuer(string $sha256): string {
		if (preg_match('/^[0-9a-f]{64}$/', $sha256) !== 1) {
			throw new \InvalidArgumentException('sha256');
		}
		return static::ORDNER . '/' . substr($sha256, 0, 3) . '/' . $sha256 . static::ENDUNG;
	}

	/** @return array{0: string, 1: string} */
	private function teile(string $schluessel): array {
		if (preg_match('#^' . static::ORDNER . '/([0-9a-f]{3})/([0-9a-f]{64})' . preg_quote(static::ENDUNG, '#') . '$#', $schluessel, $m) !== 1) {
			throw new \InvalidArgumentException('schluessel');
		}
		return [static::ORDNER . '/' . $m[1], $m[2] . static::ENDUNG];
	}

	private function ordner(string $pfad, bool $anlegen): ISimpleFolder {
		try {
			return $this->appData->getFolder($pfad);
		} catch (NotFoundException $e) {
			if (!$anlegen) {
				throw $e;
			}
			return $this->appData->newFolder($pfad);
		}
	}

	private function datei(string $schluessel): ISimpleFile {
		[$ordner, $name] = $this->teile($schluessel);
		return $this->ordner($ordner, false)->getFile($name);
	}

	#[\Override]
	public function schreiben($strom, string $sha256, int $groesse): string {
		$schluessel = self::schluesselFuer($sha256);
		[$ordner, $name] = $this->teile($schluessel);
		$o = $this->ordner($ordner, true);
		if ($o->fileExists($name)) {
			$vorhanden = $o->getFile($name);
			if ((int)$vorhanden->getSize() === $groesse && $this->pruefsumme($vorhanden) === $sha256) {
				return $schluessel;
			}
			// Abweichen kann nur ein Rest eines abgebrochenen Schreibvorgangs (der Aufrufer schreibt nur, wenn noch keine
			// Mail mit dieser Prüfsumme in der Datenbank steht) – oder ein zweiter Lauf schreibt dieselbe Mail gerade.
			// Eine junge Datei wird deshalb nie gelöscht: dieser Lauf bricht ab und versucht es später wieder.
			if ($vorhanden->getMTime() > time() - self::REST_NACH) {
				throw new SpeicherFehler('belegt');
			}
			$vorhanden->delete();
		}
		$datei = $o->newFile($name);
		$datei->putContent($strom);
		if ((int)$datei->getSize() !== $groesse || $this->pruefsumme($datei) !== $sha256) {
			$datei->delete();
			throw new SpeicherFehler('pruefsumme');
		}
		return $schluessel;
	}

	private function pruefsumme(ISimpleFile $datei): string {
		$lesen = $datei->read();
		if (!is_resource($lesen)) {
			return '';
		}
		$ctx = hash_init('sha256');
		hash_update_stream($ctx, $lesen);
		fclose($lesen);
		return hash_final($ctx);
	}

	#[\Override]
	public function lesen(string $schluessel) {
		try {
			$r = $this->datei($schluessel)->read();
		} catch (NotFoundException $e) {
			throw new SpeicherFehler('fehlt', 0, $e);
		}
		if (!is_resource($r)) {
			throw new SpeicherFehler('nicht_lesbar');
		}
		return $r;
	}

	#[\Override]
	public function vorhanden(string $schluessel): bool {
		try {
			$this->datei($schluessel);
			return true;
		} catch (NotFoundException) {
			return false;
		}
	}

	#[\Override]
	public function groesse(string $schluessel): ?int {
		try {
			return (int)$this->datei($schluessel)->getSize();
		} catch (NotFoundException) {
			return null;
		}
	}

	#[\Override]
	public function loeschen(string $schluessel): void {
		try {
			$this->datei($schluessel)->delete();
		} catch (NotFoundException) {
		}
	}
}
