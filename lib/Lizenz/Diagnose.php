<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.0.0 – erzeugt aus pakete/lizenz/php/Diagnose.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Lizenz;

use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\IJobList;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Log\IFileBased;
use OCP\Log\ILogFactory;

/**
 * Diagnosebericht für den Support. Erstellt nur auf Klick eines Nextcloud-Admins (DiagnoseController), gezeigt im
 * Browser; der Admin liest ihn und schickt ihn selbst. Nichts wird automatisch gesendet.
 *
 * Enthält Versionen, Konfiguration (ja/nein, Zahlen, feste Kürzel), Hintergrundjobs, Lizenzstand ohne Schlüssel,
 * Fingerabdruck und Inhaber, die Checks der App (DiagnoseQuelle) und bereinigte Fehler der App aus dem Nextcloud-Log.
 * Nie: Hostnamen, URLs, Pfade, Namen, Mailadressen, Inhalte, Zugangsdaten, Schlüssel.
 *
 * @psalm-api
 */
class Diagnose {
	/** höchstens so viel vom Ende des Logs lesen */
	public const LOG_BYTES = 2 * 1024 * 1024;
	public const LOG_EINTRAEGE = 20;
	private const STUFEN = [2 => 'warning', 3 => 'error', 4 => 'fatal'];
	private const ERWEITERUNGEN = ['sodium', 'openssl', 'curl', 'mbstring', 'intl', 'dom', 'xml', 'libxml', 'fileinfo', 'zip', 'gd', 'imagick', 'apcu', 'redis', 'bcmath', 'gmp', 'pdo_mysql', 'pdo_pgsql', 'pdo_sqlite'];
	private const INI = ['memory_limit', 'max_execution_time', 'upload_max_filesize', 'post_max_size', 'max_input_time', 'opcache.enable', 'opcache.enable_cli', 'opcache.memory_consumption', 'default_socket_timeout'];

	public function __construct(
		private IConfig $config,
		private IAppConfig $appConfig,
		private IAppManager $appManager,
		private IJobList $jobs,
		private ILogFactory $logFactory,
		private IUserManager $nutzer,
		private ITimeFactory $zeit,
		private Lizenz $lizenz,
		private Speicher $speicher,
		private Statistik $statistik,
		private ?IUserSession $session = null,
		private ?DiagnoseQuelle $quelle = null,
	) {
	}

	/** Der fertige Text. */
	public function bericht(): string {
		$jetzt = $this->zeit->getTime();
		$zeilen = [
			'Diagnostic report: ' . Paket::APP_ID,
			'Created: ' . gmdate('Y-m-d H:i', $jetzt) . ' UTC',
			'Contains no names, email or web addresses, host names, paths, contents, passwords or keys. Please read it before you send it.',
		];
		foreach ($this->abschnitte() as $titel => $werte) {
			$zeilen[] = '';
			$zeilen[] = '[' . $titel . ']';
			foreach ($werte as $k => $w) {
				$zeilen[] = $k . ': ' . self::wert($w);
			}
		}
		$zeilen[] = '';
		$zeilen[] = '[Recent problems of this app in the Nextcloud log]';
		foreach ($this->logZeilen() as $z) {
			$zeilen[] = $z;
		}
		return implode("\n", $zeilen) . "\n";
	}

	/**
	 * Alle Abschnitte außer dem Log.
	 *
	 * @return array<string, array<string, int|bool|string|null>>
	 */
	public function abschnitte(): array {
		$jetzt = $this->zeit->getTime();
		return [
			'App' => $this->app(),
			'Nextcloud' => $this->nextcloud($jetzt),
			'PHP' => $this->php(),
			'Background jobs' => $this->hintergrund($jetzt),
			'License' => $this->lizenzStand(),
			'Usage statistics' => ['enabled' => $this->statistik->istAn()],
			'Checks of this app' => $this->appChecks(),
		];
	}

	/** @return array<string, int|bool|string|null> */
	private function app(): array {
		$info = $this->appManager->getAppInfo(Paket::APP_ID) ?? [];
		try {
			$gruppen = $this->appConfig->getValueString(Paket::APP_ID, 'enabled', 'yes');
		} catch (\Throwable) {
			$gruppen = '?';
		}
		return [
			'id' => Paket::APP_ID,
			'version' => $this->appManager->getAppVersion(Paket::APP_ID),
			'license_package' => Paket::VERSION,
			'enabled_for' => $gruppen === 'yes' ? 'all users' : 'some groups',
			'nextcloud_min_max' => self::kurz(self::abhaengigkeit($info)),
		];
	}

	/** @return array<string, int|bool|string|null> */
	private function nextcloud(int $jetzt): array {
		return [
			'version' => self::kurz($this->config->getSystemValueString('version', '?')),
			'database' => $this->datenbank(),
			'users_seen' => Bereich::klein($this->zaehlen(fn (): int => $this->nutzer->countSeenUsers())),
			'maintenance' => $this->config->getSystemValueBool('maintenance', false),
			'debug' => $this->config->getSystemValueBool('debug', false),
			'loglevel' => $this->config->getSystemValueInt('loglevel', 2),
			'log_type' => self::kurz($this->config->getSystemValueString('log_type', 'file')),
			'memcache.local' => self::klasse($this->config->getSystemValueString('memcache.local', '')),
			'memcache.distributed' => self::klasse($this->config->getSystemValueString('memcache.distributed', '')),
			'memcache.locking' => self::klasse($this->config->getSystemValueString('memcache.locking', '')),
			'filelocking.enabled' => $this->config->getSystemValueBool('filelocking.enabled', true),
			'default_language' => self::kurz($this->config->getSystemValueString('default_language', '')),
			'trusted_domains' => count((array)$this->config->getSystemValue('trusted_domains', [])),
			'overwrite.cli.url_set' => $this->config->getSystemValueString('overwrite.cli.url', '') !== '',
			'proxy_set' => $this->config->getSystemValueString('proxy', '') !== '',
			'has_internet_connection' => $this->config->getSystemValueBool('has_internet_connection', true),
			'apps_enabled' => count($this->appManager->getEnabledApps()),
			'os' => PHP_OS_FAMILY,
			'time_utc' => gmdate('Y-m-d H:i', $jetzt),
		];
	}

	/** @return array<string, int|bool|string|null> */
	private function php(): array {
		$aus = [
			'version' => PHP_VERSION,
			'sapi' => PHP_SAPI,
			'int_size' => PHP_INT_SIZE * 8,
		];
		foreach (self::INI as $name) {
			$w = ini_get($name);
			$aus[$name] = $w === false ? null : self::kurz($w);
		}
		$liste = self::ERWEITERUNGEN;
		foreach ($this->quelle?->erweiterungen() ?? [] as $e) {
			if (preg_match('/^[a-z0-9_]{2,30}$/D', $e) === 1 && !in_array($e, $liste, true)) {
				$liste[] = $e;
			}
		}
		foreach ($liste as $e) {
			$aus['ext.' . $e] = extension_loaded($e);
		}
		$aus['sodium_library'] = defined('SODIUM_LIBRARY_VERSION') ? self::kurz(SODIUM_LIBRARY_VERSION) : null;
		$aus['libxml'] = defined('LIBXML_DOTTED_VERSION') ? self::kurz(LIBXML_DOTTED_VERSION) : null;
		return $aus;
	}

	/** @return array<string, int|bool|string|null> */
	private function hintergrund(int $jetzt): array {
		$modus = 'ajax';
		$letzter = 0;
		try {
			$modus = $this->appConfig->getValueString('core', 'backgroundjobs_mode', 'ajax');
		} catch (\Throwable) {
		}
		try {
			$letzter = $this->appConfig->getValueInt('core', 'lastcron', 0);
		} catch (\Throwable) {
		}
		$aus = [
			'mode' => self::kurz($modus),
			'last_cron' => self::seit($letzter, $jetzt),
		];
		foreach ($this->jobKlassen() as $klasse) {
			$aus[self::kurzname($klasse)] = $this->jobStand($klasse, $jetzt);
		}
		return $aus;
	}

	/** @return list<string> Hintergrundjobs der App laut info.xml */
	private function jobKlassen(): array {
		$info = $this->appManager->getAppInfo(Paket::APP_ID) ?? [];
		/** @var mixed $jobs */
		$jobs = $info['background-jobs'] ?? [];
		$jobs = is_array($jobs) ? $jobs : [$jobs];
		$aus = [];
		array_walk_recursive($jobs, static function (mixed $j) use (&$aus): void {
			if (is_string($j) && preg_match('/^OCA\\\\[A-Za-z0-9_\\\\]{1,200}$/D', $j) === 1) {
				$aus[] = $j;
			}
		});
		return array_values(array_unique($aus));
	}

	private function jobStand(string $klasse, int $jetzt): string {
		if (!is_a($klasse, IJob::class, true)) {
			return 'class missing';
		}
		try {
			$anzahl = 0;
			$letzter = 0;
			foreach ($this->jobs->getJobsIterator($klasse, 20, 0) as $job) {
				$anzahl++;
				$letzter = max($letzter, $job->getLastRun());
			}
		} catch (\Throwable) {
			return 'unknown';
		}
		if ($anzahl === 0) {
			return 'not registered';
		}
		return ($anzahl > 1 ? $anzahl . ' entries, ' : '') . 'last run ' . self::seit($letzter, $jetzt);
	}

	/**
	 * Ohne Schlüssel, Fingerabdruck, Inhaber und Adresse.
	 *
	 * @return array<string, int|bool|string|null>
	 */
	private function lizenzStand(): array {
		$z = $this->lizenz->zustand();
		return [
			'state' => $z->value,
			'plus_active' => $z->plusAn(),
			'key_stored' => $this->speicher->schluessel() !== null,
			'type' => $this->lizenz->art(),
			'tier' => $this->lizenz->stufe(),
			'seats' => $this->lizenz->plaetze(),
			'functions' => implode(', ', $this->lizenz->funktionen()),
			'valid_until' => self::tag($this->lizenz->gueltigBis()),
			'grace_until' => self::tag($this->lizenz->fristBis()),
			'ends_on' => self::tag($this->lizenz->endetAm()),
			'reason' => $this->lizenz->grund(),
			'note' => $this->lizenz->hinweis(),
			'last_success' => self::tag($this->speicher->letzterErfolg() ?: null, true),
			'last_attempt' => self::tag($this->speicher->letzterVersuch() ?: null, true),
			'last_error' => $this->speicher->letzterFehler(),
			'sodium' => $this->lizenz->sodiumVorhanden(),
			'test_mode' => Paket::testmodus(),
		];
	}

	/** @return array<string, int|bool|string|null> */
	private function appChecks(): array {
		if ($this->quelle === null) {
			return ['available' => false];
		}
		try {
			$werte = $this->quelle->gesundheit();
		} catch (\Throwable $e) {
			return ['error' => Bereiniger::klasse($e::class)];
		}
		$aus = [];
		foreach ($werte as $k => $w) {
			if (preg_match('/^[a-z][a-z0-9_.]{1,40}$/D', $k) !== 1) {
				continue;
			}
			$aus[$k] = is_string($w) ? self::kurz(Bereiniger::text($w, $this->bekannt([])), 40) : $w;
		}
		return $aus;
	}

	// ------------------------------------------------------------------ Nextcloud-Log

	/**
	 * Letzte Warnungen und Fehler der App aus dem Nextcloud-Log, bereinigt und zusammengefasst. Nur wenn das Log eine
	 * lesbare Datei ist (log_type „file“); sonst eine Zeile, warum nicht.
	 *
	 * @return list<string>
	 */
	public function logZeilen(): array {
		$roh = $this->logLesen();
		if (is_string($roh)) {
			return ['(' . $roh . ')'];
		}
		$eintraege = [];
		$nutzer = [];
		foreach ($roh as $e) {
			if (isset($e['user']) && is_string($e['user']) && $e['user'] !== '--') {
				$nutzer[] = $e['user'];
			}
		}
		$bekannt = $this->bekannt($nutzer);
		$streng = $this->quelle?->streng() ?? false;
		foreach ($roh as $e) {
			$z = self::eintrag($e, $bekannt, $streng);
			if ($z === null) {
				continue;
			}
			$schluessel = $z['text'];
			if (isset($eintraege[$schluessel])) {
				$eintraege[$schluessel]['anzahl']++;
				continue;
			}
			if (count($eintraege) >= self::LOG_EINTRAEGE) {
				continue;
			}
			$eintraege[$schluessel] = ['zeit' => $z['zeit'], 'text' => $z['text'], 'anzahl' => 1];
		}
		if ($eintraege === []) {
			return ['(none found in the last ' . intdiv(self::LOG_BYTES, 1024 * 1024) . ' MB of the log)'];
		}
		$aus = [];
		foreach ($eintraege as $e) {
			$aus[] = $e['zeit'] . ' ' . $e['text'] . ($e['anzahl'] > 1 ? ' (' . $e['anzahl'] . 'x)' : '');
		}
		return $aus;
	}

	/**
	 * Ein Log-Eintrag der App als bereinigte Zeile; null = gehört nicht zur App oder ist nur Info/Debug.
	 * Öffentlich und statisch für die Tests.
	 *
	 * @param array<array-key, mixed> $e dekodierte Zeile des Nextcloud-Logs
	 * @param list<string> $bekannt
	 * @return array{zeit: string, text: string}|null
	 */
	public static function eintrag(array $e, array $bekannt, bool $streng): ?array {
		$stufe = isset($e['level']) && is_int($e['level']) ? $e['level'] : -1;
		if (!isset(self::STUFEN[$stufe])) {
			return null;
		}
		/** @var mixed $ausnahme */
		$ausnahme = $e['exception'] ?? null;
		/** @var mixed $nachricht */
		$nachricht = $e['message'] ?? '';
		if (is_array($nachricht)) {
			// ältere Nextcloud-Versionen: die Ausnahme steht in „message“
			$ausnahme = $nachricht;
			$nachricht = self::feld($nachricht, 'CustomMessage');
		}
		$nachricht = is_string($nachricht) ? $nachricht : '';
		$ausnahme = is_array($ausnahme) ? $ausnahme : [];
		$klasse = self::feld($ausnahme, 'Exception');
		$datei = self::feld($ausnahme, 'File');
		/** @var mixed $z */
		$z = $ausnahme['Line'] ?? 0;
		$zeile = is_int($z) ? $z : 0;
		$ausnahmeText = self::feld($ausnahme, 'Message');

		$app = self::feld($e, 'app');
		$namespace = 'OCA\\' . explode('\\', self::class)[1] . '\\';
		$teil = '/' . Paket::APP_ID . '/';
		$gehoert = $app === Paket::APP_ID
			|| str_contains(str_replace('\\', '/', $datei), $teil . 'lib/')
			|| str_starts_with(ltrim($klasse, '\\'), $namespace)
			|| str_contains($nachricht . ' ' . $ausnahmeText, $namespace)
			|| str_contains(str_replace('\\', '/', $nachricht), $teil . 'lib/');
		if (!$gehoert) {
			return null;
		}

		$teile = [self::STUFEN[$stufe]];
		if ($streng) {
			// Meldestelle: kein freier Text. Nur die eigenen Meldungen des Lizenzpakets (feste Sätze, Gründe als Kürzel).
			if (preg_match('/^(Lizenz|Nutzungsstatistik)[A-Za-zäöüß ]{0,40}[:(]/u', $nachricht) === 1) {
				$teile[] = Bereiniger::text($nachricht, $bekannt);
			} elseif ($nachricht !== '') {
				$teile[] = '(message omitted)';
			}
		} elseif ($nachricht !== '') {
			$teile[] = Bereiniger::text($nachricht, $bekannt);
		}
		if ($klasse !== '') {
			$teile[] = '| ' . Bereiniger::klasse($klasse)
				. ($datei !== '' ? ' at ' . Bereiniger::datei($datei, Paket::APP_ID) . ($zeile > 0 ? ':' . $zeile : '') : '');
			if (!$streng && $ausnahmeText !== '' && $ausnahmeText !== $nachricht) {
				$teile[] = '| ' . Bereiniger::text($ausnahmeText, $bekannt);
			}
		}
		$zeit = self::feld($e, 'time') !== '' ? strtotime(self::feld($e, 'time')) : false;
		return [
			'zeit' => $zeit !== false ? gmdate('Y-m-d H:i', $zeit) : '????-??-?? ??:??',
			'text' => implode(' ', $teile),
		];
	}

	/**
	 * Rohe Einträge vom Ende der Log-Datei (neueste zuerst) oder ein Grund, warum das nicht geht.
	 *
	 * @return list<array<array-key, mixed>>|string
	 */
	private function logLesen(): array|string {
		$typ = $this->config->getSystemValueString('log_type', 'file');
		if ($typ !== 'file') {
			return 'not available: log_type is ' . self::kurz($typ, 20);
		}
		try {
			$schreiber = $this->logFactory->get('file');
			if (!$schreiber instanceof IFileBased) {
				return 'not available';
			}
			$pfad = $schreiber->getLogFilePath();
		} catch (\Throwable) {
			return 'not available';
		}
		if (!is_file($pfad) || !is_readable($pfad)) {
			return 'log file not readable';
		}
		$text = self::ende($pfad, self::LOG_BYTES);
		if ($text === null) {
			return 'log file not readable';
		}
		$aus = [];
		$zeilen = explode("\n", $text);
		for ($i = count($zeilen) - 1; $i >= 0; $i--) {
			$z = trim($zeilen[$i]);
			if ($z === '' || $z[0] !== '{') {
				continue;
			}
			try {
				/** @var mixed $j */
				$j = json_decode($z, true, 16, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
			} catch (\JsonException) {
				continue;
			}
			if (is_array($j)) {
				$aus[] = $j;
			}
		}
		return $aus;
	}

	/** Die letzten $bytes einer Datei, ohne die angeschnittene erste Zeile. */
	public static function ende(string $pfad, int $bytes): ?string {
		$fh = @fopen($pfad, 'rb');
		if ($fh === false) {
			return null;
		}
		try {
			$groesse = (fstat($fh)['size'] ?? 0);
			$start = max(0, $groesse - $bytes);
			if ($start > 0 && fseek($fh, $start) !== 0) {
				return null;
			}
			$text = stream_get_contents($fh, $bytes);
		} finally {
			fclose($fh);
		}
		if ($text === false) {
			return null;
		}
		if ($start > 0) {
			$nl = strpos($text, "\n");
			$text = $nl === false ? '' : substr($text, $nl + 1);
		}
		return $text;
	}

	/**
	 * Werte dieser Instanz, die nie im Bericht stehen dürfen.
	 *
	 * @param list<string> $nutzer Kennungen aus dem Log
	 * @return list<string>
	 */
	private function bekannt(array $nutzer): array {
		$aus = $nutzer;
		/** @var mixed $d */
		foreach ((array)$this->config->getSystemValue('trusted_domains', []) as $d) {
			if (is_string($d)) {
				$aus[] = $d;
			}
		}
		foreach (['overwrite.cli.url', 'overwritehost', 'datadirectory', 'dbname', 'dbhost', 'dbuser', 'dbpassword', 'instanceid', 'mail_domain', 'mail_smtphost', 'mail_smtpname', 'mail_from_address', 'redis_host', 'secret', 'passwordsalt'] as $k) {
			/** @var mixed $w */
			$w = $this->config->getSystemValue($k, '');
			if (is_string($w) && $w !== '') {
				$aus[] = $w;
				$host = parse_url($w, PHP_URL_HOST);
				if (is_string($host) && $host !== '') {
					$aus[] = $host;
				}
			}
		}
		$ich = $this->session?->getUser();
		if ($ich !== null) {
			$aus[] = $ich->getUID();
			$aus[] = $ich->getDisplayName();
			$mail = $ich->getEMailAddress();
			if ($mail !== null) {
				$aus[] = $mail;
			}
		}
		return array_values(array_filter($aus, static fn (string $w): bool => mb_strlen(trim($w)) >= 3));
	}

	// ------------------------------------------------------------------ Hilfen

	/** @param array<array-key, mixed> $a */
	private static function feld(array $a, string $k): string {
		/** @var mixed $w */
		$w = $a[$k] ?? '';
		return is_string($w) ? $w : '';
	}

	private function datenbank(): string {
		return Statistik::datenbankTyp($this->config->getSystemValueString('dbtype', 'sqlite'));
	}

	/** @param \Closure(): int $f */
	private function zaehlen(\Closure $f): int {
		try {
			return $f();
		} catch (\Throwable) {
			return 0;
		}
	}

	/** @param array<array-key, mixed> $info */
	private static function abhaengigkeit(array $info): string {
		$nc = $info;
		foreach (['dependencies', 'nextcloud', '@attributes'] as $k) {
			/** @var mixed $nc */
			$nc = is_array($nc) ? ($nc[$k] ?? null) : null;
		}
		if (!is_array($nc)) {
			return '?';
		}
		/** @var mixed $min */
		$min = $nc['min-version'] ?? '?';
		/** @var mixed $max */
		$max = $nc['max-version'] ?? '?';
		return (is_scalar($min) ? (string)$min : '?') . '-' . (is_scalar($max) ? (string)$max : '?');
	}

	private static function seit(int $t, int $jetzt): string {
		if ($t <= 0) {
			return 'never';
		}
		$min = intdiv(max(0, $jetzt - $t), 60);
		$wann = $min < 120 ? $min . ' min ago' : ($min < 2880 ? intdiv($min, 60) . ' h ago' : intdiv($min, 1440) . ' days ago');
		return gmdate('Y-m-d H:i', $t) . ' UTC (' . $wann . ')';
	}

	private static function tag(?int $t, bool $mitZeit = false): ?string {
		return $t === null ? null : gmdate($mitZeit ? 'Y-m-d H:i' : 'Y-m-d', $t) . ($mitZeit ? ' UTC' : '');
	}

	/** Nur die Klasse ohne Namensraum (\OC\Memcache\APCu → APCu). */
	private static function klasse(string $k): string {
		if ($k === '') {
			return '-';
		}
		$teile = explode('\\', $k);
		return self::kurz(end($teile), 40);
	}

	private static function kurzname(string $klasse): string {
		$teile = explode('\\', $klasse);
		return 'job.' . end($teile);
	}

	/** Kurze Werte ohne Sonderzeichen (Versionen, Kürzel). */
	private static function kurz(string $w, int $max = 60): string {
		$w = (string)preg_replace('/[^A-Za-z0-9 ._,:+()\[\]\-\/]/', '', $w);
		return mb_substr($w, 0, $max);
	}

	private static function wert(int|bool|string|null $w): string {
		return match (true) {
			$w === null => '-',
			$w === true => 'yes',
			$w === false => 'no',
			default => (string)$w,
		};
	}
}
