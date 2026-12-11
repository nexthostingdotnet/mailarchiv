<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.1.0 – erzeugt aus pakete/lizenz/php/InstanzQuelle.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Lizenz;

use OCP\IConfig;

/**
 * Rechnet die Kennungen dieser Nextcloud jedes Mal frisch aus den Systemeinstellungen (instanceid, overwrite.cli.url,
 * trusted_domains). Lizenz prüft gespeicherte Antworten IMMER gegen diesen frischen Wert, nie gegen einen gespeicherten:
 * Eine in eine andere Nextcloud kopierte Antwort passt dort nicht (Prüfung LIZENZ-1, Befund 1).
 *
 * @psalm-api
 */
class InstanzQuelle {
	public function __construct(
		private IConfig $config,
	) {
	}

	public function aktuell(): Instanz {
		return Instanz::berechnen(
			$this->config->getSystemValueString('instanceid', ''),
			$this->config->getSystemValueString('overwrite.cli.url', ''),
			(array)$this->config->getSystemValue('trusted_domains', []),
			// Geheimnis der Nextcloud (config.php „secret“): fließt nur als HMAC in die Kennung, wird nie gesendet (Befund 60)
			$this->config->getSystemValueString('secret', ''),
		);
	}
}
