<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Abholung;

use OCA\MailArchiv\Db\Zeile;
use OCA\MailArchiv\OAuth\OAuthFehler;
use OCA\MailArchiv\Service\Archivierer;
use OCA\MailArchiv\Service\Konfig;
use OCA\MailArchiv\Service\PostfachService;
use OCA\MailArchiv\Service\ProtokollService;
use OCA\MailArchiv\Service\ZugriffService;
use OCA\MailArchiv\Speicher\SpeicherVerwaltung;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\ITempManager;
use Psr\Log\LoggerInterface;

/**
 * Holt ein Postfach ab: alle Ordner (außer ausgeschlossenen), je Ordner ab der letzten UID, in Paketen zu 25 Mails.
 * Nach jeder Mail wird der Stand (letzte UID) geschrieben, so kann jeder Lauf mitten im Ordner enden und fortsetzen.
 * Jede neue UID wird geladen; ob die Mail schon archiviert ist, entscheidet allein ihre Prüfsumme (SHA-256).
 * UIDVALIDITY geändert: Ordner neu durchgehen; eine Mail, deren altes Vorkommen im Ordner denselben Vorab-Schlüssel hat,
 * wird nicht neu geladen – je altem Vorkommen höchstens einmal.
 * Auf dem Server wird nichts verändert – außer beim Journal-Postfach mit Lösch-Option, und nur für Mails, deren Datei
 * archiviert und nachgeprüft ist.
 * Ins Nextcloud-Log kommen nur Postfach-ID, Ordner-Hash, Fehlercode – keine Adressen, Betreffs, Inhalte, Geheimnisse.
 */
class Abholer {
	public const PAKET = 25;

	public function __construct(
		private ImapFabrik $fabrik,
		private PostfachService $postfaecher,
		private Archivierer $archivierer,
		private ProtokollService $protokoll,
		private SpeicherVerwaltung $speicher,
		private Konfig $konfig,
		private ITempManager $temp,
		private ITimeFactory $zeit,
		private LoggerInterface $log,
	) {
	}

	/**
	 * @param bool $tagesgrenze Hintergrundjob: höchstens Konfig::tagesgrenze() neue Mails je Postfach und Tag
	 * @return array{neu: int, bekannt: int, uebersprungen: int, fertig: bool, fehler: ?string}
	 */
	public function lauf(int $postfachId, Zeitbudget $budget, bool $tagesgrenze, string $akteur): array {
		$ergebnis = ['neu' => 0, 'bekannt' => 0, 'uebersprungen' => 0, 'fertig' => false, 'fehler' => null];
		$marke = bin2hex(random_bytes(8));
		if (!$this->postfaecher->sperren($postfachId, $marke)) {
			$ergebnis['fehler'] = 'laeuft_schon';
			return $ergebnis;
		}
		$verbindung = null;
		try {
			$p = $this->postfaecher->roh($postfachId);
			if ($p === null || !in_array(Zeile::str($p, 'zustand'), ['aktiv', 'fehler'], true) || Zeile::str($p, 'art') === 'import') {
				$ergebnis['fehler'] = 'nicht_aktiv';
				return $ergebnis;
			}
			// Google- oder Microsoft-Anmeldung ohne Plus und ohne Bestandsschutz: nichts abholen (kontingentDurchsetzen
			// pausiert das Postfach; hier greift die Sperre auch für „Jetzt abholen“ und occ)
			if (!$this->postfaecher->anmeldungErlaubt($p)) {
				$ergebnis['fehler'] = 'plus_konto_anmeldung';
				return $ergebnis;
			}
			$grenze = $tagesgrenze ? max(0, $this->konfig->tagesgrenze() - $this->postfaecher->heuteGeholt($postfachId)) : PHP_INT_MAX;
			$postfach = [
				'id' => $postfachId,
				'adresse' => Zeile::strOderNull($p, 'adresse'),
				'art' => Zeile::str($p, 'art'),
				'klasse_id' => Zeile::intOderNull($p, 'klasse_id'),
			];
			// null = Vorgabe (Spam und Entwürfe aus), sonst die gespeicherte Liste
			$aus = Zeile::strOderNull($p, 'ordner_aus') === null ? null : array_map('strtolower', ZugriffService::strListe(Zeile::json($p, 'ordner_aus')));
			$verbindung = $this->fabrik->fuerPostfach($postfachId);
			$fertig = true;
			foreach ($verbindung->ordner() as $o) {
				if ($aus === null ? ImapFabrik::vorgabeAus($o) : (in_array(strtolower($o['pfad']), $aus, true) || in_array(strtolower($o['anzeige']), $aus, true))) {
					continue;
				}
				if ($budget->abgelaufen() || $ergebnis['neu'] >= $grenze) {
					$fertig = false;
					break;
				}
				$r = $this->ordner($verbindung, $postfach, $o['pfad'], $budget, $grenze - $ergebnis['neu'], $akteur, $marke);
				$ergebnis['neu'] += $r['neu'];
				$ergebnis['bekannt'] += $r['bekannt'];
				$ergebnis['uebersprungen'] += $r['uebersprungen'];
				if (!$r['fertig']) {
					$fertig = false;
					break;
				}
			}
			$tage = Zeile::intOderNull($p, 'server_loeschen_tage');
			if ($fertig && $postfach['art'] === 'journal' && $tage !== null && $tage > 0) {
				$this->journalAufraeumen($verbindung, $postfachId, $tage, $akteur);
			}
			$ergebnis['fertig'] = $fertig;
			$verbindung->abmelden();
			$this->postfaecher->laufErgebnis($postfachId, null, $ergebnis['neu']);
		} catch (ImapFehler|OAuthFehler $e) {
			$code = $e->getMessage();
			$ergebnis['fehler'] = $code;
			$text = $e instanceof ImapFehler && $e->serverText() !== '' ? $code . ': ' . $e->serverText() : ($e instanceof OAuthFehler && $e->anbieterCode !== '' ? $code . ': ' . $e->anbieterCode : $code);
			$this->postfaecher->laufErgebnis($postfachId, $text, $ergebnis['neu']);
			$this->log->warning('mailarchiv: Abholung fehlgeschlagen', ['app' => 'mailarchiv', 'postfach' => $postfachId, 'fehler' => $code]);
		} catch (\Throwable $e) {
			$ergebnis['fehler'] = 'intern';
			$this->postfaecher->laufErgebnis($postfachId, 'intern: ' . get_class($e), $ergebnis['neu']);
			$this->log->error('mailarchiv: Abholung abgebrochen', ['app' => 'mailarchiv', 'postfach' => $postfachId, 'klasse' => get_class($e), 'code' => $e->getMessage()]);
		} finally {
			$verbindung?->abmelden();
			$this->postfaecher->entsperren($postfachId, $marke);
		}
		return $ergebnis;
	}

	/**
	 * @param array{id: int, adresse: ?string, art: string, klasse_id: ?int} $postfach
	 * @return array{neu: int, bekannt: int, uebersprungen: int, fertig: bool}
	 */
	private function ordner(ImapVerbindung $v, array $postfach, string $pfad, Zeitbudget $budget, int $grenze, string $akteur, string $marke): array {
		$r = ['neu' => 0, 'bekannt' => 0, 'uebersprungen' => 0, 'fertig' => true];
		$ordner = $this->postfaecher->ordner($postfach['id'], $pfad);
		$stand = $v->oeffnen($pfad);
		$letzte = $ordner['letzte_uid'];
		if ($ordner['uidvalidity'] !== null && $ordner['uidvalidity'] !== $stand['uidvalidity']) {
			// Server hat die UIDs neu vergeben: alte Vorkommen beiseitelegen und von vorn beginnen. Der neue Stand wird
			// sofort geschrieben, damit ein abgebrochener Lauf nicht noch einmal „wechselt“.
			$letzte = 0;
			$this->archivierer->vorkommenAltern($ordner['id']);
			$this->postfaecher->ordnerStand($ordner['id'], $stand['uidvalidity'], 0);
			$this->protokoll->schreiben('uidvalidity', $akteur, null, ['postfach' => $postfach['id'], 'ordner' => substr(hash('sha256', $pfad), 0, 12)]);
		}
		// Die Vorab-Abkürzung gilt nur, solange alte Vorkommen auf ihren Neudurchlauf warten (Sicherheit-6 Nr. 127)
		$neudurchlauf = $this->archivierer->hatAlteVorkommen($ordner['id']);
		if ($stand['exists'] === 0) {
			$this->postfaecher->ordnerStand($ordner['id'], $stand['uidvalidity'], $letzte);
			return $r;
		}
		$uids = $v->uids($letzte + 1);
		$max = $this->konfig->maxGroesse();
		foreach (array_chunk($uids, self::PAKET) as $paket) {
			if ($budget->abgelaufen() || $r['neu'] >= $grenze) {
				$r['fertig'] = false;
				break;
			}
			if (!$this->postfaecher->sperreVerlaengern($postfach['id'], $marke)) {
				// Sperre verloren (anderer Lauf hat übernommen): sofort aufhören, nichts doppelt ablegen
				$r['fertig'] = false;
				break;
			}
			$kopf = $v->kopfdaten($paket);
			foreach ($paket as $uid) {
				if ($r['neu'] >= $grenze) {
					$r['fertig'] = false;
					break 2;
				}
				$k = $kopf[$uid] ?? null;
				if ($k === null) {
					// UID inzwischen gelöscht
					$letzte = $uid;
					continue;
				}
				$vorab = Archivierer::vorabSchluessel($k['msgid'], $k['eingang'], $k['groesse']);
				// Jede neue UID wird geladen, die Prüfsumme entscheidet. Message-ID, Eingang und Größe bestimmt der Absender
				// mit; über sie allein könnte er eine zweite Mail mit anderem Inhalt am Archiv vorbeischleusen (Nr. 127).
				// Ausnahme: Neudurchlauf nach UIDVALIDITY-Wechsel, je altem Vorkommen höchstens einmal.
				if ($neudurchlauf && $vorab !== null && $this->archivierer->altesVorkommenUebernehmen($postfach['id'], $ordner['id'], $vorab, $uid)) {
					$r['bekannt']++;
					$letzte = $uid;
					$this->postfaecher->ordnerStand($ordner['id'], $stand['uidvalidity'], $letzte);
					continue;
				}
				if ($k['groesse'] > $max) {
					$this->protokoll->schreiben('uebersprungen', $akteur, null, ['postfach' => $postfach['id'], 'grund' => 'zu_gross', 'groesse' => $k['groesse']]);
					$this->postfaecher->uebersprungenZaehlen($postfach['id']);
					$r['uebersprungen']++;
					$letzte = $uid;
					$this->postfaecher->ordnerStand($ordner['id'], $stand['uidvalidity'], $letzte);
					continue;
				}
				$datei = $this->temp->getTemporaryFile('.eml');
				if ($datei === false) {
					throw new \RuntimeException('temp');
				}
				try {
					$h = fopen($datei, 'wb');
					if ($h === false) {
						throw new \RuntimeException('temp');
					}
					$ctx = hash_init('sha256');
					$groesse = 0;
					try {
						// Grenze auch für die tatsächlich gesendeten Bytes, nicht nur für die angekündigte Größe
						$gefunden = $v->roh($uid, function (string $teil) use ($h, $ctx, &$groesse): void {
							hash_update($ctx, $teil);
							$groesse += strlen($teil);
							fwrite($h, $teil);
						}, $max);
					} catch (ImapFehler $e) {
						if ($e->getMessage() === 'zu_gross') {
							// Server schickt mehr als angekündigt: Mail überspringen, Verbindung ist danach unbrauchbar
							fclose($h);
							$this->protokoll->schreiben('uebersprungen', $akteur, null, ['postfach' => $postfach['id'], 'grund' => 'zu_gross_gesendet']);
							$this->postfaecher->uebersprungenZaehlen($postfach['id']);
							$this->postfaecher->ordnerStand($ordner['id'], $stand['uidvalidity'], $uid);
						}
						throw $e;
					}
					fclose($h);
					if (!$gefunden) {
						$letzte = $uid;
						continue;
					}
					$sha = hash_final($ctx);
					$a = $this->archivierer->ablegen($datei, $sha, $groesse, $postfach, $ordner['id'], $uid, $vorab, $k['eingang'], 'archiviert', $akteur, $pfad);
					if ($a['neu']) {
						$r['neu']++;
					} else {
						$r['bekannt']++;
					}
				} finally {
					@unlink($datei);
				}
				$letzte = $uid;
				$this->postfaecher->ordnerStand($ordner['id'], $stand['uidvalidity'], $letzte);
			}
		}
		$this->postfaecher->ordnerStand($ordner['id'], $stand['uidvalidity'], $letzte);
		return $r;
	}

	/**
	 * Journal-Postfach: Mails, die älter als N Tage sind, auf dem Server löschen – nur wenn die Mail archiviert ist und
	 * die abgelegte Datei jetzt noch dieselbe Prüfsumme hat (nachgeprüft).
	 */
	private function journalAufraeumen(ImapVerbindung $v, int $postfachId, int $tage, string $akteur): void {
		$grenze = $this->zeit->getTime() - $tage * 86400;
		foreach ($v->ordner() as $o) {
			if (strtoupper($o['pfad']) !== 'INBOX') {
				continue;
			}
			$ordner = $this->postfaecher->ordner($postfachId, $o['pfad']);
			$v->oeffnen($o['pfad'], true);
			$geloescht = 0;
			foreach (array_slice($v->uidsVor($grenze), 0, 500) as $uid) {
				if ($uid > $ordner['letzte_uid']) {
					continue;
				}
				$mail = $this->archivierer->mailZuUid($ordner['id'], $uid);
				if ($mail === null || !$this->nachgeprueft($mail['schluessel'], $mail['speicher'], $mail['sha256'])) {
					continue;
				}
				$v->loeschen($uid);
				$geloescht++;
			}
			if ($geloescht > 0) {
				$this->protokoll->schreiben('server_geloescht', $akteur, null, ['postfach' => $postfachId, 'anzahl' => $geloescht]);
			}
		}
	}

	private function nachgeprueft(string $schluessel, string $speicher, string $sha): bool {
		try {
			$s = $this->speicher->fuer($speicher)->lesen($schluessel);
			$ctx = hash_init('sha256');
			hash_update_stream($ctx, $s);
			fclose($s);
			return hash_equals($sha, hash_final($ctx));
		} catch (\Throwable) {
			return false;
		}
	}
}
