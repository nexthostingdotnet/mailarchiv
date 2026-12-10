<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Anker;

use OCA\MailArchiv\AppInfo\Application;
use OCA\MailArchiv\Lizenz\Client;
use OCA\MailArchiv\Lizenz\Lizenz;
use OCA\MailArchiv\Lizenz\Speicher as LizenzSpeicher;
use OCA\MailArchiv\Service\Konfig;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Http\Client\IClientService;
use OCP\IAppConfig;

/**
 * Externer Zeitstempel-Anker (Plus „anker“, PLAN-0 3.13): Der Kopf-Hash der Protokollkette eines Tages geht an
 * lizenz.nexthosting.net/api/v1/anker und kommt mit Zeit und Ed25519-Signatur (eigener Anker-Schlüssel, Zweckzeile
 * nh-lizenz-anker-v1) zurück. Gesendet: Schlüssel, Instanz-Kennung, App, Tag, seq, Kopf-Hash – kein Inhalt, keine
 * Personendaten. Höchstens 10 Aufrufe je Tag, einzeln abschaltbar (Seite „Integrität“).
 */
class AnkerService {
	public const MAX_TAG = 10;

	public function __construct(
		private Lizenz $lizenz,
		private LizenzSpeicher $lizenzSpeicher,
		private Client $lizenzClient,
		private IClientService $http,
		private Konfig $konfig,
		private IAppConfig $appConfig,
		private ITimeFactory $zeit,
	) {
	}

	public function moeglich(): bool {
		return $this->lizenz->hat('anker') && $this->konfig->ankerAn() && $this->lizenzSpeicher->schluessel() !== null
			&& $this->lizenzSpeicher->instanz() !== null && function_exists('sodium_crypto_sign_verify_detached');
	}

	/** @return string|null Beleg (Umschlag als JSON) oder null */
	public function verankern(string $tag, int $seq, string $kopfHash): ?string {
		if (!$this->moeglich() || !$this->zaehlen()) {
			return null;
		}
		$nonce = rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
		$anfrage = [
			'v' => 1,
			'schluessel' => (string)$this->lizenzSpeicher->schluessel(),
			'instanz' => (string)$this->lizenzSpeicher->instanz(),
			'app' => Application::APP_ID,
			'tag' => $tag,
			'seq' => $seq,
			'kopf_hash' => $kopfHash,
			'nonce' => $nonce,
		];
		$test = $this->konfig->testAnker();
		$url = ($test['url'] ?? $this->lizenzClient->basis()) . 'anker';
		try {
			$r = $this->http->newClient()->post($url, [
				'json' => $anfrage,
				'timeout' => 10,
				'allow_redirects' => false,
				'http_errors' => false,
				'nextcloud' => ['allow_local_address' => $test['url'] !== null],
			]);
		} catch (\Throwable) {
			return null;
		}
		if ($r->getStatusCode() !== 200) {
			return null;
		}
		$body = $r->getBody();
		$umschlag = json_decode(is_resource($body) ? (string)stream_get_contents($body) : (string)$body, true);
		if (!is_array($umschlag)) {
			return null;
		}
		$daten = Beleg::pruefen($umschlag, $this->schluessel());
		if ($daten === null || ($daten['tag'] ?? null) !== $tag || ($daten['seq'] ?? null) !== $seq || ($daten['kopf_hash'] ?? null) !== $kopfHash
			|| ($daten['nonce'] ?? null) !== $nonce || ($daten['instanz'] ?? null) !== $anfrage['instanz']) {
			return null;
		}
		$j = json_encode(['kid' => $umschlag['kid'], 'daten' => $umschlag['daten'], 'signatur' => $umschlag['signatur']], JSON_UNESCAPED_SLASHES);
		return $j === false ? null : $j;
	}

	/** @return array<string, string> kid → öffentlicher Schlüssel (base64) */
	public function schluessel(): array {
		return Schluessel::alle() + $this->konfig->testAnker()['schluessel'];
	}

	private function zaehlen(): bool {
		$heute = gmdate('Y-m-d', $this->zeit->getTime());
		$stand = $this->appConfig->getValueString(Application::APP_ID, 'anker_zaehler', '');
		[$tag, $n] = array_pad(explode(':', $stand), 2, '0');
		$n = $tag === $heute ? (int)$n : 0;
		if ($n >= self::MAX_TAG) {
			return false;
		}
		$this->appConfig->setValueString(Application::APP_ID, 'anker_zaehler', $heute . ':' . ($n + 1));
		return true;
	}
}
