<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Index;

use OCA\MailArchiv\Abholung\Zeitbudget;
use OCA\MailArchiv\Db\Zeile;
use OCA\MailArchiv\Lizenz\Lizenz;
use OCA\MailArchiv\Mime\MailInhalt;
use OCA\MailArchiv\Mime\MimeLeser;
use OCA\MailArchiv\Notification\Melder;
use OCA\MailArchiv\Service\HaltService;
use OCA\MailArchiv\Speicher\SpeicherVerwaltung;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\ITempManager;
use Psr\Log\LoggerInterface;

/**
 * Baut den Suchindex aus den archivierten Dateien (nie umgekehrt): Adressen (ma_adresse), Wörter (ma_wort/ma_treffer),
 * Zahl der Anhänge, bei Journal-Mails die Kopfdaten der enthaltenen Originalmail.
 * index_stand: 0 offen, 1 ohne Anhänge, 2 vollständig, 9 Fehler. Der Index ist kein Beweismittel und jederzeit neu
 * baubar (occ mailarchiv:index --neu).
 * Anhänge (PDF, Office, Text) nur mit Plus „anhang_volltext“; vorhandener Anhang-Index bleibt, wenn Plus endet.
 */
class Indexer {
	public const FELD_BETREFF = 1;
	public const FELD_TEXT = 2;
	public const FELD_ANHANG = 3;
	public const FELD_ANHANGNAME = 4;
	/** So oft darf das Indexieren einer Mail in einer Runde scheitern oder abbrechen, dann wird sie übersprungen (Stand 9). */
	public const MAX_VERSUCHE = 2;
	/** So viele Runden gibt es insgesamt; zwischen zwei Runden liegt ABSTAND. Danach bleibt Stand 9 und es gibt eine Meldung. */
	public const MAX_RUNDEN = 4;
	public const ABSTAND = 6 * 3600;

	public function __construct(
		private IDBConnection $db,
		private SpeicherVerwaltung $speicher,
		private Lizenz $lizenz,
		private HaltService $halt,
		private ITempManager $temp,
		private LoggerInterface $log,
		private ITimeFactory $zeit,
		private Melder $melder,
	) {
	}

	/**
	 * Mails mit Stand 9 nach ABSTAND erneut versuchen (ein Fehler kann vorübergehend sein), höchstens MAX_RUNDEN Runden.
	 *
	 * @return int Zahl der Mails, die wieder in die Warteschlange gehen
	 * @psalm-suppress PossiblyUnusedReturnValue
	 */
	public function wiederholen(): int {
		$qb = $this->db->getQueryBuilder();
		$qb->update('ma_mail')
			->set('index_stand', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT))
			->set('index_versuche', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT))
			->set('index_runden', $qb->func()->add('index_runden', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
			->where($qb->expr()->eq('index_stand', $qb->createNamedParameter(9, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNull('geloescht_am'))
			->andWhere($qb->expr()->lt('index_runden', $qb->createNamedParameter(self::MAX_RUNDEN - 1, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->orX(
				$qb->expr()->isNull('index_versuch_am'),
				$qb->expr()->lt('index_versuch_am', $qb->createNamedParameter($this->zeit->getTime() - self::ABSTAND, IQueryBuilder::PARAM_INT)),
			));
		return $qb->executeStatement();
	}

	/** Mails, die endgültig nicht indexiert werden konnten (Stand 9 nach allen Runden). */
	public function endgueltigOhneIndex(): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id', 'n'))->from('ma_mail')
			->where($qb->expr()->eq('index_stand', $qb->createNamedParameter(9, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNull('geloescht_am'));
		return Zeile::int(Zeile::eine($qb->executeQuery()) ?? [], 'n');
	}

	/** @return int Zahl bearbeiteter Mails */
	public function lauf(Zeitbudget $budget, int $max = 500): int {
		$anhaenge = $this->lizenz->hat('anhang_volltext');
		$this->wiederholen();
		$n = 0;
		while ($n < $max && !$budget->abgelaufen()) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('id')->from('ma_mail')->where($qb->expr()->isNull('geloescht_am'));
			$stufen = $anhaenge ? [0, 1] : [0];
			$qb->andWhere($qb->expr()->in('index_stand', $qb->createNamedParameter($stufen, IQueryBuilder::PARAM_INT_ARRAY)))
				->orderBy('index_stand')->addOrderBy('id')->setMaxResults(25);
			$ids = array_map(fn (array $z): int => Zeile::int($z, 'id'), Zeile::alle($qb->executeQuery()));
			if ($ids === []) {
				break;
			}
			foreach ($ids as $id) {
				$this->mail($id, $anhaenge);
				$n++;
				if ($budget->abgelaufen()) {
					break;
				}
			}
		}
		return $n;
	}

	public function mail(int $id, bool $anhaenge): void {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ma_mail')->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		$m = Zeile::eine($qb->executeQuery());
		if ($m === null || Zeile::intOderNull($m, 'geloescht_am') !== null) {
			return;
		}
		// Versuch vor der Arbeit zählen: Bricht PHP mitten im Zerlegen hart ab (kein Throwable), steht der Zähler schon.
		// Nach MAX_VERSUCHE Abbrüchen wird die Mail übersprungen, statt die Warteschlange für immer zu blockieren.
		$stand = Zeile::int($m, 'index_stand');
		$versuche = Zeile::int($m, 'index_versuche');
		if ($versuche >= self::MAX_VERSUCHE) {
			$this->log->warning('mailarchiv: Index nach wiederholtem Abbruch übersprungen', ['app' => 'mailarchiv', 'mail' => $id]);
			$this->aufgeben($id, $stand, Zeile::int($m, 'index_runden'));
			return;
		}
		$v = $this->db->getQueryBuilder();
		$v->update('ma_mail')->set('index_versuche', $v->func()->add('index_versuche', $v->createNamedParameter(1, IQueryBuilder::PARAM_INT)))
			->set('index_versuch_am', $v->createNamedParameter($this->zeit->getTime(), IQueryBuilder::PARAM_INT))
			->where($v->expr()->eq('id', $v->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
		try {
			$inhalt = $this->laden($m);
			$this->schreiben($id, $m, $inhalt, $anhaenge);
		} catch (\Throwable $e) {
			$this->log->warning('mailarchiv: Index fehlgeschlagen', ['app' => 'mailarchiv', 'mail' => $id, 'klasse' => get_class($e)]);
			// Ein Fehler kann vorübergehend sein: erst nach MAX_VERSUCHEN aufgeben, später folgen weitere Runden
			if ($versuche + 1 >= self::MAX_VERSUCHE) {
				$this->aufgeben($id, $stand, Zeile::int($m, 'index_runden'));
			}
		}
	}

	/**
	 * Index einer Mail aus ihrer Datei neu aufbauen, ohne Versuchszähler (vor dem Löschen, solange ein Hold nach Suchwort,
	 * Adresse oder Zeitraum läuft; Sicherheit-5 Nr. 110). Was in Wörtern, Adressen oder Datum der Datenbank geändert
	 * wurde, damit die Mail aus dem Hold fällt, ist danach weg (Datum und Betreff seit Sicherheit-6 Nr. 136 immer).
	 * Der Aufrufer hat den Speicherort schon gegen die Prüfsumme geprüft.
	 *
	 * @return ?string null = neu aufgebaut, sonst Grund gegen das Löschen: index_nachpruefung (Fehler) oder
	 *                 tabelle_abweichung (Datum oder Betreff der Zeile passten nicht zur Datei; jetzt wiederhergestellt)
	 */
	public function ausDatei(int $id): ?string {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ma_mail')->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		$m = Zeile::eine($qb->executeQuery());
		if ($m === null || Zeile::intOderNull($m, 'geloescht_am') !== null) {
			return 'index_nachpruefung';
		}
		try {
			$inhalt = $this->laden($m);
			// Nur Zeilen, die der Index schon einmal geschrieben hat, sind vergleichbar (beim Archivieren stehen bei
			// Journal-Mails noch die Kopfdaten des äußeren Berichts darin)
			$abweichung = in_array(Zeile::int($m, 'index_stand'), [1, 2], true) && self::kopfAbweichung($m, $inhalt);
			// Anhänge wie zuletzt indexiert (auch ohne Plus), sonst fielen Anhangwörter aus einem laufenden Hold
			$this->schreiben($id, $m, $inhalt, Zeile::int($m, 'index_stand') === 2 || $this->lizenz->hat('anhang_volltext'));
			return $abweichung ? 'tabelle_abweichung' : null;
		} catch (\Throwable $e) {
			$this->log->warning('mailarchiv: Index-Nachprüfung vor dem Löschen fehlgeschlagen', ['app' => 'mailarchiv', 'mail' => $id, 'klasse' => get_class($e)]);
			return 'index_nachpruefung';
		}
	}

	/**
	 * Rein: Weichen Datum (nur wenn die Datei einen lesbaren Date-Kopf hat) oder Betreff der Zeile von der Datei ab? Daran
	 * hängen Holds nach Zeitraum und die Betreff-Suche; eine Abweichung deutet auf eine Änderung in der Datenbank.
	 *
	 * @param array<string, mixed> $m Zeile aus ma_mail
	 */
	public static function kopfAbweichung(array $m, MailInhalt $inhalt): bool {
		$k = self::kopfAusDatei($m, $inhalt);
		return Zeile::str($m, 'betreff') !== $k['betreff'] || ($inhalt->datum !== null && Zeile::int($m, 'datum') !== $inhalt->datum);
	}

	/** Ohne Grundindex: Stand 9 (sichtbar in der Übersicht, nie per Frist gelöscht). Mit Grundindex: Anhänge auslassen. */
	private function aufgeben(int $id, int $stand, int $runden): void {
		$this->stand($id, $stand === 0 ? 9 : 2);
		// Ab jetzt läuft der Abstand bis zur nächsten Runde
		$qb = $this->db->getQueryBuilder();
		$qb->update('ma_mail')->set('index_versuch_am', $qb->createNamedParameter($this->zeit->getTime(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
		if ($stand === 0 && $runden >= self::MAX_RUNDEN - 1) {
			$this->melder->indexFehler($this->endgueltigOhneIndex());
		}
	}

	/** @param array<string, mixed> $m */
	public function laden(array $m): MailInhalt {
		$s = $this->speicher->fuer(Zeile::str($m, 'speicher'))->lesen(Zeile::str($m, 'speicher_schluessel'));
		try {
			$journal = Zeile::int($m, 'journal') === 1;
			if (Zeile::int($m, 'groesse') > MimeLeser::MAX_BYTES) {
				return MailInhalt::aus(MimeLeser::nurKopf((string)fread($s, 262144)), $journal);
			}
			return MailInhalt::aus(MimeLeser::lesen((string)stream_get_contents($s)), $journal);
		} finally {
			fclose($s);
		}
	}

	/** @param array<string, mixed> $m */
	private function schreiben(int $id, array $m, MailInhalt $inhalt, bool $anhaenge): void {
		$woerter = [];
		$woerter[self::FELD_BETREFF] = Wortbildner::woerter($inhalt->betreff, 200);
		$adressText = '';
		foreach (array_merge($inhalt->von === null ? [] : [$inhalt->von], $inhalt->an, $inhalt->cc, $inhalt->bcc) as $a) {
			$adressText .= ' ' . $a['name'] . ' ' . $a['adresse'];
		}
		$woerter[self::FELD_TEXT] = Wortbildner::woerter($adressText . "\n" . $inhalt->text);
		$namen = '';
		$anhangText = '';
		$anhangFertig = true;
		foreach ($inhalt->anhaenge as $a) {
			$namen .= ' ' . $a['name'];
			if ($anhaenge) {
				$t = AnhangText::text($a['typ'], $a['name'], $a['teil']->inhalt(), $this->tempOrdner());
				if ($t !== null) {
					$anhangText .= "\n" . $t;
				}
			} else {
				$anhangFertig = false;
			}
			if (strlen($anhangText) > 4 * 1024 * 1024) {
				break;
			}
		}
		$woerter[self::FELD_ANHANGNAME] = Wortbildner::woerter($namen, 500);
		$woerter[self::FELD_ANHANG] = $anhaenge ? Wortbildner::woerter($anhangText) : [];
		if ($inhalt->anhaenge === []) {
			$anhangFertig = true;
		}

		$alle = array_values(array_unique(array_merge(...array_values($woerter))));
		$ids = $this->wortIds($alle);

		$this->db->beginTransaction();
		try {
			$d = $this->db->getQueryBuilder();
			$d->delete('ma_treffer')->where($d->expr()->eq('mail_id', $d->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
			$d = $this->db->getQueryBuilder();
			$d->delete('ma_adresse')->where($d->expr()->eq('mail_id', $d->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
			foreach ($woerter as $feld => $liste) {
				foreach ($liste as $w) {
					if (isset($ids[$w])) {
						$this->db->insertIgnoreConflict('ma_treffer', ['wort_id' => $ids[$w], 'mail_id' => $id, 'feld' => $feld]);
					}
				}
			}
			foreach ($inhalt->adressenNachArt() as $eintrag) {
				$teile = explode(':', $eintrag, 2);
				if (count($teile) !== 2) {
					continue;
				}
				[$art, $adresse] = $teile;
				$qb = $this->db->getQueryBuilder();
				$qb->insert('ma_adresse')->values([
					'mail_id' => $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT),
					'art' => $qb->createNamedParameter($art),
					'adresse' => $qb->createNamedParameter(mb_substr($adresse, 0, 255)),
				])->executeStatement();
			}
			$qb = $this->db->getQueryBuilder();
			$qb->update('ma_mail')
				->set('anhaenge', $qb->createNamedParameter(count($inhalt->anhaenge), IQueryBuilder::PARAM_INT))
				->set('index_stand', $qb->createNamedParameter($anhangFertig ? 2 : 1, IQueryBuilder::PARAM_INT))
				->set('index_versuche', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT));
			$k = self::kopfAusDatei($m, $inhalt);
			$qb->set('betreff', $qb->createNamedParameter($k['betreff']))
				->set('absender', $qb->createNamedParameter($k['absender']))
				->set('absender_name', $qb->createNamedParameter($k['absender_name']))
				->set('empfaenger_kurz', $qb->createNamedParameter($k['empfaenger_kurz']))
				->set('datum', $qb->createNamedParameter($k['datum'], IQueryBuilder::PARAM_INT));
			$qb->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		if (Zeile::int($m, 'index_stand') === 0) {
			$this->halt->neueMail($id);
		}
	}

	/**
	 * Rein: Datum, Betreff, Absender und Empfänger der Zeile, immer aus der archivierten Datei (Sicherheit-6 Nr. 136).
	 * Holds nach Zeitraum (und die Betreff-Suche) prüfen diese Spalten. Wer sie in der Datenbank ändert, holt eine Mail
	 * sonst aus dem Hold: Vor jedem Löschen bei laufendem Hold nach Suchwort, Adresse oder Zeitraum baut ausDatei() den
	 * Index neu auf und stellt damit auch diese Spalten wieder her. Ohne lesbaren Date-Kopf gilt wie beim Archivieren der
	 * Server-Eingang bzw. die Archivierungszeit; beide prüft das Löschen vorher gegen die signierten Einträge.
	 *
	 * @param array<string, mixed> $m Zeile aus ma_mail
	 * @return array{betreff: string, absender: ?string, absender_name: ?string, empfaenger_kurz: string, datum: int}
	 */
	public static function kopfAusDatei(array $m, MailInhalt $inhalt): array {
		return [
			'betreff' => mb_substr($inhalt->betreff, 0, 500),
			'absender' => $inhalt->von === null ? null : mb_substr($inhalt->von['adresse'], 0, 255),
			'absender_name' => $inhalt->von === null ? null : mb_substr($inhalt->von['name'], 0, 255),
			'empfaenger_kurz' => $inhalt->empfaengerKurz(),
			'datum' => $inhalt->datum ?? Zeile::intOderNull($m, 'eingang') ?? Zeile::int($m, 'archiviert_am'),
		];
	}

	/**
	 * @param list<string> $woerter
	 * @return array<string, int>
	 */
	private function wortIds(array $woerter): array {
		$ids = [];
		foreach (array_chunk($woerter, 500) as $teil) {
			$ids += $this->ladeIds($teil);
			$fehlt = array_values(array_diff($teil, array_keys($ids)));
			if ($fehlt !== []) {
				foreach ($fehlt as $w) {
					$this->db->insertIgnoreConflict('ma_wort', ['wort' => $w]);
				}
				$ids += $this->ladeIds($fehlt);
			}
		}
		return $ids;
	}

	/**
	 * @param list<string> $teil
	 * @return array<string, int>
	 */
	private function ladeIds(array $teil): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'wort')->from('ma_wort')->where($qb->expr()->in('wort', $qb->createNamedParameter($teil, IQueryBuilder::PARAM_STR_ARRAY)));
		$aus = [];
		foreach (Zeile::alle($qb->executeQuery()) as $z) {
			$aus[Zeile::str($z, 'wort')] = Zeile::int($z, 'id');
		}
		return $aus;
	}

	private function stand(int $id, int $stand): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update('ma_mail')->set('index_stand', $qb->createNamedParameter($stand, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
	}

	/** Index komplett verwerfen und neu aufbauen lassen (der IndexJob arbeitet ihn dann ab). */
	public function neu(): void {
		$this->db->getQueryBuilder()->delete('ma_treffer')->executeStatement();
		$this->db->getQueryBuilder()->delete('ma_wort')->executeStatement();
		$this->db->getQueryBuilder()->delete('ma_adresse')->executeStatement();
		$qb = $this->db->getQueryBuilder();
		$qb->update('ma_mail')->set('index_stand', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT))
			->set('index_versuche', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT))
			->set('index_runden', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT))->executeStatement();
	}

	private function tempOrdner(): ?string {
		$t = $this->temp->getTempBaseDir();
		return $t !== '' ? $t : null;
	}
}
