<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Service;

use OCA\MailArchiv\Abholung\Zeitbudget;
use OCA\MailArchiv\Db\Zeile;
use OCA\MailArchiv\Index\Indexer;
use OCA\MailArchiv\Notification\Melder;
use OCA\MailArchiv\Speicher\AppDataSpeicher;
use OCA\MailArchiv\Speicher\SpeicherVerwaltung;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Löschen nach Fristablauf und Einzel-Löschung mit zweiter Person.
 * - Gelöscht wird nur, was fällig ist (frist_bis vorbei) und keinen Legal Hold hat; geprüft wird je Mail unmittelbar
 *   vor dem Löschen. Ohne Bestätigung („geprüft von“) oder eingeschaltetes automatisches Löschen passiert nichts.
 * - Zurück bleibt ein Grabstein (Prüfsumme, Größe, Zeiten) ohne Personendaten; der Protokolleintrag enthält Prüfsumme,
 *   Grund, Bestätiger, keine Namen oder Betreffs.
 * - Laufende Fristen wirken auch ohne Plus weiter (PLAN-0 3.8). Neue Klassen/Regeln und Einzel-Löschungen brauchen Plus.
 * - Sicherheit-5 Nr. 110, 117 a: Vor jedem Löschlauf wird die ganze Kette samt Signaturen geprüft, dazu Hochwasser und
 *   Holds gegen die signierten Einträge (freigabe()). Je Mail kommen Frist, Beginn, Eingang, Postfächer und Speicherort
 *   aus den signierten Einträgen bzw. der Prüfsumme, nie allein aus der Tabelle; läuft ein Hold nach Suchwort, Adresse
 *   oder Zeitraum, wird der Index der Mail vorher aus der Datei neu aufgebaut. Bei Widerspruch: nicht löschen, melden.
 */
class LoeschService {
	/** Verweigerungsgründe, die auf eine Änderung in der Datenbank deuten: Meldung an die Admins */
	public const MELDEN = ['ohne_protokoll', 'frist_abweichung', 'speicher_abweichung', 'tabelle_abweichung', 'index_nachpruefung'];
	/** index_stand: 1 = ohne Anhänge, 2 = vollständig. 0 (offen) und 9 (Fehler) werden nie gelöscht. */
	public const INDEXIERT = [1, 2];
	/**
	 * Eine abgebrochene Löschung wird nur so lange nachgeholt (Sekunden). Die tägliche Prüfung findet echte Abbrüche
	 * vorher; ältere Einträge werden gemeldet und zurückgenommen, die Frist-Löschung greift dann von selbst erneut.
	 */
	public const NACHHOLEN_BIS = 86400;
	/** So lange (Sekunden) gilt eine erteilte Löschfreigabe im selben Vorgang */
	public const FREIGABE_GILT = 300;

	/** @var array{zeit: int, grund: ?string}|null */
	private ?array $freigabe = null;

	public function __construct(
		private IDBConnection $db,
		private SpeicherVerwaltung $speicher,
		private ProtokollService $protokoll,
		private ITimeFactory $zeit,
		private Melder $melder,
		private HaltService $halt,
		private ZugriffService $zugriff,
		private Hochwasser $hochwasser,
		private Indexer $indexer,
	) {
	}

	/** @return array{gesamt: int, bytes: int, klassen: list<array{klasse_id: ?int, mails: int}>} */
	public function loeschliste(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('klasse_id')->selectAlias($qb->func()->count('id'), 'mails')->selectAlias($qb->func()->sum('groesse'), 'bytes')
			->from('ma_mail');
		$this->faellig($qb);
		$qb->groupBy('klasse_id');
		$klassen = [];
		$gesamt = 0;
		$bytes = 0;
		foreach (Zeile::alle($qb->executeQuery()) as $z) {
			$klassen[] = ['klasse_id' => Zeile::intOderNull($z, 'klasse_id'), 'mails' => Zeile::int($z, 'mails')];
			$gesamt += Zeile::int($z, 'mails');
			$bytes += Zeile::int($z, 'bytes');
		}
		return ['gesamt' => $gesamt, 'bytes' => $bytes, 'klassen' => $klassen];
	}

	private function faellig(IQueryBuilder $qb, string $alias = ''): void {
		$a = $alias === '' ? '' : $alias . '.';
		$qb->where($qb->expr()->isNull($a . 'geloescht_am'))
			->andWhere($qb->expr()->isNotNull($a . 'frist_bis'))
			->andWhere($qb->expr()->lt($a . 'frist_bis', $qb->createNamedParameter($this->zeit->getTime(), IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq($a . 'halt', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			// Nicht (fertig) indexierte Mails nie löschen: erst nach dem Index ist sicher, dass kein Legal Hold greift
			->andWhere($qb->expr()->in($a . 'index_stand', $qb->createNamedParameter(self::INDEXIERT, IQueryBuilder::PARAM_INT_ARRAY)));
	}

	/**
	 * Fällige Mails löschen (nach Bestätigung oder durch das automatische Löschen).
	 *
	 * Gesperrt ('gesperrt' = Grund) ist der Lauf, solange die Kette, das Hochwasser oder die Holds nicht zu den
	 * signierten Einträgen passen oder die Kette in der Zeit nicht ganz geprüft werden konnte (kette_ungeprueft).
	 *
	 * @return array{geloescht: int, fertig: bool, gesperrt: ?string}
	 */
	public function faelligeLoeschen(string $bestaetigt, string $akteur, Zeitbudget $budget, ?int $klasseId = null): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from('ma_mail');
		$this->faellig($qb);
		if (Zeile::eine($qb->setMaxResults(1)->executeQuery()) === null) {
			return ['geloescht' => 0, 'fertig' => true, 'gesperrt' => null];
		}
		$gesperrt = $this->freigabe($budget);
		if ($gesperrt !== null) {
			return ['geloescht' => 0, 'fertig' => false, 'gesperrt' => $gesperrt];
		}
		$n = 0;
		$ab = 0;
		while (!$budget->abgelaufen()) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('id')->from('ma_mail');
			$this->faellig($qb);
			// Verweigerte Mails nicht immer wieder anfassen
			$qb->andWhere($qb->expr()->gt('id', $qb->createNamedParameter($ab, IQueryBuilder::PARAM_INT)));
			if ($klasseId !== null) {
				$qb->andWhere($qb->expr()->eq('klasse_id', $qb->createNamedParameter($klasseId, IQueryBuilder::PARAM_INT)));
			}
			$qb->orderBy('id')->setMaxResults(100);
			$ids = array_map(fn (array $z): int => Zeile::int($z, 'id'), Zeile::alle($qb->executeQuery()));
			if ($ids === []) {
				return ['geloescht' => $n, 'fertig' => true, 'gesperrt' => null];
			}
			foreach ($ids as $id) {
				$ab = $id;
				if ($this->mailLoeschen($id, 'frist', $bestaetigt, $akteur, true)) {
					$n++;
				}
				if ($budget->abgelaufen()) {
					break;
				}
			}
		}
		return ['geloescht' => $n, 'fertig' => false, 'gesperrt' => null];
	}

	/**
	 * Darf jetzt überhaupt gelöscht werden? null = ja, sonst der Grund: kette_fehler, kette_ungeprueft (in der Zeit nicht
	 * ganz geprüft), kette_gekuerzt, kette_umgeschrieben, hochwasser_fehlt, hochwasser_ungueltig, halt_abweichung.
	 * Eine gemeldete Abweichung sperrt das Löschen damit, bis sie geklärt ist (Sicherheit-5 Nr. 117 a). Ein Ergebnis gilt
	 * FREIGABE_GILT Sekunden im selben Vorgang (ein Löschlauf prüft die Kette einmal, nicht je Mail).
	 */
	public function freigabe(Zeitbudget $budget): ?string {
		$jetzt = $this->zeit->getTime();
		if ($this->freigabe !== null && $jetzt - $this->freigabe['zeit'] < self::FREIGABE_GILT) {
			return $this->freigabe['grund'];
		}
		$k = $this->protokoll->pruefen(1, null, $budget);
		$grund = self::freigabeGrund($k, fn (): array => $this->hochwasser->pruefen(), fn (): array => $this->halt->protokollAbweichungen());
		if ($grund === 'kette_ungeprueft') {
			return $grund;
		}
		if ($grund !== null) {
			$this->protokoll->schreiben('loeschung_gesperrt', 'system', null, ['grund' => $grund]);
			$this->melder->abweichung(0, true, 0, 0);
		}
		$this->freigabe = ['zeit' => $jetzt, 'grund' => $grund];
		return $grund;
	}

	/**
	 * Rein (für den Test): Grund der Sperre aus Kettenprüfung, Hochwasser und Holds, in dieser Reihenfolge.
	 *
	 * @param array{ok: bool, fertig: bool, ...} $kette
	 * @param callable(): list<string> $hochwasser
	 * @param callable(): list<int> $holds
	 */
	public static function freigabeGrund(array $kette, callable $hochwasser, callable $holds): ?string {
		if (!$kette['ok']) {
			return 'kette_fehler';
		}
		if (!$kette['fertig']) {
			return 'kette_ungeprueft';
		}
		$h = $hochwasser();
		if ($h !== []) {
			return $h[0];
		}
		return $holds() !== [] ? 'halt_abweichung' : null;
	}

	/**
	 * Eine Mail löschen. $nurFaellig: nur wenn die Frist vorbei ist; ein Legal Hold verhindert das Löschen immer.
	 */
	public function mailLoeschen(int $id, string $grund, string $bestaetigt, string $akteur, bool $nurFaellig): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ma_mail')->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		$m = Zeile::eine($qb->executeQuery());
		if ($m === null || Zeile::intOderNull($m, 'geloescht_am') !== null || Zeile::int($m, 'halt') > 0) {
			return false;
		}
		$frist = Zeile::intOderNull($m, 'frist_bis');
		if ($nurFaellig && ($frist === null || $frist >= $this->zeit->getTime())) {
			return false;
		}
		if ($this->freigabe(new Zeitbudget(25)) !== null) {
			return false;
		}
		$sha = Zeile::str($m, 'sha256');
		$verweigert = $this->verweigerung($id, $m, $nurFaellig);
		if ($verweigert !== null) {
			$this->protokoll->schreiben('loeschung_verweigert', $akteur, $sha, ['mail' => $id, 'grund' => $verweigert]);
			if (in_array($verweigert, self::MELDEN, true)) {
				$this->melder->abweichung(0, false, 0, 1);
			}
			return false;
		}
		// Erst der Protokolleintrag, dann Grabstein, Index und Datei. Bricht der Lauf dazwischen ab, holt die
		// Integritätsprüfung die Löschung nach (nachholen()); umgekehrt bliebe ein Grabstein ohne Eintrag, den niemand
		// von einer Manipulation unterscheiden könnte.
		$this->protokoll->schreiben('geloescht', $akteur, $sha, [
			'mail' => $id,
			'grund' => $grund,
			'bestaetigt' => mb_substr($bestaetigt, 0, 64),
			'klasse' => Zeile::intOderNull($m, 'klasse_id'),
			'frist_bis' => $frist,
			'groesse' => Zeile::int($m, 'groesse'),
		]);
		if (!$this->ausfuehren($id, $m)) {
			// Inzwischen ein Hold oder schon gelöscht: Löschung im Protokoll zurücknehmen
			$this->protokoll->schreiben('loeschung_abgebrochen', $akteur, $sha, ['mail' => $id]);
			return false;
		}
		return true;
	}

	/**
	 * Warum die Mail jetzt nicht gelöscht werden darf, oder null. Alles frisch gelesen, nie aus einem früheren Schritt
	 * übernommen: Schutz gegen Manipulation in der Datenbank. Nur indexierte Mails, Holds live (nicht nur der Zähler).
	 * Für jede Löschung (auch einzeln) muss ein echter Anlage-Eintrag zu Mail-ID und Prüfsumme stehen; nach Frist muss die
	 * Frist abgelaufen sein, der zuletzt protokollierten entsprechen und darf nie kürzer sein als eine früher
	 * protokollierte. Speicherort, Archivierungszeit, Server-Eingang und Postfächer müssen zu den signierten Einträgen
	 * passen (Sicherheit-5 Nr. 110 a, c). Läuft ein Hold nach Suchwort, Adresse oder Zeitraum, wird der Index der Mail
	 * vorher aus der Datei neu aufgebaut (Nr. 110 b).
	 *
	 * @param array<string, mixed> $m
	 */
	private function verweigerung(int $id, array $m, bool $nurFaellig): ?string {
		if (Zeile::int($m, 'halt') > 0) {
			return 'halt';
		}
		$frist = Zeile::intOderNull($m, 'frist_bis');
		if ($nurFaellig && ($frist === null || $frist >= $this->zeit->getTime())) {
			return 'frist';
		}
		// Nicht (vollständig) indexierte Mails: nie per Frist. Einzeln (Antrag mit zweiter Person, z. B. Art. 17 DSGVO) nur,
		// wenn kein laufender Hold nach Volltext sucht – dessen Treffer kennt erst der Index.
		if (!in_array(Zeile::int($m, 'index_stand'), self::INDEXIERT, true) && ($nurFaellig || $this->halt->volltextHoldAktiv())) {
			return 'nicht_indexiert';
		}
		$sha = Zeile::str($m, 'sha256');
		$soll = $this->protokoll->protokollierteFrist($id, $sha);
		if ($soll === null) {
			return 'ohne_protokoll';
		}
		$g = self::fristGrund($frist, $soll, $nurFaellig)
			?? self::speicherGrund($sha, Zeile::str($m, 'speicher'), Zeile::str($m, 'speicher_schluessel'))
			?? self::tabellenGrund($m, $soll, $this->postfaecher($id));
		if ($g !== null) {
			return $g;
		}
		if ($this->halt->indexHoldAktiv()) {
			// Index, Adressen, Datum und Betreff aus der Datei neu (Sicherheit-6 Nr. 136); wich die Zeile ab: nicht löschen,
			// melden. Die Zeile ist danach wiederhergestellt, der Hold prüft beim nächsten Mal gegen die echten Werte.
			$g = $this->indexer->ausDatei($id);
			if ($g !== null) {
				return $g;
			}
		}
		if ($this->halt->geschuetzt($id)) {
			return 'halt';
		}
		return null;
	}

	/**
	 * Rein: Frist gegen die protokollierte. Nach Frist muss sie der zuletzt protokollierten gleichen und darf nie vor der
	 * längsten je protokollierten liegen.
	 *
	 * @param array{frist: ?int, max: ?int, ...} $soll
	 */
	public static function fristGrund(?int $frist, array $soll, bool $nurFaellig): ?string {
		if (!$nurFaellig) {
			return null;
		}
		if ($soll['frist'] !== $frist || ($soll['max'] !== null && ($frist === null || $frist < $soll['max']))) {
			return 'frist_abweichung';
		}
		return null;
	}

	/** Rein: Der Speicherort folgt aus der Prüfsumme; jeder andere zeigt auf eine fremde Datei (Nr. 110 a). */
	public static function speicherGrund(string $sha, string $speicher, string $schluessel): ?string {
		try {
			return $speicher === 'appdata' && hash_equals(AppDataSpeicher::schluesselFuer($sha), $schluessel) ? null : 'speicher_abweichung';
		} catch (\InvalidArgumentException) {
			return 'speicher_abweichung';
		}
	}

	/**
	 * Rein: Archivierungszeit, Server-Eingang und Postfächer der Tabelle gegen die signierten Einträge. Daran hängen Holds
	 * nach Zeitraum und Postfach; wer sie in der Datenbank verschiebt, holt die Mail sonst aus dem Hold.
	 *
	 * @param array<string, mixed> $m
	 * @param array{archiviert_am: ?int, server_eingang: int|null|false, postfaecher: list<int>, ...} $soll
	 * @param list<int> $vorkommen Postfächer der Mail laut Tabelle
	 */
	public static function tabellenGrund(array $m, array $soll, array $vorkommen): ?string {
		if ($soll['archiviert_am'] !== null && Zeile::intOderNull($m, 'archiviert_am') !== $soll['archiviert_am']) {
			return 'tabelle_abweichung';
		}
		if ($soll['server_eingang'] !== false && Zeile::intOderNull($m, 'eingang') !== $soll['server_eingang']) {
			return 'tabelle_abweichung';
		}
		return array_diff($soll['postfaecher'], $vorkommen) === [] ? null : 'tabelle_abweichung';
	}

	/** @return list<int> Postfächer der Mail laut Vorkommen */
	private function postfaecher(int $id): array {
		$qb = $this->db->getQueryBuilder();
		$qb->selectDistinct('postfach_id')->from('ma_vorkommen')->where($qb->expr()->eq('mail_id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		return array_map(fn (array $z): int => Zeile::int($z, 'postfach_id'), Zeile::alle($qb->executeQuery()));
	}

	/**
	 * Löschungen nachholen, deren Eintrag „geloescht“ schon im Protokoll steht, deren Grabstein aber fehlt (Abbruch
	 * zwischen beiden Schritten). Sicherheit-4 Nr. 94: Der Eintrag allein reicht nie. Er muss echt, signiert und jünger
	 * als NACHHOLEN_BIS sein, und vor dem Löschen wird alles frisch geprüft wie beim ersten Mal: Legal Hold, Index, bei
	 * „frist“ die abgelaufene und protokollierte Frist, bei „einzeln“ die Freigabe durch eine zweite Person. Sonst wird
	 * die Löschung zurückgenommen (`loeschung_abgebrochen` mit Grund) und den Admins gemeldet; die Datei bleibt.
	 *
	 * @param list<int> $mailIds
	 * @return list<int> erledigte Mails
	 * @psalm-suppress PossiblyUnusedReturnValue
	 */
	public function nachholen(array $mailIds): array {
		$erledigt = [];
		// Ohne Freigabe (Kette, Hochwasser, Holds) wird auch nichts nachgeholt; die Abweichung ist schon gemeldet
		if ($mailIds === [] || $this->freigabe(new Zeitbudget(30)) !== null) {
			return $erledigt;
		}
		foreach ($mailIds as $id) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('*')->from('ma_mail')->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->isNull('geloescht_am'));
			$m = Zeile::eine($qb->executeQuery());
			if ($m === null) {
				continue;
			}
			$sha = Zeile::str($m, 'sha256');
			// Kein echter, signierter Eintrag: nichts tun; Kettenprüfung und Abgleich melden die Abweichung weiter
			$l = $this->protokoll->protokollierteLoeschung($id, $sha);
			if ($l === null) {
				continue;
			}
			$antrag = null;
			$grund = self::nachholGrund($this->zeit->getTime(), $l,
				fn (bool $nurFaellig): ?string => $this->verweigerung($id, $m, $nurFaellig),
				function () use ($id, &$antrag): bool {
					$antrag = $this->freigegebenerAntrag($id);
					return $antrag !== null;
				});
			if ($l['grund'] === 'einzeln' && $antrag === null) {
				$antrag = $this->freigegebenerAntrag($id);
			}
			if ($grund === null && !$this->ausfuehren($id, $m)) {
				$grund = 'halt';
			}
			if ($grund !== null) {
				$this->protokoll->schreiben('loeschung_abgebrochen', 'system', $sha, ['mail' => $id, 'grund' => $grund]);
				if ($grund !== 'halt') {
					$this->melder->abweichung(0, false, 0, 1);
				}
			} else {
				$this->protokoll->schreiben('loeschung_nachgeholt', 'system', $sha, ['mail' => $id]);
			}
			if ($antrag !== null) {
				$this->antragAbschliessen($antrag, $grund === null ? 'geloescht' : 'nicht_moeglich');
			}
			$erledigt[] = $id;
		}
		return $erledigt;
	}

	/**
	 * Darf eine protokollierte, aber nicht ausgeführte Löschung jetzt nachgeholt werden? null = ja, sonst der Grund.
	 * Rein (ohne Datenbank), damit der Angriff aus Nr. 94 im Unit-Test nachgestellt werden kann.
	 *
	 * @param array{zeit: int, grund: string} $l Löscheintrag
	 * @param callable(bool): ?string $verweigerung frische Prüfung (true = nach Frist)
	 * @param callable(): bool $freigegeben gibt es eine gültige Freigabe durch eine zweite Person?
	 */
	public static function nachholGrund(int $jetzt, array $l, callable $verweigerung, callable $freigegeben): ?string {
		if ($jetzt - $l['zeit'] > self::NACHHOLEN_BIS || $l['zeit'] > $jetzt + 300) {
			return 'zu_alt';
		}
		if ($l['grund'] === 'frist') {
			return $verweigerung(true);
		}
		if ($l['grund'] === 'einzeln') {
			return $verweigerung(false) ?? ($freigegeben() ? null : 'ohne_freigabe');
		}
		return 'unbekannt';
	}

	/** Freigegebener (noch nicht abgeschlossener) Löschantrag für die Mail, Freigabe durch eine zulässige zweite Person */
	private function freigegebenerAntrag(int $mailId): ?int {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ma_auftrag')->where($qb->expr()->eq('art', $qb->createNamedParameter('einzelloeschung')))
			->andWhere($qb->expr()->eq('zustand', $qb->createNamedParameter('freigegeben')))
			->orderBy('id', 'DESC')->setMaxResults(100);
		foreach (Zeile::alle($qb->executeQuery()) as $a) {
			$freigabe = Zeile::strOderNull($a, 'freigabe_von');
			if ((Zeile::json($a, 'parameter')['mail'] ?? null) !== $mailId || $freigabe === null) {
				continue;
			}
			try {
				$this->zugriff->zweitePerson(Zeile::str($a, 'von'), $freigabe);
				return Zeile::int($a, 'id');
			} catch (Verboten) {
			}
		}
		return null;
	}

	private function antragAbschliessen(int $antragId, string $zustand): void {
		$up = $this->db->getQueryBuilder();
		$up->update('ma_auftrag')->set('zustand', $up->createNamedParameter($zustand))
			->set('fertig', $up->createNamedParameter($this->zeit->getTime(), IQueryBuilder::PARAM_INT))
			->where($up->expr()->eq('id', $up->createNamedParameter($antragId, IQueryBuilder::PARAM_INT)))->executeStatement();
	}

	/** @param array<string, mixed> $m Grabstein setzen, Index und Datei entfernen */
	private function ausfuehren(int $id, array $m): bool {
		$up = $this->db->getQueryBuilder();
		$up->update('ma_mail')
			->set('geloescht_am', $up->createNamedParameter($this->zeit->getTime(), IQueryBuilder::PARAM_INT))
			->set('absender', $up->createNamedParameter(null))
			->set('absender_name', $up->createNamedParameter(null))
			->set('betreff', $up->createNamedParameter(null))
			->set('empfaenger_kurz', $up->createNamedParameter(null))
			->set('msgid_hash', $up->createNamedParameter(null))
			->where($up->expr()->eq('id', $up->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($up->expr()->isNull('geloescht_am'))
			->andWhere($up->expr()->eq('halt', $up->createNamedParameter(0, IQueryBuilder::PARAM_INT)));
		if ($up->executeStatement() !== 1) {
			return false;
		}
		// Index, Vorkommen (Ordner, UID), Hold-Zuordnungen und Prüfer-Ausnahmen: nach dem Löschen bleibt nur der Grabstein
		foreach (['ma_treffer', 'ma_adresse', 'ma_vorkommen', 'ma_halt_mail', 'ma_pruefer_aus'] as $t) {
			$d = $this->db->getQueryBuilder();
			$d->delete($t)->where($d->expr()->eq('mail_id', $d->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
		}
		// Schlüssel aus der Prüfsumme, nie aus der Tabelle (Sicherheit-5 Nr. 110 a)
		$this->speicher->aktiv()->loeschen(AppDataSpeicher::schluesselFuer(Zeile::str($m, 'sha256')));
		return true;
	}

	// ----- Einzel-Löschung vor Fristablauf: Antrag + Freigabe durch eine zweite Person -----

	public function einzelBeantragen(int $mailId, string $grund, string $akteur): int {
		if (trim($grund) === '') {
			throw new \InvalidArgumentException('grund');
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('sha256', 'halt')->from('ma_mail')->where($qb->expr()->eq('id', $qb->createNamedParameter($mailId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNull('geloescht_am'));
		$m = Zeile::eine($qb->executeQuery());
		if ($m === null) {
			throw new \InvalidArgumentException('unbekannt');
		}
		$qb = $this->db->getQueryBuilder();
		$qb->insert('ma_auftrag')->values([
			'art' => $qb->createNamedParameter('einzelloeschung'),
			'zustand' => $qb->createNamedParameter('beantragt'),
			'parameter' => $qb->createNamedParameter(json_encode(['mail' => $mailId, 'grund' => mb_substr(trim($grund), 0, 1000)], JSON_UNESCAPED_UNICODE)),
			'von' => $qb->createNamedParameter($akteur),
			'erstellt' => $qb->createNamedParameter($this->zeit->getTime(), IQueryBuilder::PARAM_INT),
		])->executeStatement();
		$id = $qb->getLastInsertId();
		$this->protokoll->schreiben('loeschantrag', $akteur, Zeile::str($m, 'sha256'), ['antrag' => $id]);
		$this->melder->loeschantrag($id, $akteur);
		return $id;
	}

	/** Freigabe durch eine andere Person als den Antragsteller; ein Legal Hold verhindert das Löschen. */
	public function einzelEntscheiden(int $antragId, bool $freigeben, string $akteur): string {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ma_auftrag')->where($qb->expr()->eq('id', $qb->createNamedParameter($antragId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('art', $qb->createNamedParameter('einzelloeschung')))
			->andWhere($qb->expr()->eq('zustand', $qb->createNamedParameter('beantragt')));
		$a = Zeile::eine($qb->executeQuery());
		if ($a === null) {
			throw new \InvalidArgumentException('unbekannt');
		}
		// Freigabe nur durch eine zweite Person, mindestens eine der beiden echter Admin (kein Zweitkonto-Trick)
		if ($freigeben) {
			$this->zugriff->zweitePerson(Zeile::str($a, 'von'), $akteur);
		}
		$p = Zeile::json($a, 'parameter');
		$mailId = is_int($p['mail'] ?? null) ? $p['mail'] : 0;
		$ergebnis = 'abgelehnt';
		if ($freigeben) {
			// Erst die Freigabe festhalten, dann löschen: bricht der Lauf dazwischen ab, prüft das Nachholen sie erneut
			$up = $this->db->getQueryBuilder();
			$up->update('ma_auftrag')->set('zustand', $up->createNamedParameter('freigegeben'))
				->set('freigabe_von', $up->createNamedParameter($akteur))
				->where($up->expr()->eq('id', $up->createNamedParameter($antragId, IQueryBuilder::PARAM_INT)))->executeStatement();
			$ergebnis = $this->mailLoeschen($mailId, 'einzeln', $akteur, $akteur, false) ? 'geloescht' : 'nicht_moeglich';
		}
		$up = $this->db->getQueryBuilder();
		$up->update('ma_auftrag')->set('zustand', $up->createNamedParameter($ergebnis))
			->set('freigabe_von', $up->createNamedParameter($akteur))
			->set('fertig', $up->createNamedParameter($this->zeit->getTime(), IQueryBuilder::PARAM_INT))
			->where($up->expr()->eq('id', $up->createNamedParameter($antragId, IQueryBuilder::PARAM_INT)))->executeStatement();
		if ($ergebnis !== 'geloescht') {
			$this->protokoll->schreiben('loeschantrag_' . $ergebnis, $akteur, null, ['antrag' => $antragId]);
		}
		$this->melder->zurueckziehen('loeschantrag', (string)$antragId);
		return $ergebnis;
	}

	/** @return list<array<string, mixed>> */
	public function antraege(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ma_auftrag')->where($qb->expr()->eq('art', $qb->createNamedParameter('einzelloeschung')))
			->orderBy('id', 'DESC')->setMaxResults(100);
		return array_map(function (array $z): array {
			$p = Zeile::json($z, 'parameter');
			return [
				'id' => Zeile::int($z, 'id'),
				'mail' => is_int($p['mail'] ?? null) ? $p['mail'] : 0,
				'grund' => is_string($p['grund'] ?? null) ? $p['grund'] : '',
				'zustand' => Zeile::str($z, 'zustand'),
				'von' => Zeile::str($z, 'von'),
				'freigabe_von' => Zeile::strOderNull($z, 'freigabe_von'),
				'erstellt' => Zeile::int($z, 'erstellt'),
			];
		}, Zeile::alle($qb->executeQuery()));
	}
}
