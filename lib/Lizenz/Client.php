<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.1.0 – erzeugt aus pakete/lizenz/php/Client.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Lizenz;

use OCP\Http\Client\IClientService;
use OCP\IConfig;

/**
 * HTTP zum Lizenzserver. Kennt nur die Endpunkte unten, nur POST mit JSON, Zeitlimit 10 s, keine Weiterleitungen,
 * TLS-Prüfung und Proxy wie in der Nextcloud eingestellt, Antwort höchstens 8 KB (inhalt: 1 MiB).
 * Wird ausschließlich von LizenzDienst, Inhalte, Anker und (nur mit Opt-in) Statistik aufgerufen – nie beim normalen
 * Seitenaufruf.
 *
 * @psalm-api
 */
class Client {
	/** statistik: nur mit Opt-in des Admins (Statistik.php), sonst nie */
	public const ENDPUNKTE = ['pruefen', 'test', 'umzug', 'freigeben', 'statistik', 'anker', 'inhalt'];

	public function __construct(
		private IClientService $clientService,
		private IConfig $config,
	) {
	}

	/** Basisadresse; nur config.php ('nh_lizenz' => ['test_url' => …]) kann sie ändern. */
	public function basis(): string {
		$test = $this->testUrl();
		return $test !== null ? $test . '/api/v1/' : Paket::SERVER;
	}

	/** Host, an den gesendet wird (für den Kasten „Was gesendet wird“). */
	public function zielHost(): string {
		return (string)parse_url($this->basis(), PHP_URL_HOST);
	}

	public function testUrl(): ?string {
		if (!Paket::testmodus()) {
			return null;
		}
		$nh = (array)$this->config->getSystemValue('nh_lizenz', []);
		$url = isset($nh['test_url']) && is_string($nh['test_url']) ? $nh['test_url'] : '';
		if (preg_match('#^https?://[A-Za-z0-9.\-\[\]:]+(/[A-Za-z0-9._~/-]*)?$#D', $url) !== 1) {
			return null;
		}
		return rtrim($url, '/');
	}

	/**
	 * @param array<string, mixed> $felder
	 * @return array<array-key, mixed> dekodiertes JSON einer HTTP-200-Antwort
	 * @throws LizenzFehler netz, server_429, server_5xx, server_antwort
	 */
	public function senden(string $endpunkt, #[\SensitiveParameter] array $felder): array {
		if (!in_array($endpunkt, self::ENDPUNKTE, true)) {
			throw new \InvalidArgumentException('unbekannter Endpunkt');
		}
		$optionen = [
			'body' => json_encode($felder, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
			'headers' => [
				'Content-Type' => 'application/json',
				'Accept' => 'application/json',
				'User-Agent' => 'nh-lizenz/' . Paket::VERSION,
			],
			'timeout' => Paket::ZEITLIMIT,
			'connect_timeout' => Paket::ZEITLIMIT,
			'allow_redirects' => false,
			'http_errors' => false,
			'stream' => true,
		];
		if ($this->testUrl() !== null) {
			// nur mit Test-Überschreibung in config.php: lokale Adresse des Entwicklungsservers erlauben
			$optionen['nextcloud'] = ['allow_local_address' => true];
		}
		try {
			$antwort = $this->clientService->newClient()->post($this->basis() . $endpunkt, $optionen);
			$status = $antwort->getStatusCode();
			$koerper = self::lesen($antwort->getBody(), $endpunkt === 'inhalt' ? Paket::MAX_INHALT_BYTES : Paket::MAX_ANTWORT_BYTES);
		} catch (LizenzFehler $e) {
			throw $e;
		} catch (\Throwable $e) {
			throw new LizenzFehler('netz', substr(get_class($e), 0, 80));
		}
		if ($status === 429) {
			throw new LizenzFehler('server_429');
		}
		if ($status >= 500) {
			throw new LizenzFehler('server_5xx', (string)$status);
		}
		if ($status !== 200) {
			throw new LizenzFehler('server_antwort', 'HTTP ' . $status);
		}
		try {
			$json = json_decode($koerper, true, $endpunkt === 'inhalt' ? 4 : 8, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			throw new LizenzFehler('server_antwort', 'kein JSON');
		}
		if (!is_array($json)) {
			throw new LizenzFehler('server_antwort', 'kein Objekt');
		}
		return $json;
	}

	/** @param mixed $koerper string oder Stream-Ressource */
	private static function lesen(mixed $koerper, int $max): string {
		if (is_string($koerper)) {
			$text = $koerper;
		} elseif (is_resource($koerper)) {
			$text = '';
			while (!feof($koerper) && strlen($text) <= $max) {
				$teil = fread($koerper, 65536);
				if ($teil === false) {
					break;
				}
				$text .= $teil;
			}
			fclose($koerper);
		} else {
			throw new LizenzFehler('server_antwort', 'kein Körper');
		}
		if (strlen($text) > $max) {
			throw new LizenzFehler('server_antwort', 'zu groß');
		}
		return $text;
	}
}
