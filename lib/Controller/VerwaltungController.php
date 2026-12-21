<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Controller;

use OCA\MailArchiv\Abholung\Abholer;
use OCA\MailArchiv\Abholung\ImapFabrik;
use OCA\MailArchiv\Abholung\Zeitbudget;
use OCA\MailArchiv\Anker\AnkerService;
use OCA\MailArchiv\AppInfo\Application;
use OCA\MailArchiv\Db\Zeile;
use OCA\MailArchiv\Import\ImportService;
use OCA\MailArchiv\Index\Indexer;
use OCA\MailArchiv\Lizenz\Gratis;
use OCA\MailArchiv\Lizenz\Lizenz;
use OCA\MailArchiv\Lizenz\Plus;
use OCA\MailArchiv\Lizenz\Zustand;
use OCA\MailArchiv\Notification\Melder;
use OCA\MailArchiv\OAuth\OAuthService;
use OCA\MailArchiv\Service\AuftragService;
use OCA\MailArchiv\Service\EinsichtService;
use OCA\MailArchiv\Service\HaltService;
use OCA\MailArchiv\Service\Konfig;
use OCA\MailArchiv\Service\LoeschService;
use OCA\MailArchiv\Service\PlusNoetig;
use OCA\MailArchiv\Service\PlusSchalter;
use OCA\MailArchiv\Service\PostfachService;
use OCA\MailArchiv\Service\ProtokollService;
use OCA\MailArchiv\Service\PrueferService;
use OCA\MailArchiv\Service\PruefService;
use OCA\MailArchiv\Service\RegelService;
use OCA\MailArchiv\Service\SiegelService;
use OCA\MailArchiv\Service\ZugriffService;
use OCA\MailArchiv\Settings\AdminSettings;
use OCA\MailArchiv\Zeitstempel\ZeitstempelService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\AuthorizedAdminSetting;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\IUserSession;

/**
 * Verwaltungs-API (/ocs/v2.php/apps/mailarchiv/api/v1/verwaltung/…), nur für Archivverwalter: Admins und Gruppen mit
 * delegierter Einstellung (AuthorizedAdminSetting). Liefert nie Betreff, Text oder Absender – nur Zustände, Zahlen,
 * Protokoll. Plus-Aktionen prüfen das Lizenz-Merkmal als Erstes (403 plus_noetig).
 *
 * @psalm-api
 */
class VerwaltungController extends OCSController {
	use Antworten;

	public function __construct(
		IRequest $request,
		private IUserSession $sitzung,
		private PostfachService $postfaecher,
		private ZugriffService $zugriff,
		private ImapFabrik $imap,
		private Abholer $abholer,
		private OAuthService $oauth,
		private RegelService $regeln,
		private LoeschService $loeschen,
		private HaltService $halt,
		private PrueferService $pruefer,
		private EinsichtService $einsicht,
		private ImportService $import,
		private AuftragService $auftraege,
		private PruefService $pruefung,
		private SiegelService $siegel,
		private ProtokollService $protokoll,
		private Konfig $konfig,
		private Lizenz $lizenz,
		private IAppConfig $appConfig,
		private IDBConnection $db,
		private IURLGenerator $url,
		private Indexer $indexer,
		private IGroupManager $gruppen,
		private Melder $melder,
		private IUserManager $nutzer,
		private ZeitstempelService $zeitstempel,
		private ?AnkerService $anker = null,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[\Override]
	protected function lizenz(): Lizenz {
		return $this->lizenz;
	}

	private function uid(): string {
		return $this->sitzung->getUser()?->getUID() ?? '';
	}

	/**
	 * Ändert die Eingabe eine schutzrelevante Einstellung? Unveränderte Werte (die Seite schickt immer alle) zählen nicht.
	 *
	 * @param array<array-key, mixed> $neu
	 * @param array<string, mixed> $alt
	 */
	public static function schutzGeaendert(array $neu, array $alt): bool {
		if (array_key_exists('lokale_server', $neu) && (bool)$neu['lokale_server'] !== (bool)($alt['lokale_server'] ?? false)) {
			return true;
		}
		foreach (['auto_loeschen', 'anker_an'] as $schalter) {
			if (array_key_exists($schalter, $neu) && (bool)$neu[$schalter] !== (bool)($alt[$schalter] ?? false)) {
				return true;
			}
		}
		if (array_key_exists('revisor_gruppe', $neu) && trim(is_string($neu['revisor_gruppe']) ? $neu['revisor_gruppe'] : '') !== ($alt['revisor_gruppe'] ?? '')) {
			return true;
		}
		if (array_key_exists('siegel_empfaenger', $neu)) {
			$norm = static fn (mixed $s): string => implode(',', array_filter(array_map('trim', explode(',', strtolower(is_string($s) ? $s : '')))));
			if ($norm($neu['siegel_empfaenger']) !== $norm($alt['siegel_empfaenger'] ?? '')) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Zugriffe setzen: nur echte Admins; alle Admins und die Betroffenen werden benachrichtigt.
	 *
	 * @param list<array{art: string, wer: string}> $liste
	 */
	private function zugriffeSchreiben(int $id, array $liste): void {
		$uid = $this->uid();
		$this->zugriff->zuweisenErlaubt($uid);
		$vorher = $this->zugriff->nutzerMitZugriff($id);
		$this->zugriff->zugriffeSetzen($id, $liste);
		$this->protokoll->schreiben('zugriffe', $uid, null, ['postfach' => $id, 'zugriffe' => $liste]);
		$neu = array_values(array_map(fn (array $z): string => $z['wer'], array_filter($liste, fn (array $z): bool => $z['art'] === 'nutzer')));
		$p = $this->postfaecher->roh($id);
		$this->melder->zuweisung($id, $p === null ? '' : Zeile::str($p, 'name'), $uid, array_values(array_unique(array_merge($vorher, $neu))));
	}

	// ----- Übersicht -----

	#[Gratis]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/verwaltung/uebersicht')]
	public function uebersicht(): DataResponse {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id', 'mails'))->selectAlias($qb->func()->sum('groesse'), 'bytes')->from('ma_mail')->where($qb->expr()->isNull('geloescht_am'));
		$z = Zeile::eine($qb->executeQuery()) ?? [];
		$mails = Zeile::int($z, 'mails');
		$postfaecher = array_map(fn (array $p): array => $this->postfaecher->fuerVerwaltung($p), $this->postfaecher->alleRoh());
		$letzte = 0;
		$warnungen = [];
		foreach ($postfaecher as $p) {
			$letzte = max($letzte, is_int($p['letzter_lauf']) ? $p['letzter_lauf'] : 0);
			if ($p['zustand'] === 'fehler' && is_int($p['fehler_seit']) && $p['fehler_seit'] < time() - 86400) {
				$warnungen[] = ['art' => 'fehler_24h', 'postfach' => $p['name']];
			}
			if ($p['zustand'] === 'pausiert_lizenz') {
				$warnungen[] = ['art' => $p['plus_pause'] === 'konto_anmeldung' ? 'pausiert_konto' : 'pausiert_lizenz', 'postfach' => $p['name']];
			}
			if ($p['neu_anmelden'] === true && $p['zustand'] !== 'stillgelegt') {
				$warnungen[] = ['art' => 'neu_anmelden', 'postfach' => $p['name']];
			}
		}
		if (!$this->konfig->cronAktiv()) {
			$warnungen[] = ['art' => 'kein_cron'];
		}
		if ($mails > 50000 && $this->db->getDatabaseProvider() === IDBConnection::PLATFORM_SQLITE) {
			$warnungen[] = ['art' => 'sqlite'];
		}
		if ($this->lizenz->zustand() === Zustand::Kulanz) {
			$warnungen[] = ['art' => 'kulanz', 'bis' => $this->lizenz->fristBis()];
		}
		$idx = $this->db->getQueryBuilder();
		$idx->select($idx->func()->count('id', 'n'))->from('ma_mail')
			->where($idx->expr()->eq('index_stand', $idx->createNamedParameter(0, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_INT)))
			->andWhere($idx->expr()->isNull('geloescht_am'));
		return new DataResponse([
			'postfaecher' => $postfaecher,
			'kontingent' => $this->postfaecher->kontingent(),
			'mails' => $mails,
			'bytes' => Zeile::int($z, 'bytes'),
			'index_offen' => Zeile::int(Zeile::eine($idx->executeQuery()) ?? [], 'n'),
			'index_fehler' => $this->indexer->endgueltigOhneIndex(),
			'letzte_abholung' => $letzte ?: null,
			'letzte_pruefung' => $this->appConfig->getValueInt(Application::APP_ID, 'letzte_pruefung', 0) ?: null,
			'letzte_pruefung_ergebnis' => $this->appConfig->getValueString(Application::APP_ID, 'letzte_pruefung_ergebnis', ''),
			'letztes_siegel' => $this->siegel->liste(1)[0] ?? null,
			'warnungen' => $warnungen,
			'einstellungen' => $this->konfig->alle(),
			'tagesgrenzen' => Konfig::TAGESGRENZEN,
			'takte' => Konfig::TAKTE,
			'ports' => $this->konfig->erlaubtePorts(),
			'oauth_rueckleitung' => $this->url->linkToRouteAbsolute('mailarchiv.oauth.rueckkehr'),
			'oauth' => $this->oauth->verbindungen(),
			'klassen' => $this->regeln->klassen(),
			// frischer Plus-Stand: nach einem Teststart sonst bleiben Auswahlen bis zum Neuladen gesperrt
			'plus' => PlusSchalter::alle($this->lizenz),
		]);
	}

	// ----- Postfächer -----

	#[Gratis]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/verwaltung/postfaecher')]
	public function postfaecher(): DataResponse {
		return new DataResponse([
			'postfaecher' => array_map(fn (array $p): array => $this->postfaecher->fuerVerwaltung($p), $this->postfaecher->alleRoh()),
			'kontingent' => $this->postfaecher->kontingent(),
		]);
	}

	/**
	 * @param array<array-key, mixed> $postfach
	 * @param array<array-key, mixed> $zugriffe
	 */
	// Plus-Prüfung je nach Eingabe im Code (siehe unten), daher hier ohne Middleware
	#[Gratis]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[UserRateLimit(limit: 60, period: 600)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/verwaltung/postfaecher')]
	public function postfachAnlegen(#[\SensitiveParameter] array $postfach = [], array $zugriffe = []): DataResponse {
		$art = is_string($postfach['art'] ?? null) ? $postfach['art'] : 'imap';
		if ($art === 'journal' && ($r = $this->ohnePlus('journal'))) {
			return $r;
		}
		if ($art === 'import' && ($r = $this->ohnePlus('postfaecher'))) {
			return $r;
		}
		if (($postfach['auth_art'] ?? '') === 'google_dienst' && ($r = $this->ohnePlus('google_dienstkonto'))) {
			return $r;
		}
		if ($art !== 'import' && in_array($postfach['auth_art'] ?? '', PostfachService::KONTO_ANMELDUNG, true) && ($r = $this->ohnePlus('konto_anmeldung'))) {
			return $r;
		}
		return $this->ausfuehren(function () use ($postfach, $zugriffe) {
			$liste = $this->zugriffeSauber($zugriffe);
			if ($liste !== []) {
				$this->zugriff->zuweisenErlaubt($this->uid());
			}
			$id = $this->postfaecher->anlegen($postfach, $this->uid());
			if ($liste !== []) {
				$this->zugriffeSchreiben($id, $liste);
			}
			return ['id' => $id];
		});
	}

	/**
	 * Mehrere Postfächer auf einmal (Plus): CSV-Zeilen „Adresse;Nextcloud-Nutzer[;Passwort]“, Server und Anmeldeart
	 * aus der Vorlage (z. B. Microsoft-App-Zugang ohne Einzelpasswörter). Bricht ab, sobald das Paket voll ist.
	 *
	 * @param array<array-key, mixed> $vorlage
	 */
	#[Plus('postfaecher')]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[UserRateLimit(limit: 10, period: 600)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/verwaltung/postfaecher/mehrere')]
	public function postfaecherMehrere(#[\SensitiveParameter] string $csv = '', array $vorlage = []): DataResponse {
		if ($r = $this->ohnePlus('postfaecher')) {
			return $r;
		}
		$angelegt = [];
		$fehler = [];
		foreach (array_slice(preg_split('/\r?\n/', trim($csv)) ?: [], 0, 500) as $i => $zeile) {
			if (trim($zeile) === '' || str_starts_with(trim($zeile), '#')) {
				continue;
			}
			$teile = array_map(static fn (?string $x): string => trim((string)$x), str_getcsv($zeile, ';', '"', ''));
			$adresse = $teile[0] ?? '';
			$nutzer = $teile[1] ?? '';
			$d = $vorlage;
			$d['art'] = 'imap';
			$d['name'] = $adresse;
			$d['adresse'] = $adresse;
			$d['benutzer'] = $adresse;
			if (isset($teile[2]) && $teile[2] !== '') {
				$d['passwort'] = $teile[2];
			}
			$r = $this->ausfuehren(function () use ($d, $nutzer) {
				$liste = $nutzer !== '' && $this->zugriff->nutzerGibtEs($nutzer) ? [['art' => 'nutzer', 'wer' => $nutzer]] : [];
				if ($liste !== []) {
					$this->zugriff->zuweisenErlaubt($this->uid());
				}
				$id = $this->postfaecher->anlegen($d, $this->uid());
				if ($liste !== []) {
					$this->zugriffeSchreiben($id, $liste);
				}
				return ['id' => $id];
			});
			/** @var array<string, mixed> $daten */
			$daten = $r->getData();
			if ($r->getStatus() === Http::STATUS_OK) {
				$angelegt[] = $daten['id'] ?? 0;
			} else {
				$fehler[] = ['zeile' => $i + 1, 'fehler' => $daten['fehler'] ?? 'fehler'];
				if (in_array($daten['fehler'] ?? '', ['paket_voll', 'plus_noetig'], true)) {
					break;
				}
			}
		}
		return new DataResponse(['angelegt' => $angelegt, 'fehler' => $fehler]);
	}

	/** @param array<array-key, mixed> $postfach */
	// Plus-Prüfung je nach Eingabe im Code (siehe unten), daher hier ohne Middleware
	#[Gratis]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[ApiRoute(verb: 'PUT', url: '/api/v1/verwaltung/postfaecher/{id}', requirements: ['id' => '\d+'])]
	public function postfachAendern(int $id, #[\SensitiveParameter] array $postfach = []): DataResponse {
		if ($this->postfaecher->roh($id) === null) {
			return self::nichtGefunden();
		}
		return $this->ausfuehren(function () use ($id, $postfach) {
			$this->postfaecher->aendern($id, $postfach, $this->uid());
			return null;
		});
	}

	// Plus-Prüfung je nach Eingabe im Code (siehe unten), daher hier ohne Middleware
	#[Gratis]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/verwaltung/postfaecher/{id}/zustand', requirements: ['id' => '\d+'])]
	public function postfachZustand(int $id, string $zustand = ''): DataResponse {
		if ($this->postfaecher->roh($id) === null) {
			return self::nichtGefunden();
		}
		return $this->ausfuehren(function () use ($id, $zustand) {
			$this->postfaecher->zustandSetzen($id, $zustand, $this->uid());
			return null;
		});
	}

	/** Jetzt abholen (höchstens 25 s im Webaufruf; der Rest läuft im Hintergrund weiter). */
	#[Gratis]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[UserRateLimit(limit: 20, period: 600)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/verwaltung/postfaecher/{id}/abholen', requirements: ['id' => '\d+'])]
	public function postfachAbholen(int $id): DataResponse {
		$p = $this->postfaecher->roh($id);
		if ($p === null) {
			return self::nichtGefunden();
		}
		if (!$this->postfaecher->anmeldungErlaubt($p)) {
			return self::plusNoetig('konto_anmeldung');
		}
		$this->postfaecher->kontingentDurchsetzen();
		$r = $this->abholer->lauf($id, new Zeitbudget(25), true, $this->uid());
		// Von Hand abgeholte Mails sollen sofort auffindbar sein; den Rest erledigt der Index-Job
		if ($r['neu'] > 0) {
			$this->indexer->lauf(new Zeitbudget(10), 500);
		}
		return new DataResponse($r);
	}

	/** Verbindung testen (Assistent): Ordnerliste mit Mailzahl. Speichert nichts. Mit id: gespeicherte Zugangsdaten. */
	#[Gratis]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[UserRateLimit(limit: 20, period: 600)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/verwaltung/postfaecher/test')]
	public function postfachTesten(string $host = '', int $port = 993, string $sicherheit = 'ssl', string $benutzer = '', #[\SensitiveParameter] string $passwort = '', ?int $id = null): DataResponse {
		return $this->ausfuehren(function () use ($host, $port, $sicherheit, $benutzer, $passwort, $id) {
			if ($id !== null && $passwort === '') {
				$p = $this->postfaecher->roh($id) ?? throw new \InvalidArgumentException('unbekannt');
				if (!$this->postfaecher->anmeldungErlaubt($p)) {
					throw new PlusNoetig('konto_anmeldung');
				}
				return ['ordner' => $this->imap->ordnerMitZahl($this->imap->fuerPostfach($id))];
			}
			if (!in_array($sicherheit, ['ssl', 'starttls'], true) || preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$|^\[[0-9a-f:]+\]$/i', $host) !== 1) {
				throw new \InvalidArgumentException('host');
			}
			return ['ordner' => $this->imap->testen(strtolower($host), $port, $sicherheit, $benutzer, $passwort)];
		});
	}

	/** @param array<array-key, mixed> $zugriffe */
	#[Gratis]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[UserRateLimit(limit: 30, period: 600)]
	#[ApiRoute(verb: 'PUT', url: '/api/v1/verwaltung/postfaecher/{id}/zugriffe', requirements: ['id' => '\d+'])]
	public function zugriffeSetzen(int $id, array $zugriffe = []): DataResponse {
		if ($this->postfaecher->roh($id) === null) {
			return self::nichtGefunden();
		}
		return $this->ausfuehren(function () use ($id, $zugriffe) {
			$this->zugriffeSchreiben($id, $this->zugriffeSauber($zugriffe));
			return null;
		});
	}

	/**
	 * @param array<array-key, mixed> $zugriffe
	 * @return list<array{art: string, wer: string}>
	 */
	private function zugriffeSauber(array $zugriffe): array {
		$aus = [];
		foreach (array_slice($zugriffe, 0, 500) as $z) {
			$art = is_array($z) && is_string($z['art'] ?? null) ? $z['art'] : '';
			$wer = is_array($z) && is_string($z['wer'] ?? null) ? $z['wer'] : '';
			if ($art === 'nutzer' && $this->zugriff->nutzerGibtEs($wer)) {
				$aus[$art . ':' . $wer] = ['art' => 'nutzer', 'wer' => $wer];
			} elseif ($art === 'gruppe' && $this->zugriff->gruppeGibtEs($wer)) {
				$aus[$art . ':' . $wer] = ['art' => 'gruppe', 'wer' => $wer];
			} else {
				throw new \InvalidArgumentException('zugriff_unbekannt');
			}
		}
		return array_values($aus);
	}

	// ----- OAuth-Verbindungen -----

	#[Gratis]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/verwaltung/oauth')]
	public function oauthListe(): DataResponse {
		return new DataResponse($this->oauth->verbindungen());
	}

	/** @param array<array-key, mixed> $verbindung */
	// Plus-Prüfung je nach Eingabe im Code (siehe unten), daher hier ohne Middleware
	#[Gratis]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[PasswordConfirmationRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/verwaltung/oauth')]
	public function oauthSpeichern(#[\SensitiveParameter] array $verbindung = [], ?int $id = null): DataResponse {
		if (($verbindung['anbieter'] ?? '') === 'google' && is_string($verbindung['dienstkonto'] ?? null) && $verbindung['dienstkonto'] !== ''
			&& ($r = $this->ohnePlus('google_dienstkonto'))) {
			return $r;
		}
		return $this->ausfuehren(function () use ($verbindung, $id) {
			$neu = $this->oauth->verbindungSpeichern($id, $verbindung);
			$this->protokoll->schreiben('oauth_gespeichert', $this->uid(), null, ['verbindung' => $neu, 'anbieter' => is_string($verbindung['anbieter'] ?? null) ? $verbindung['anbieter'] : '']);
			return ['id' => $neu];
		});
	}

	#[Gratis]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[PasswordConfirmationRequired]
	#[ApiRoute(verb: 'DELETE', url: '/api/v1/verwaltung/oauth/{id}', requirements: ['id' => '\d+'])]
	public function oauthLoeschen(int $id): DataResponse {
		if (!$this->oauth->verbindungLoeschen($id)) {
			return new DataResponse(['fehler' => 'in_benutzung'], Http::STATUS_CONFLICT);
		}
		$this->protokoll->schreiben('oauth_geloescht', $this->uid(), null, ['verbindung' => $id]);
		return new DataResponse(['ok' => true]);
	}

	// ----- Journal-Kennungen -----

	#[Gratis]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/verwaltung/kennungen')]
	public function kennungen(): DataResponse {
		return new DataResponse($this->postfaecher->kennungen());
	}

	/** @param array<array-key, mixed> $kennungen */
	#[Plus('journal')]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[UserRateLimit(limit: 30, period: 600)]
	#[ApiRoute(verb: 'PUT', url: '/api/v1/verwaltung/kennungen')]
	public function kennungenSetzen(array $kennungen = []): DataResponse {
		if ($r = $this->ohnePlus('journal')) {
			return $r;
		}
		return $this->ausfuehren(function () use ($kennungen) {
			$liste = [];
			foreach (array_slice($kennungen, 0, 5000) as $k) {
				$n = is_array($k) && is_string($k['nutzer'] ?? null) ? $k['nutzer'] : '';
				$a = is_array($k) && is_string($k['adresse'] ?? null) ? strtolower(trim($k['adresse'])) : '';
				if (!$this->zugriff->nutzerGibtEs($n) || filter_var($a, FILTER_VALIDATE_EMAIL) === false) {
					throw new \InvalidArgumentException('kennung');
				}
				$liste[] = ['nutzer' => $n, 'adresse' => $a];
			}
			$uid = $this->uid();
			// Eine Journal-Kennung ist Lesezugriff: delegierte Verwalter nie für sich selbst
			$this->zugriff->zuweisenErlaubt($uid);
			$vorher = array_column($this->postfaecher->kennungen(), 'nutzer');
			$this->postfaecher->kennungenSetzen($liste, $uid);
			$this->melder->kennungen($uid, array_values(array_unique(array_merge($vorher, array_column($liste, 'nutzer')))));
			return null;
		});
	}

	// ----- Aufbewahrung -----

	#[Gratis]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/verwaltung/fristen')]
	public function fristen(): DataResponse {
		return new DataResponse([
			'klassen' => $this->regeln->klassen(),
			'saetze' => $this->regeln->vorschlagSaetze(),
			'regeln' => $this->regeln->regeln(),
			'loeschliste' => $this->loeschen->loeschliste(),
			'antraege' => $this->loeschen->antraege(),
			'auto_loeschen' => $this->konfig->autoLoeschen(),
		]);
	}

	#[Plus('fristen')]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/verwaltung/klassen/vorschlag')]
	public function klassenVorschlag(string $land = 'de'): DataResponse {
		if ($r = $this->ohnePlus('fristen')) {
			return $r;
		}
		return $this->ausfuehren(fn () => ['angelegt' => $this->regeln->vorschlagAnlegen($land)]);
	}

	#[Plus('fristen')]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/verwaltung/klassen')]
	public function klasseSpeichern(string $name = '', int $monate = 0, string $beginn = 'jahresende', ?int $id = null): DataResponse {
		if ($r = $this->ohnePlus('fristen')) {
			return $r;
		}
		return $this->ausfuehren(function () use ($id, $name, $monate, $beginn) {
			$neu = $this->regeln->klasseSpeichern($id, $name, $monate, $beginn);
			$this->protokoll->schreiben('klasse', $this->uid(), null, ['klasse' => $neu, 'monate' => $monate, 'beginn' => $beginn]);
			return ['id' => $neu];
		});
	}

	/** @param list<array<array-key, mixed>> $regeln */
	#[Plus('fristen')]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[ApiRoute(verb: 'PUT', url: '/api/v1/verwaltung/regeln')]
	public function regelnSetzen(array $regeln = []): DataResponse {
		if ($r = $this->ohnePlus('fristen')) {
			return $r;
		}
		return $this->ausfuehren(function () use ($regeln) {
			$this->regeln->regelnSetzen($regeln);
			$this->protokoll->schreiben('regeln', $this->uid(), null, ['regeln' => $this->regeln->regeln()]);
			return null;
		});
	}

	/** Fällige Mails löschen (Löschliste geprüft). Auch ohne Plus: laufende Fristen bleiben wirksam (PLAN-0 3.8). */
	#[Gratis]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[PasswordConfirmationRequired]
	#[UserRateLimit(limit: 10, period: 600)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/verwaltung/loeschen')]
	public function loeschen(string $geprueftVon = '', ?int $klasse = null): DataResponse {
		if (trim($geprueftVon) === '') {
			return new DataResponse(['fehler' => 'geprueft_von'], Http::STATUS_BAD_REQUEST);
		}
		$r = $this->loeschen->faelligeLoeschen(mb_substr(trim($geprueftVon), 0, 64), $this->uid(), new Zeitbudget(25), $klasse);
		if ($r['gesperrt'] !== null) {
			// Sicherheit-5 Nr. 117 a: bei einer Abweichung (oder noch nicht ganz geprüfter Kette) wird nichts gelöscht
			return new DataResponse(['fehler' => $r['gesperrt'] === 'kette_ungeprueft' ? 'loeschen_spaeter' : 'loeschen_gesperrt',
				'grund' => $r['gesperrt']], Http::STATUS_CONFLICT);
		}
		return new DataResponse($r);
	}

	#[Gratis]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[PasswordConfirmationRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/verwaltung/loeschantraege/{id}', requirements: ['id' => '\d+'])]
	public function loeschantragEntscheiden(int $id, bool $freigeben = false): DataResponse {
		return $this->ausfuehren(fn () => ['ergebnis' => $this->loeschen->einzelEntscheiden($id, $freigeben, $this->uid())]);
	}

	// ----- Legal Hold -----

	#[Gratis]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/verwaltung/halt')]
	public function haltListe(): DataResponse {
		$liste = $this->filterFuerVerwalter($this->halt->liste(), 'angelegt_von');
		// Name und Grund eines Holds verraten den Fall: für delegierte Verwalter nur die Nummer (Sicherheit-5 Nr. 123)
		if (!$this->gruppen->isAdmin($this->uid())) {
			$uid = $this->uid();
			$liste = array_map(fn (array $h): array => ($h['angelegt_von'] ?? null) === $uid ? $h
				: ['name' => '#' . (is_int($h['id'] ?? null) ? $h['id'] : 0), 'grund' => 'verborgen'] + $h, $liste);
		}
		return new DataResponse($liste);
	}

	/** @param array<array-key, mixed> $filter */
	// Trefferzahl zu beliebigen Suchwörtern über alle Postfächer: protokolliert und gedrosselt
	#[Gratis]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[UserRateLimit(limit: 30, period: 600)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/verwaltung/halt/vorschau')]
	public function haltVorschau(array $filter = []): DataResponse {
		return new DataResponse(['mails' => $this->halt->vorschau($filter, $this->uid())]);
	}

	/** @param array<array-key, mixed> $filter */
	#[Plus('halt')]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/verwaltung/halt')]
	public function haltAnlegen(string $name = '', string $grund = '', array $filter = []): DataResponse {
		if ($r = $this->ohnePlus('halt')) {
			return $r;
		}
		return $this->ausfuehren(fn () => $this->halt->anlegen($name, $grund, $filter, $this->uid()));
	}

	/**
	 * Aufheben beantragen (erste Person, mit Grund). Geht auch ohne Plus (sonst bliebe ein Hold für immer stehen).
	 * Wirksam erst, wenn eine zweite Person bestätigt (haltAufhebungEntscheiden).
	 */
	#[Gratis]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[PasswordConfirmationRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/verwaltung/halt/{id}/aufheben', requirements: ['id' => '\d+'])]
	public function haltAufheben(int $id, string $grund = ''): DataResponse {
		return $this->ausfuehren(fn () => ['antrag' => $this->halt->aufhebungBeantragen($id, $grund, $this->uid())]);
	}

	/** Antrag auf Aufhebung bestätigen (zweite Person) oder ablehnen bzw. zurückziehen. */
	#[Gratis]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[PasswordConfirmationRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/verwaltung/halt/{id}/aufhebung', requirements: ['id' => '\d+'])]
	public function haltAufhebungEntscheiden(int $id, bool $freigeben = false): DataResponse {
		return $this->ausfuehren(function () use ($id, $freigeben) {
			$this->halt->aufhebungEntscheiden($id, $freigeben, $this->uid());
			return null;
		});
	}

	// ----- Prüfer -----

	#[Gratis]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/verwaltung/pruefer')]
	public function prueferListe(): DataResponse {
		return new DataResponse($this->filterFuerVerwalter($this->pruefer->liste(), 'angelegt_von'));
	}

	/** @param array<array-key, mixed> $filter */
	#[Plus('pruefer')]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[PasswordConfirmationRequired]
	#[UserRateLimit(limit: 10, period: 600)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/verwaltung/pruefer')]
	public function prueferAnlegen(string $name = '', int $tage = 30, array $filter = [], bool $darfExport = false): DataResponse {
		if ($r = $this->ohnePlus('pruefer')) {
			return $r;
		}
		if ($darfExport && ($r = $this->ohnePlus('pruefexport'))) {
			return $r;
		}
		// Ein Prüferzugang liest ohne Nextcloud-Konto: anlegen nur volle Admins, alle anderen Admins erfahren es
		if (!$this->gruppen->isAdmin($this->uid())) {
			return new DataResponse(['fehler' => 'nur_admin'], Http::STATUS_FORBIDDEN);
		}
		return $this->ausfuehren(function () use ($name, $tage, $filter, $darfExport) {
			$p = $this->pruefer->anlegen($name, $tage, $filter, $darfExport, $this->uid());
			$this->melder->prueferAngelegt($p['id'], $this->uid());
			return ['id' => $p['id'], 'passwort' => $p['passwort'], 'link' => $this->url->linkToRouteAbsolute('mailarchiv.pruefer.seite', ['token' => $p['token']])];
		});
	}

	#[Gratis]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/verwaltung/pruefer/{id}/sperren', requirements: ['id' => '\d+'])]
	public function prueferSperren(int $id): DataResponse {
		$this->pruefer->sperren($id, $this->uid());
		return new DataResponse(['ok' => true]);
	}

	/** @param array<array-key, mixed> $mails */
	#[Plus('pruefer')]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[ApiRoute(verb: 'PUT', url: '/api/v1/verwaltung/pruefer/{id}/ausnahmen', requirements: ['id' => '\d+'])]
	public function prueferAusnahmen(int $id, array $mails = []): DataResponse {
		if ($r = $this->ohnePlus('pruefer')) {
			return $r;
		}
		// Ausnahmen erweitern den Umfang eines Prüfers wieder: wie das Anlegen nur für echte Admins (Sicherheit-3 Nr. 79)
		if (!$this->gruppen->isAdmin($this->uid())) {
			return new DataResponse(['fehler' => 'nur_admin'], Http::STATUS_FORBIDDEN);
		}
		$ids = [];
		foreach ($mails as $m) {
			if (is_numeric($m) && (int)$m > 0) {
				$ids[] = (int)$m;
			}
		}
		$this->pruefer->ausnahmenSetzen($id, $ids, $this->uid());
		return new DataResponse(['ok' => true]);
	}

	// ----- Einsicht (Freigabe durch zweite Person) -----

	#[Gratis]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/verwaltung/einsicht')]
	public function einsichtListe(): DataResponse {
		return new DataResponse(array_map(fn (array $e): array => $e + [
			'antragsteller_name' => $this->anzeigename($e['antragsteller'] ?? null),
			'freigabe_von_name' => $this->anzeigename($e['freigabe_von'] ?? null),
		], $this->filterFuerVerwalter($this->einsicht->liste(null), 'antragsteller')));
	}

	// Plus-Prüfung je nach Eingabe im Code (siehe unten), daher hier ohne Middleware
	#[Gratis]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[PasswordConfirmationRequired]
	#[ApiRoute(verb: 'POST', url: '/api/v1/verwaltung/einsicht/{id}', requirements: ['id' => '\d+'])]
	public function einsichtEntscheiden(int $id, bool $freigeben = false): DataResponse {
		if ($freigeben && ($r = $this->ohnePlus('revision'))) {
			return $r;
		}
		return $this->ausfuehren(function () use ($id, $freigeben) {
			$this->einsicht->entscheiden($id, $freigeben, $this->uid());
			return null;
		});
	}

	// ----- Import -----

	#[Gratis]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/verwaltung/auftraege')]
	public function auftraege(): DataResponse {
		return new DataResponse($this->auftraege->liste());
	}

	/** Import aus den eigenen Nextcloud-Dateien (.eml, .mbox, .zip) – auch gratis (in das eine Postfach). */
	#[Gratis]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[UserRateLimit(limit: 20, period: 600)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/verwaltung/import')]
	public function importStarten(int $postfach = 0, string $pfad = ''): DataResponse {
		return $this->ausfuehren(function () use ($postfach, $pfad) {
			try {
				return ['id' => $this->import->beantragen($postfach, $this->uid(), $pfad)];
			} catch (\OCP\Files\NotFoundException|\OCP\Files\NotPermittedException) {
				// NotPermitted: ungültiger Pfad, z. B. mit „..“ – kein Serverfehler
				throw new \InvalidArgumentException('datei');
			}
		});
	}

	#[Gratis]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/verwaltung/auftraege/{id}/abbrechen', requirements: ['id' => '\d+'])]
	public function auftragAbbrechen(int $id): DataResponse {
		return $this->auftraege->abbrechen($id, $this->uid()) ? new DataResponse(['ok' => true]) : self::nichtGefunden();
	}

	// ----- Integrität -----

	#[Gratis]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/verwaltung/integritaet')]
	public function integritaet(): DataResponse {
		[$seq, $kopf] = $this->protokoll->kopf();
		return new DataResponse([
			'seq' => $seq,
			'kopf' => $kopf,
			'siegel' => $this->siegel->liste(60),
			'letzte_pruefung' => $this->appConfig->getValueInt(Application::APP_ID, 'letzte_pruefung', 0) ?: null,
			'letzte_pruefung_ergebnis' => $this->appConfig->getValueString(Application::APP_ID, 'letzte_pruefung_ergebnis', ''),
			'anker_plus' => $this->lizenz->hat('anker'),
			// letzter Grund, warum kein Zeitstempel kam (nur ob, nicht die Technik: die Seite sagt „wird nachgeholt“)
			'anker_fehler' => $this->anker?->letzterFehler() !== null,
			'zeitstempel' => $this->zeitstempel->anzeige(),
		]);
	}

	/**
	 * RFC-3161-Zeitstempel einstellen: an/aus, eigene Stelle (URL und Wurzel als PEM) oder die eingebaute.
	 * Einschalten und eine eigene Stelle sind Plus „zeitstempel“; Ausschalten geht immer. Nur volle Admins: die
	 * Stelle bestimmt, wohin der Hash jedes Tagessiegels geht und wem die Prüfung vertraut.
	 *
	 * @param array<array-key, mixed> $zeitstempel an, eigen, url, wurzel
	 */
	// Plus-Prüfung je nach Eingabe im Code, daher hier ohne Middleware
	#[Gratis]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[PasswordConfirmationRequired]
	#[UserRateLimit(limit: 20, period: 600)]
	#[ApiRoute(verb: 'PUT', url: '/api/v1/verwaltung/zeitstempel')]
	public function zeitstempelSetzen(array $zeitstempel = []): DataResponse {
		if ((($zeitstempel['an'] ?? null) === true || ($zeitstempel['eigen'] ?? null) === true) && ($r = $this->ohnePlus('zeitstempel'))) {
			return $r;
		}
		// Eigene Stelle heißt: der Server ruft eine frei gewählte Adresse auf – nur echte Administratoren, keine Delegierten
		if (!$this->gruppen->isAdmin($this->uid())) {
			return new DataResponse(['fehler' => 'nur_admin'], Http::STATUS_FORBIDDEN);
		}
		$fehler = $this->zeitstempel->setzen($zeitstempel, $this->uid());
		if ($fehler !== []) {
			return new DataResponse(['fehler' => 'zeitstempel_' . $fehler[0], 'felder' => $fehler], Http::STATUS_BAD_REQUEST);
		}
		return new DataResponse($this->zeitstempel->anzeige());
	}

	#[Gratis]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[UserRateLimit(limit: 6, period: 600)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/verwaltung/integritaet/pruefen')]
	public function integritaetPruefen(bool $voll = false): DataResponse {
		return new DataResponse($this->pruefung->pruefen($voll, new Zeitbudget(25), $this->uid()));
	}

	#[Gratis]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[UserRateLimit(limit: 6, period: 3600)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/verwaltung/integritaet/siegel')]
	public function siegelJetzt(): DataResponse {
		return new DataResponse(['siegel' => $this->siegel->siegeln(true)]);
	}

	// ----- Protokoll -----

	#[Gratis]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/verwaltung/protokoll')]
	public function protokoll(string $art = '', string $akteur = '', ?int $von = null, ?int $bis = null, int $offset = 0): DataResponse {
		$f = [];
		if ($art !== '') {
			$f['art'] = $art;
		}
		if ($akteur !== '') {
			$f['akteur'] = $akteur;
		}
		if ($von !== null) {
			$f['von'] = $von;
		}
		if ($bis !== null) {
			$f['bis'] = $bis;
		}
		return new DataResponse($this->protokoll->liste($f, max(0, $offset), 100, $this->gruppen->isAdmin($this->uid())));
	}

	// ----- Einstellungen -----

	/** @param array<array-key, mixed> $einstellungen */
	// Plus-Prüfung je nach Eingabe im Code (siehe unten), daher hier ohne Middleware
	#[Gratis]
	#[AuthorizedAdminSetting(settings: AdminSettings::class)]
	#[ApiRoute(verb: 'PUT', url: '/api/v1/verwaltung/einstellungen')]
	public function einstellungen(array $einstellungen = []): DataResponse {
		// Zeitanker einschalten ist eine Plus-Aktion; Ausschalten geht immer. Er ist ab Werk an, und die Seite schickt
		// immer alle Felder: ein unveränderter Wert darf das Speichern der anderen ohne Plus nicht verhindern
		if (($einstellungen['anker_an'] ?? null) === true && !$this->konfig->ankerAn() && ($r = $this->ohnePlus('anker'))) {
			return $r;
		}
		// Schutzrelevante Einstellungen nur für volle Admins, nicht delegierte: lokale Server (Weg ins interne Netz),
		// Revisionsgruppe (wer Einsicht beantragen darf), automatisches Löschen und Empfänger der Tagessiegel
		if (!$this->gruppen->isAdmin($this->uid()) && self::schutzGeaendert($einstellungen, $this->konfig->alle())) {
			return new DataResponse(['fehler' => 'nur_admin'], Http::STATUS_FORBIDDEN);
		}
		if (is_string($einstellungen['revisor_gruppe'] ?? null) && $einstellungen['revisor_gruppe'] !== ''
			&& !$this->zugriff->gruppeGibtEs($einstellungen['revisor_gruppe'])) {
			return new DataResponse(['fehler' => 'gruppe'], Http::STATUS_BAD_REQUEST);
		}
		if (is_string($einstellungen['siegel_empfaenger'] ?? null)) {
			foreach (array_filter(array_map('trim', explode(',', $einstellungen['siegel_empfaenger']))) as $a) {
				if (filter_var($a, FILTER_VALIDATE_EMAIL) === false) {
					return new DataResponse(['fehler' => 'siegel_empfaenger'], Http::STATUS_BAD_REQUEST);
				}
			}
		}
		$vorher = $this->konfig->alle();
		$this->konfig->setzen($einstellungen);
		$nachher = $this->konfig->alle();
		$geaendert = [];
		foreach ($nachher as $k => $v) {
			if (($vorher[$k] ?? null) !== $v) {
				$geaendert[$k] = $v;
			}
		}
		if ($geaendert !== []) {
			$this->protokoll->schreiben('einstellungen', $this->uid(), null, $geaendert);
		}
		return new DataResponse($nachher);
	}

	/**
	 * Suchwörter und Adressen von Holds, Prüferzugängen und Einsichten sehen nur echte Admins und wer den Eintrag selbst
	 * angelegt hat: ein delegierter Verwalter erführe sonst, wonach Revision oder Prüfer suchen (Sicherheit-4, Rest von 79).
	 *
	 * @param list<array<string, mixed>> $liste
	 * @return list<array<string, mixed>>
	 */
	/** Anzeigename zu einer Nutzer-ID; gelöschte Nutzer: die ID. */
	private function anzeigename(mixed $uid): ?string {
		if (!is_string($uid) || $uid === '') {
			return null;
		}
		$name = $this->nutzer->get($uid)?->getDisplayName();
		return $name === null || trim($name) === '' ? $uid : $name;
	}

	private function filterFuerVerwalter(array $liste, string $eigenFeld): array {
		$uid = $this->uid();
		if ($this->gruppen->isAdmin($uid)) {
			return $liste;
		}
		return array_map(function (array $e) use ($uid, $eigenFeld): array {
			if (($e[$eigenFeld] ?? null) !== $uid && is_array($e['filter'] ?? null)) {
				$e['filter'] = ProtokollService::filterVerbergen($e['filter']);
			}
			return $e;
		}, $liste);
	}
}
