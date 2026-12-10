<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Abholung;

use OCA\MailArchiv\Db\Zeile;
use OCA\MailArchiv\OAuth\OAuthService;
use OCA\MailArchiv\Service\Konfig;
use OCA\MailArchiv\Service\PostfachService;
use OCP\ICertificateManager;

/**
 * Baut angemeldete IMAP-Verbindungen. Zertifikate werden gegen den Zertifikatsspeicher der Nextcloud geprüft
 * (System-CAs plus eigene über „occ security:certificates:import“). Nur erlaubte Ports (143, 993, config.php) und
 * keine privaten/lokalen Adressen, außer die Verwaltung erlaubt sie (Serveradresse, gegen DNS-Rebinding).
 */
class ImapFabrik {
	public function __construct(
		private ICertificateManager $zertifikate,
		private PostfachService $postfaecher,
		private OAuthService $oauth,
		private Konfig $konfig,
		private Serveradresse $adresse,
	) {
	}

	public function neu(): ImapVerbindung {
		return new ImapVerbindung($this->zertifikate->getAbsoluteBundlePath());
	}

	public function fuerPostfach(int $postfachId): ImapVerbindung {
		$p = $this->postfaecher->roh($postfachId) ?? throw new ImapFehler('postfach');
		$port = Zeile::int($p, 'port');
		if (!in_array($port, $this->konfig->erlaubtePorts(), true)) {
			throw new ImapFehler('port');
		}
		$host = Zeile::str($p, 'host');
		$sicherheit = Zeile::str($p, 'sicherheit');
		$auth = Zeile::str($p, 'auth_art');
		$pw = '';
		if ($auth === 'passwort') {
			// Das Passwort gehört zu genau einem Ziel; wurde Server, Port, Verfahren oder Benutzer geändert, geht es nicht raus
			$g = $this->postfaecher->geheimnis($postfachId);
			$gespeichert = $g['passwort'] ?? null;
			$pw = is_string($gespeichert) ? $gespeichert : '';
			if ($pw === '' || ($g['ziel'] ?? null) !== PostfachService::ziel($host, $port, $sicherheit, Zeile::str($p, 'benutzer'))) {
				throw new ImapFehler('kein_passwort');
			}
		} else {
			$fest = $this->konfig->oauthHost($auth);
			if ($fest === null || $host !== $fest) {
				throw new ImapFehler('oauth_host');
			}
		}
		$ip = $this->adresse->pruefen($host, $this->konfig->lokaleServerErlaubt());
		$v = $this->neu();
		$v->verbinden($host, $port, $sicherheit, $ip);
		if ($auth === 'passwort') {
			$v->anmeldenPasswort(Zeile::str($p, 'benutzer'), $pw);
		} else {
			$v->anmeldenXoauth2(Zeile::str($p, 'benutzer'), $this->oauth->token($postfachId));
		}
		return $v;
	}

	/**
	 * Verbindung mit noch nicht gespeicherten Angaben testen (Assistent Schritt 2).
	 *
	 * @return list<array{pfad: string, anzeige: string, attribute: list<string>, mails: int, vorgabe_aus: bool}>
	 */
	public function testen(string $host, int $port, string $sicherheit, string $benutzer, #[\SensitiveParameter] string $passwort): array {
		if (!in_array($port, $this->konfig->erlaubtePorts(), true)) {
			throw new ImapFehler('port');
		}
		$ip = $this->adresse->pruefen($host, $this->konfig->lokaleServerErlaubt());
		$v = $this->neu();
		$v->verbinden($host, $port, $sicherheit, $ip);
		$v->anmeldenPasswort($benutzer, $passwort);
		return $this->ordnerMitZahl($v);
	}

	/** @return list<array{pfad: string, anzeige: string, attribute: list<string>, mails: int, vorgabe_aus: bool}> */
	public function ordnerMitZahl(ImapVerbindung $v): array {
		$aus = [];
		foreach (array_slice($v->ordner(), 0, 200) as $o) {
			$aus[] = $o + ['mails' => $v->anzahl($o['pfad']), 'vorgabe_aus' => self::vorgabeAus($o)];
		}
		$v->abmelden();
		return $aus;
	}

	/** Vorgabe beim Abholen: Spam/Junk und Entwürfe aus, Papierkorb bleibt an (sonst fehlen früh gelöschte Mails). */
	public static function vorgabeAus(array $ordner): bool {
		/** @var list<string> $attr */
		$attr = $ordner['attribute'] ?? [];
		if (in_array('\\junk', $attr, true) || in_array('\\drafts', $attr, true)) {
			return true;
		}
		$name = strtolower((string)($ordner['anzeige'] ?? ''));
		$letzter = basename(str_replace(['.', '\\'], '/', $name));
		return in_array($letzter, ['spam', 'junk', 'junk-e-mail', 'junk e-mail', 'drafts', 'entwürfe', 'entwuerfe', 'brouillons', 'bozze', 'borradores', 'concepten', 'kladder', 'kopie robocze'], true);
	}
}
