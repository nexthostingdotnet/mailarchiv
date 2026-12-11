<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.1.0 – erzeugt aus pakete/lizenz/php/InhaltAblage.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Lizenz;

use OCP\Files\IAppData;
use OCP\Files\NotFoundException;

/**
 * Ablage der Inhaltspakete im App-Datenordner (appdata_<id>/<app>/nh-inhalte/<paket>.json). Nur Bytes rein und raus;
 * geprüft wird beim Lesen immer neu (Inhalte).
 *
 * @psalm-api
 */
class InhaltAblage {
	public const ORDNER = 'nh-inhalte';

	public function __construct(
		private IAppData $appData,
	) {
	}

	public function lesen(string $paket): ?string {
		try {
			$text = $this->appData->getFolder(self::ORDNER)->getFile($paket . '.json')->getContent();
		} catch (NotFoundException|\RuntimeException) {
			return null;
		}
		return $text;
	}

	public function schreiben(string $paket, string $text): void {
		try {
			$ordner = $this->appData->getFolder(self::ORDNER);
		} catch (NotFoundException) {
			$ordner = $this->appData->newFolder(self::ORDNER);
		}
		try {
			$ordner->getFile($paket . '.json')->putContent($text);
		} catch (NotFoundException) {
			$ordner->newFile($paket . '.json', $text);
		}
	}

	/** Alles entfernen (Deinstallation). */
	public function allesLoeschen(): void {
		try {
			$this->appData->getFolder(self::ORDNER)->delete();
		} catch (NotFoundException|\RuntimeException) {
		}
	}
}
