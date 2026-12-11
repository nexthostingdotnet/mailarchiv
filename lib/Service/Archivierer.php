<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Service;

use OCA\MailArchiv\Db\Zeile;
use OCA\MailArchiv\Mime\Adressen;
use OCA\MailArchiv\Mime\MailInhalt;
use OCA\MailArchiv\Mime\MimeLeser;
use OCA\MailArchiv\Mime\MimeTeil;
use OCA\MailArchiv\Speicher\SpeicherVerwaltung;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Legt eine Mail ab: Datei (unverändert, Schlüssel = SHA-256), Zeile ma_mail, Vorkommen, Protokolleintrag.
 * Gleiche Bytes ergeben eine Datei und mehrere Vorkommen. Kopfdaten für die Liste kommen sofort, Adressen, Anhänge
 * und Wörter füllt danach der IndexJob.
 */
class Archivierer {
	public function __construct(
		private IDBConnection $db,
		private SpeicherVerwaltung $speicher,
		private ProtokollService $protokoll,
		private RegelService $regeln,
		private ITimeFactory $zeit,
		private HaltService $halt,
	) {
	}

	/**
	 * @param array{id: int, adresse: ?string, art: string, klasse_id: ?int} $postfach
	 * @return array{id: int, neu: bool, ausgeschlossen: bool}
	 */
	public function ablegen(string $datei, string $sha, int $groesse, array $postfach, int $ordnerId, int $uid, ?string $vorab, ?int $eingang, string $quelle, string $akteur, string $ordnerPfad = ''): array {
		$vorhanden = $this->mailNachSha($sha);
		if ($vorhanden !== null) {
			$this->vorkommen($vorhanden, $postfach['id'], $ordnerId, $uid, $vorab, 'ein');
			$this->fristAngleichen($vorhanden, $datei, $postfach, $ordnerPfad, $sha, $akteur);
			return ['id' => $vorhanden, 'neu' => false, 'ausgeschlossen' => false];
		}

		$kopf = $this->kopf($datei);
		$von = Adressen::lesen($kopf->kopfRoh('from'))[0] ?? null;
		$an = array_merge(Adressen::lesen($kopf->kopfRoh('to')), Adressen::lesen($kopf->kopfRoh('cc')));
		$betreff = mb_substr($kopf->kopfText('subject') ?? '', 0, 500);
		$jetzt = $this->zeit->getTime();
		// datum ist nur Anzeige (Date-Kopf des Absenders). Die Frist zählt ab dem Eingang beim Archiv, sonst könnte ein
		// Absender mit „Date: 2005“ die Mail sofort fällig machen.
		$datum = MailInhalt::datum($kopf->kopfRoh('date')) ?? $eingang ?? $jetzt;
		$msgid = $kopf->kopfRoh('message-id');

		[$klasseId, $aus, $regelId] = $this->regeln->einordnen($postfach, [
			'absender' => $von['adresse'] ?? '',
			'empfaenger' => array_map(fn (array $a): string => $a['adresse'], $an),
			'betreff' => $betreff,
			'ordner' => $ordnerPfad,
		]);
		if ($aus) {
			$this->protokoll->schreiben('ausgeschlossen', $akteur, $sha, ['postfach' => $postfach['id'], 'regel' => $regelId, 'groesse' => $groesse]);
			$this->vorkommen(null, $postfach['id'], $ordnerId, $uid, $vorab, 'ein');
			return ['id' => 0, 'neu' => false, 'ausgeschlossen' => true];
		}

		$strom = fopen($datei, 'rb');
		if ($strom === false) {
			throw new \RuntimeException('temp_lesen');
		}
		try {
			$schluessel = $this->speicher->aktiv()->schreiben($strom, $sha, $groesse);
		} finally {
			// Nextcloud schließt den Strom beim Schreiben ins App-Daten-Verzeichnis selbst (View::file_put_contents)
			if (get_resource_type($strom) === 'stream') {
				fclose($strom);
			}
		}

		$richtung = ($von !== null && $postfach['adresse'] !== null && strtolower($postfach['adresse']) === $von['adresse']) ? 'aus' : 'ein';
		$frist = $klasseId === null ? null : $this->regeln->fristFuer($klasseId, $jetzt);
		$qb = $this->db->getQueryBuilder();
		$qb->insert('ma_mail')->values([
			'sha256' => $qb->createNamedParameter($sha),
			'groesse' => $qb->createNamedParameter($groesse, IQueryBuilder::PARAM_INT),
			'msgid_hash' => $qb->createNamedParameter($msgid === null ? null : hash('sha256', trim($msgid))),
			'datum' => $qb->createNamedParameter($datum, IQueryBuilder::PARAM_INT),
			'eingang' => $qb->createNamedParameter($eingang, IQueryBuilder::PARAM_INT),
			'archiviert_am' => $qb->createNamedParameter($jetzt, IQueryBuilder::PARAM_INT),
			'absender' => $qb->createNamedParameter($von === null ? null : mb_substr($von['adresse'], 0, 255)),
			'absender_name' => $qb->createNamedParameter($von === null ? null : mb_substr($von['name'], 0, 255)),
			'betreff' => $qb->createNamedParameter($betreff),
			'empfaenger_kurz' => $qb->createNamedParameter(mb_substr(implode(', ', array_slice(array_map(fn (array $a): string => $a['adresse'], $an), 0, 10)), 0, 500)),
			'speicher' => $qb->createNamedParameter($this->speicher->aktiv()->art()),
			'speicher_schluessel' => $qb->createNamedParameter($schluessel),
			'klasse_id' => $qb->createNamedParameter($klasseId, IQueryBuilder::PARAM_INT),
			'frist_bis' => $qb->createNamedParameter($frist, IQueryBuilder::PARAM_INT),
			'quelle' => $qb->createNamedParameter($quelle === 'importiert' ? 'import' : 'abruf'),
			'journal' => $qb->createNamedParameter($postfach['art'] === 'journal' ? 1 : 0, IQueryBuilder::PARAM_INT),
			'index_stand' => $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT),
		]);
		try {
			$qb->executeStatement();
			$id = $qb->getLastInsertId();
		} catch (DbException $e) {
			if ($e->getReason() !== DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw $e;
			}
			$id = $this->mailNachSha($sha) ?? throw $e;
			$this->vorkommen($id, $postfach['id'], $ordnerId, $uid, $vorab, $richtung);
			return ['id' => $id, 'neu' => false, 'ausgeschlossen' => false];
		}
		$this->vorkommen($id, $postfach['id'], $ordnerId, $uid, $vorab, $richtung);
		// Mail-ID, Frist und Eingang im Anlage-Eintrag: die Integritätsprüfung gleicht damit Zeilen und Fristen ab
		$this->protokoll->schreiben($quelle, $akteur, $sha, ['postfach' => $postfach['id'], 'groesse' => $groesse, 'klasse' => $klasseId,
			'mail' => $id, 'frist_bis' => $frist, 'eingang' => $jetzt, 'server_eingang' => $eingang]);
		// Adressen aus dem Kopf gleich eintragen (der Index schreibt sie später vollständig neu), damit ein Legal Hold
		// nach Adresse sofort greift. Volltext-Filter folgen nach dem Indexieren; bis dahin ist die Mail ohnehin nicht
		// löschbar (nicht indexierte Mails werden nie gelöscht).
		$this->adressenVorab($id, $von, $kopf);
		$this->halt->neueMail($id);

		$qb = $this->db->getQueryBuilder();
		$qb->update('ma_postfach')
			->set('mails', $qb->func()->add('mails', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
			->set('bytes', $qb->func()->add('bytes', $qb->createNamedParameter($groesse, IQueryBuilder::PARAM_INT)))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($postfach['id'], IQueryBuilder::PARAM_INT)))
			->executeStatement();
		return ['id' => $id, 'neu' => true, 'ausgeschlossen' => false];
	}

	/**
	 * Dieselbe Mail kommt in einem weiteren Postfach vor (z. B. interne Mail an zwei Personen). Gilt dort eine
	 * Aufbewahrungsklasse, bekommt die Mail sie, falls sie noch keine hat; hat sie eine, gilt die spätere Frist.
	 * Eine Frist wird nie verkürzt. Jede Änderung steht im Protokoll.
	 *
	 * @param array{id: int, adresse: ?string, art: string, klasse_id: ?int} $postfach
	 */
	private function fristAngleichen(int $mailId, string $datei, array $postfach, string $ordnerPfad, string $sha, string $akteur): void {
		$qb = $this->db->getQueryBuilder();
		$qb->select('klasse_id', 'frist_bis', 'archiviert_am', 'geloescht_am')->from('ma_mail')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($mailId, IQueryBuilder::PARAM_INT)));
		$m = Zeile::eine($qb->executeQuery());
		if ($m === null || Zeile::intOderNull($m, 'geloescht_am') !== null) {
			return;
		}
		$kopf = $this->kopf($datei);
		$von = Adressen::lesen($kopf->kopfRoh('from'))[0] ?? null;
		$an = array_merge(Adressen::lesen($kopf->kopfRoh('to')), Adressen::lesen($kopf->kopfRoh('cc')));
		[$klasseId, $aus] = $this->regeln->einordnen($postfach, [
			'absender' => $von['adresse'] ?? '',
			'empfaenger' => array_map(fn (array $a): string => $a['adresse'], $an),
			'betreff' => mb_substr($kopf->kopfText('subject') ?? '', 0, 500),
			'ordner' => $ordnerPfad,
		]);
		if ($aus || $klasseId === null) {
			return;
		}
		$alteKlasse = Zeile::intOderNull($m, 'klasse_id');
		$alteFrist = Zeile::intOderNull($m, 'frist_bis');
		// Beginn und bisherige Frist aus den signierten Einträgen, nicht aus der Tabelle: wer dort Klasse leert und
		// archiviert_am zurückdatiert, bekäme sonst beim nächsten Abruf einen echt signierten Eintrag mit abgelaufener
		// Frist (Sicherheit-5 Nr. 110 c). Ohne echten Anlage-Eintrag ändert sich nichts.
		$soll = $this->protokoll->protokollierteFrist($mailId, $sha);
		if ($soll === null) {
			return;
		}
		$neueFrist = $this->regeln->fristFuer($klasseId, $soll['beginn']);
		if (!self::fristVerlaengert($neueFrist, $alteKlasse, $alteFrist, $soll['max'])) {
			return;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->update('ma_mail')
			->set('klasse_id', $qb->createNamedParameter($klasseId, IQueryBuilder::PARAM_INT))
			->set('frist_bis', $qb->createNamedParameter($neueFrist, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($mailId, IQueryBuilder::PARAM_INT)))
			->executeStatement();
		$this->protokoll->schreiben('klasse', $akteur, $sha, [
			'mail' => $mailId, 'postfach' => $postfach['id'], 'klasse' => $klasseId, 'vorher' => $alteKlasse,
			'frist_bis' => $neueFrist, 'frist_vorher' => $alteFrist,
		]);
	}

	/**
	 * Darf die neue Frist gesetzt werden? Nur wenn sie länger ist als jede je protokollierte (eine Frist wird nie
	 * verkürzt) und als die jetzige; ohne Klasse und ohne protokollierte Frist bekommt die Mail sie erstmals.
	 */
	public static function fristVerlaengert(?int $neu, ?int $alteKlasse, ?int $alteFrist, ?int $protokolliertMax): bool {
		if ($neu === null) {
			return false;
		}
		if ($protokolliertMax !== null && $neu <= $protokolliertMax) {
			return false;
		}
		return $alteKlasse === null || ($alteFrist !== null && $alteFrist < $neu);
	}

	public function mailNachSha(string $sha): ?int {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from('ma_mail')->where($qb->expr()->eq('sha256', $qb->createNamedParameter($sha)));
		$z = Zeile::eine($qb->executeQuery());
		return $z === null ? null : Zeile::int($z, 'id');
	}

	/**
	 * UIDVALIDITY des Ordners hat sich geändert: Die bisherigen Vorkommen bekommen eine negative UID unterhalb aller
	 * vorhandenen (eindeutig je Ordner, auch nach mehreren Wechseln). So stoßen die neuen UIDs nicht mit alten Zeilen
	 * zusammen (sonst ordnete mailZuUid() eine neue UID der alten Mail zu), und die alten Zeilen dienen beim
	 * Neudurchlauf nur noch als Vorab-Schlüssel, je Zeile höchstens einmal (altesVorkommenUebernehmen()).
	 * Mehrfach aufgerufen ändert es nichts mehr (nur positive UIDs werden verschoben).
	 */
	public function vorkommenAltern(int $ordnerId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->selectAlias($qb->func()->min('uid'), 'n')->from('ma_vorkommen')
			->where($qb->expr()->eq('ordner_id', $qb->createNamedParameter($ordnerId, IQueryBuilder::PARAM_INT)));
		$min = Zeile::intOderNull(Zeile::eine($qb->executeQuery()) ?? [], 'n') ?? 0;
		// neue UID = sockel - alte UID; alte UIDs sind >= 1, also liegen alle unter dem bisherigen Minimum
		$sockel = min(0, $min);
		$qb = $this->db->getQueryBuilder();
		$qb->update('ma_vorkommen')
			->set('uid', $qb->func()->subtract($qb->createNamedParameter($sockel, IQueryBuilder::PARAM_INT), 'uid'))
			->where($qb->expr()->eq('ordner_id', $qb->createNamedParameter($ordnerId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->gt('uid', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	/** Liegen in diesem Ordner noch Vorkommen aus der Zeit vor einem UIDVALIDITY-Wechsel, die nicht wiedergefunden sind? */
	public function hatAlteVorkommen(int $ordnerId): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from('ma_vorkommen')
			->where($qb->expr()->eq('ordner_id', $qb->createNamedParameter($ordnerId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lt('uid', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->setMaxResults(1);
		return Zeile::eine($qb->executeQuery()) !== null;
	}

	/**
	 * Neudurchlauf nach UIDVALIDITY-Wechsel (Sicherheit-6 Nr. 127): Gibt es in diesem Ordner ein altes Vorkommen mit
	 * demselben Vorab-Schlüssel, bekommt genau dieses die neue UID und die Mail wird nicht erneut geladen. Jedes alte
	 * Vorkommen wird so höchstens einmal verbraucht; eine zweite UID mit demselben Schlüssel (gleiche Message-ID,
	 * Sekunde und Größe, anderer Inhalt) wird geladen und über die Prüfsumme entschieden.
	 */
	public function altesVorkommenUebernehmen(int $postfachId, int $ordnerId, string $vorab, int $uid): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from('ma_vorkommen')
			->where($qb->expr()->eq('postfach_id', $qb->createNamedParameter($postfachId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('vorab_schluessel', $qb->createNamedParameter($vorab)))
			->andWhere($qb->expr()->eq('ordner_id', $qb->createNamedParameter($ordnerId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lt('uid', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->orderBy('id')->setMaxResults(1);
		$z = Zeile::eine($qb->executeQuery());
		if ($z === null) {
			return false;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->update('ma_vorkommen')->set('uid', $qb->createNamedParameter($uid, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter(Zeile::int($z, 'id'), IQueryBuilder::PARAM_INT)))
			// nur wenn noch alt: zwei gleichzeitige Läufe verbrauchen dieselbe Zeile nie doppelt
			->andWhere($qb->expr()->lt('uid', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
		try {
			return $qb->executeStatement() === 1;
		} catch (DbException $e) {
			if ($e->getReason() !== DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw $e;
			}
			// Die UID hat schon ein Vorkommen (abgebrochener Lauf): laden und die Prüfsumme entscheiden lassen
			return false;
		}
	}

	/** @return array{sha256: string, schluessel: string, speicher: string}|null */
	public function mailZuUid(int $ordnerId, int $uid): ?array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('m.sha256', 'm.speicher_schluessel', 'm.speicher')->from('ma_vorkommen', 'v')
			->innerJoin('v', 'ma_mail', 'm', $qb->expr()->eq('m.id', 'v.mail_id'))
			->where($qb->expr()->eq('v.ordner_id', $qb->createNamedParameter($ordnerId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('v.uid', $qb->createNamedParameter($uid, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNull('m.geloescht_am'));
		$z = Zeile::eine($qb->executeQuery());
		return $z === null ? null : ['sha256' => Zeile::str($z, 'sha256'), 'schluessel' => Zeile::str($z, 'speicher_schluessel'), 'speicher' => Zeile::str($z, 'speicher')];
	}

	/** @param array{adresse: string, name: string}|null $von */
	private function adressenVorab(int $id, ?array $von, MimeTeil $kopf): void {
		/** @var array<string, array{string, string}> $liste */
		$liste = $von !== null ? ['von:' . $von['adresse'] => ['von', $von['adresse']]] : [];
		foreach (['an' => 'to', 'cc' => 'cc'] as $art => $feld) {
			foreach (Adressen::lesen($kopf->kopfRoh($feld)) as $a) {
				$liste[$art . ':' . $a['adresse']] = [$art, $a['adresse']];
			}
		}
		foreach (array_slice(array_values($liste), 0, 200) as [$art, $adresse]) {
			$qb = $this->db->getQueryBuilder();
			$qb->insert('ma_adresse')->values([
				'mail_id' => $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT),
				'art' => $qb->createNamedParameter($art),
				'adresse' => $qb->createNamedParameter(mb_substr($adresse, 0, 255)),
			])->executeStatement();
		}
	}

	public function vorkommen(?int $mailId, int $postfachId, int $ordnerId, int $uid, ?string $vorab, string $richtung): void {
		$this->db->insertIgnoreConflict('ma_vorkommen', [
			'mail_id' => $mailId ?? 0,
			'postfach_id' => $postfachId,
			'ordner_id' => $ordnerId,
			'uid' => $uid,
			'vorab_schluessel' => $vorab,
			'richtung' => $richtung,
		]);
	}

	/**
	 * Vorab-Schlüssel aus Message-ID, Eingang (sekundengenau) und Größe. Er entscheidet nie allein, ob eine Mail schon
	 * archiviert ist (das tut die Prüfsumme); er hilft nur beim Neudurchlauf nach einem UIDVALIDITY-Wechsel.
	 */
	public static function vorabSchluessel(?string $msgid, ?int $eingang, int $groesse): ?string {
		if ($msgid === null || $msgid === '' || $eingang === null) {
			return null;
		}
		return hash('sha256', trim($msgid) . "\n" . $eingang . "\n" . $groesse);
	}

	private function kopf(string $datei): \OCA\MailArchiv\Mime\MimeTeil {
		$h = fopen($datei, 'rb');
		$anfang = $h === false ? '' : (string)fread($h, 262144);
		if ($h !== false) {
			fclose($h);
		}
		return MimeLeser::nurKopf($anfang);
	}
}
