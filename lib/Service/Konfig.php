<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Service;

use OCA\MailArchiv\AppInfo\Application;
use OCP\IAppConfig;
use OCP\IConfig;

/**
 * Einstellungen der App (IAppConfig) mit festen Wertebereichen.
 */
class Konfig {
	/** Tagesgrenze je Postfach für den Hintergrundabruf (occ mailarchiv:abholen ist frei davon). */
	public const TAGESGRENZEN = [1000, 5000, 20000];
	public const TAKTE = [5, 15, 30, 60];

	public function __construct(
		private IAppConfig $appConfig,
		private IConfig $config,
	) {
	}

	public function tagesgrenze(): int {
		$v = $this->appConfig->getValueInt(Application::APP_ID, 'tagesgrenze', 5000);
		return in_array($v, self::TAGESGRENZEN, true) ? $v : 5000;
	}

	public function revisorGruppe(): string {
		return $this->appConfig->getValueString(Application::APP_ID, 'revisor_gruppe', '');
	}

	public function autoLoeschen(): bool {
		return $this->appConfig->getValueBool(Application::APP_ID, 'auto_loeschen', false);
	}

	/** @return list<string> */
	public function siegelEmpfaenger(): array {
		$roh = $this->appConfig->getValueString(Application::APP_ID, 'siegel_empfaenger', '');
		$aus = [];
		foreach (preg_split('/[\s,;]+/', $roh) ?: [] as $a) {
			$a = strtolower(trim($a));
			if ($a !== '' && filter_var($a, FILTER_VALIDATE_EMAIL) !== false) {
				$aus[] = $a;
			}
		}
		return array_values(array_unique($aus));
	}

	/** Private, lokale und Link-Local-Adressen als IMAP-Server erlauben (nur für eigene Netze; Standard aus, SSRF-Schutz). */
	public function lokaleServerErlaubt(): bool {
		return $this->appConfig->getValueBool(Application::APP_ID, 'lokale_server', false);
	}

	public function ankerAn(): bool {
		return $this->appConfig->getValueBool(Application::APP_ID, 'anker_an', true);
	}

	/** Größte Mail in Bytes, größere werden übersprungen (Protokolleintrag). */
	public function maxGroesse(): int {
		$mb = $this->appConfig->getValueInt(Application::APP_ID, 'max_groesse_mb', 150);
		return max(1, min(500, $mb)) * 1024 * 1024;
	}

	/** Datenmenge der rollierenden Integritätsprüfung je Tag in Bytes. */
	public function pruefMengeTag(): int {
		$gb = $this->appConfig->getValueInt(Application::APP_ID, 'pruef_gb_tag', 2);
		return max(1, min(100, $gb)) * 1024 * 1024 * 1024;
	}

	/** Zusätzlich erlaubte IMAP-Ports (nur über config.php, z. B. für Testserver): mailarchiv.imap_ports */
	public function erlaubtePorts(): array {
		$extra = $this->config->getSystemValue('mailarchiv.imap_ports', []);
		$ports = [143, 993];
		if (is_array($extra)) {
			foreach ($extra as $p) {
				if (is_int($p) && $p > 0 && $p < 65536) {
					$ports[] = $p;
				}
			}
		}
		return $ports;
	}

	/**
	 * Testziele für OAuth (nur config.php, nur für Attrappen): mailarchiv.test_oauth = ['microsoft' => 'http://127.0.0.1:8132', 'google' => …]
	 */
	public function testOAuthBasis(string $anbieter): ?string {
		$t = $this->config->getSystemValue('mailarchiv.test_oauth', []);
		if (is_array($t) && isset($t[$anbieter]) && is_string($t[$anbieter]) && preg_match('#^https?://#', $t[$anbieter]) === 1) {
			return rtrim($t[$anbieter], '/');
		}
		return null;
	}

	/**
	 * Fester IMAP-Server für OAuth-Anmeldearten (Microsoft bzw. Google). Ein Token geht nie an einen frei gewählten
	 * Server. Nur Testinstanzen können ihn über config.php „mailarchiv.test_oauth_imap“ auf eine Attrappe umstellen.
	 */
	public function oauthHost(string $auth): ?string {
		$t = $this->config->getSystemValue('mailarchiv.test_oauth_imap', '');
		if (is_string($t) && $t !== '' && preg_match('/^[a-z0-9.-]+$/', $t) === 1) {
			return $t;
		}
		return match (true) {
			str_starts_with($auth, 'ms_') => 'outlook.office365.com',
			str_starts_with($auth, 'google_') => 'imap.gmail.com',
			default => null,
		};
	}

	/** @return array{url: ?string, schluessel: array<string, string>} */
	public function testAnker(): array {
		$t = $this->config->getSystemValue('mailarchiv.test_anker', []);
		$url = null;
		$schluessel = [];
		if (is_array($t)) {
			if (isset($t['url']) && is_string($t['url']) && preg_match('#^https?://#', $t['url']) === 1) {
				$url = rtrim($t['url'], '/') . '/';
			}
			if (isset($t['schluessel']) && is_array($t['schluessel'])) {
				foreach ($t['schluessel'] as $kid => $pub) {
					if (is_string($kid) && is_string($pub)) {
						$schluessel[$kid] = $pub;
					}
				}
			}
		}
		return ['url' => $url, 'schluessel' => $schluessel];
	}

	/** @return array<string, mixed> */
	public function alle(): array {
		return [
			'tagesgrenze' => $this->tagesgrenze(),
			'revisor_gruppe' => $this->revisorGruppe(),
			'auto_loeschen' => $this->autoLoeschen(),
			'siegel_empfaenger' => implode(', ', $this->siegelEmpfaenger()),
			'anker_an' => $this->ankerAn(),
			'lokale_server' => $this->lokaleServerErlaubt(),
			'max_groesse_mb' => intdiv($this->maxGroesse(), 1024 * 1024),
			'pruef_gb_tag' => intdiv($this->pruefMengeTag(), 1024 * 1024 * 1024),
		];
	}

	/** @param array<array-key, mixed> $werte */
	public function setzen(array $werte): void {
		if (isset($werte['tagesgrenze']) && is_numeric($werte['tagesgrenze']) && in_array((int)$werte['tagesgrenze'], self::TAGESGRENZEN, true)) {
			$this->appConfig->setValueInt(Application::APP_ID, 'tagesgrenze', (int)$werte['tagesgrenze']);
		}
		if (isset($werte['revisor_gruppe']) && is_string($werte['revisor_gruppe'])) {
			$this->appConfig->setValueString(Application::APP_ID, 'revisor_gruppe', mb_substr(trim($werte['revisor_gruppe']), 0, 64));
		}
		if (isset($werte['auto_loeschen']) && is_bool($werte['auto_loeschen'])) {
			$this->appConfig->setValueBool(Application::APP_ID, 'auto_loeschen', $werte['auto_loeschen']);
		}
		if (isset($werte['siegel_empfaenger']) && is_string($werte['siegel_empfaenger'])) {
			$this->appConfig->setValueString(Application::APP_ID, 'siegel_empfaenger', mb_substr($werte['siegel_empfaenger'], 0, 1000));
		}
		if (isset($werte['anker_an']) && is_bool($werte['anker_an'])) {
			$this->appConfig->setValueBool(Application::APP_ID, 'anker_an', $werte['anker_an']);
		}
		if (isset($werte['lokale_server']) && is_bool($werte['lokale_server'])) {
			$this->appConfig->setValueBool(Application::APP_ID, 'lokale_server', $werte['lokale_server']);
		}
		if (isset($werte['max_groesse_mb']) && is_numeric($werte['max_groesse_mb'])) {
			$this->appConfig->setValueInt(Application::APP_ID, 'max_groesse_mb', max(1, min(500, (int)$werte['max_groesse_mb'])));
		}
		if (isset($werte['pruef_gb_tag']) && is_numeric($werte['pruef_gb_tag'])) {
			$this->appConfig->setValueInt(Application::APP_ID, 'pruef_gb_tag', max(1, min(100, (int)$werte['pruef_gb_tag'])));
		}
	}

	/** Hintergrundjobs laufen über System-Cron (nicht AJAX/Webcron). */
	public function cronAktiv(): bool {
		return $this->appConfig->getValueString('core', 'backgroundjobs_mode', 'ajax') === 'cron';
	}
}
