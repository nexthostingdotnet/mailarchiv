<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Service;

use OCP\Files\IAppData;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFolder;

/**
 * Kleine signierte Merker außerhalb der Datenbank, in den App-Daten (Ordner „integritaet“). Wer nur in die Datenbank
 * schreiben kann, kann sie weder ändern noch löschen; wer zusätzlich die config.php hat, könnte sie neu signieren.
 *
 * - kette-hoch.json: Hochwasser der Kette (höchste je gesehene seq und ihr Hash), Sicherheit-4 Rest von 18.
 * - signiert.json: bis zu welcher seq die einmalige Erst-Signatur reicht und ob sie fertig ist (Sicherheit-5 Nr. 109).
 *   Steht er auf „fertig“, signiert die Migration nie wieder etwas.
 *
 * Dateien über 4 KB werden nicht gelesen (kein Speicherhebel). Lesen gibt null zurück, wenn die Datei fehlt, und false,
 * wenn sie kaputt oder falsch signiert ist.
 */
class Merker {
	public const HOCH = 'kette-hoch.json';
	public const SIGNIERT = 'signiert.json';

	public function __construct(
		private IAppData $appData,
		private Signatur $signatur,
	) {
	}

	/** @return array{seq: int, hash: string}|false|null */
	public function hochwasser(bool $signaturPruefen = true): array|false|null {
		$j = $this->roh(self::HOCH);
		if ($j === null || $j === false) {
			return $j;
		}
		if (!is_int($j['seq'] ?? null) || !is_string($j['hash'] ?? null) || !is_string($j['sig'] ?? null)
			|| ($signaturPruefen && !$this->signatur->passt($j['sig'], $j['seq'] . '|' . $j['hash']))) {
			return false;
		}
		return ['seq' => $j['seq'], 'hash' => $j['hash']];
	}

	public function hochwasserSetzen(int $seq, string $hash): void {
		$this->schreiben(self::HOCH, ['seq' => $seq, 'hash' => $hash, 'sig' => $this->signatur->von($seq . '|' . $hash)]);
	}

	/** @return array{bis: int, hash: string, fertig: bool}|false|null */
	public function signiert(): array|false|null {
		$j = $this->roh(self::SIGNIERT);
		if ($j === null || $j === false) {
			return $j;
		}
		if (!is_int($j['bis'] ?? null) || !is_string($j['hash'] ?? null) || !is_bool($j['fertig'] ?? null) || !is_string($j['sig'] ?? null)
			|| !$this->signatur->passt($j['sig'], self::signiertText($j['bis'], $j['hash'], $j['fertig']))) {
			return false;
		}
		return ['bis' => $j['bis'], 'hash' => $j['hash'], 'fertig' => $j['fertig']];
	}

	public function signiertSetzen(int $bis, string $hash, bool $fertig): void {
		$this->schreiben(self::SIGNIERT, ['bis' => $bis, 'hash' => $hash, 'fertig' => $fertig,
			'sig' => $this->signatur->von(self::signiertText($bis, $hash, $fertig))]);
	}

	private static function signiertText(int $bis, string $hash, bool $fertig): string {
		return 'signiert|' . $bis . '|' . $hash . '|' . ($fertig ? '1' : '0');
	}

	/** @return array<array-key, mixed>|false|null */
	private function roh(string $name): array|false|null {
		$ordner = $this->ordner();
		if (!$ordner->fileExists($name)) {
			return null;
		}
		$f = $ordner->getFile($name);
		if ($f->getSize() > 4096) {
			return false;
		}
		$j = json_decode($f->getContent(), true);
		return is_array($j) ? $j : false;
	}

	/** @param array<string, mixed> $daten */
	private function schreiben(string $name, array $daten): void {
		$inhalt = json_encode($daten, JSON_THROW_ON_ERROR);
		$ordner = $this->ordner();
		if ($ordner->fileExists($name)) {
			$ordner->getFile($name)->putContent($inhalt);
		} else {
			$ordner->newFile($name, $inhalt);
		}
	}

	private function ordner(): ISimpleFolder {
		try {
			return $this->appData->getFolder('integritaet');
		} catch (NotFoundException) {
			return $this->appData->newFolder('integritaet');
		}
	}
}
