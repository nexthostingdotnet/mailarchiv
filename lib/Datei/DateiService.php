<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Datei;

use OCA\MailArchiv\Db\Zeile;
use OCA\MailArchiv\Index\AnhangText;
use OCA\MailArchiv\Index\Wortbildner;
use OCA\MailArchiv\Lizenz\Lizenz;
use OCA\MailArchiv\Service\ProtokollService;
use OCA\MailArchiv\Service\ZugriffService;
use OCA\MailArchiv\Speicher\DateiSpeicher;
use OCA\MailArchiv\Speicher\SpeicherFehler;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\ITempManager;
use OCP\IUserManager;

/**
 * Dateiarchiv (Plus-Zusatzbaustein „dateiarchiv“): Belege, Verträge, E-Rechnungs-XML und andere Dateien werden einmal
 * unter ihrer SHA-256 in den App-Daten abgelegt (DateiSpeicher) und als signierter Eintrag „datei_archiviert“ in dieselbe
 * Protokollkette geschrieben wie die Mails. Damit gelten Tagessiegel, Hochwasser und Kettenprüfung auch hier. Eine Datei
 * wird nie überschrieben; dieselbe Prüfsumme ein zweites Mal ergibt keinen neuen Eintrag.
 *
 * Reihenfolge der Ablage: Datei schreiben, dann Protokoll, dann Zeile. Bricht der Lauf nach dem Protokoll ab, übernimmt
 * die nächste Ablage derselben Prüfsumme den vorhandenen Eintrag; die Prüfung meldet bis dahin „Eintrag ohne Datei-Zeile“.
 *
 * Lesen, Suchen und Export sind nie an Plus gebunden. Neu ablegen braucht Plus und freies Kontingent.
 */
class DateiService {
	/** Kontingent in Bytes je GB des Zusatzbausteins (dezimal, wie im Shop angegeben) */
	public const GB = 1000000000;
	public const MAX_SUCHTEXT = 60000;

	public function __construct(
		private IDBConnection $db,
		private DateiSpeicher $speicher,
		private ProtokollService $protokoll,
		private DateiKonfig $konfig,
		private Lizenz $lizenz,
		private ZugriffService $zugriff,
		private IGroupManager $gruppen,
		private IUserManager $nutzer,
		private ITempManager $temp,
		private ITimeFactory $zeit,
	) {
	}

	/** Archivverwalter oder Mitglied der eingestellten Dateiarchiv-Gruppe */
	public function darfLesen(string $uid): bool {
		if ($uid === '' || $this->nutzer->get($uid) === null) {
			return false;
		}
		if ($this->zugriff->istVerwalter($uid)) {
			return true;
		}
		$g = $this->konfig->gruppe();
		return $g !== '' && $this->gruppen->isInGroup($uid, $g);
	}

	public function plus(): bool {
		return $this->lizenz->hat('dateiarchiv');
	}

	/** Kontingent in Bytes aus den signierten Funktionen (dateiarchiv_<GB>), null ohne Zusatzbaustein */
	public function kontingent(): ?int {
		return self::kontingentAus($this->plus() ? $this->lizenz->funktionen() : []);
	}

	/** @param list<string> $funktionen */
	public static function kontingentAus(array $funktionen): ?int {
		if (!in_array('dateiarchiv', $funktionen, true)) {
			return null;
		}
		$gb = 0;
		foreach ($funktionen as $f) {
			if (preg_match('/^dateiarchiv_(\d{1,6})$/', $f, $m) === 1) {
				$gb = max($gb, (int)$m[1]);
			}
		}
		return $gb > 0 ? $gb * self::GB : null;
	}

	/** @return array{dateien: int, bytes: int} */
	public function bestand(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('id', 'n'))->selectAlias($qb->func()->sum('groesse'), 'b')->from('ma_datei');
		$z = Zeile::eine($qb->executeQuery()) ?? [];
		return ['dateien' => Zeile::int($z, 'n'), 'bytes' => Zeile::int($z, 'b')];
	}

	/**
	 * Legt eine Datei ab.
	 *
	 * @param resource $strom wird gelesen, nicht geschlossen
	 * @return array{id: int, neu: bool, sha256: string, art: string}
	 * @throws DateiFehler
	 */
	public function ablegen($strom, string $name, ?string $mime, ?string $wunschArt, string $quelle, ?string $herkunft, ?int $ncDatei, string $akteur): array {
		if (!$this->plus()) {
			throw new DateiFehler('plus_noetig');
		}
		$name = DateiArt::name($name);
		$max = $this->konfig->maxGroesse();
		$tmp = $this->temp->getTemporaryFile('.mailarchiv-datei');
		if (!is_string($tmp)) {
			throw new DateiFehler('speicher');
		}
		try {
			[$sha, $groesse, $anfang] = self::kopieren($strom, $tmp, $max);
			$vorhanden = $this->nachSha($sha);
			if ($vorhanden !== null) {
				return ['id' => Zeile::int($vorhanden, 'id'), 'neu' => false, 'sha256' => $sha, 'art' => Zeile::str($vorhanden, 'art')];
			}
			$kontingent = $this->kontingent();
			if ($kontingent === null || $this->bestand()['bytes'] + $groesse > $kontingent) {
				throw new DateiFehler('kontingent');
			}
			$art = DateiArt::bestimmen($wunschArt, $name, $anfang);
			$mime = self::mime($mime, $name);
			$lesen = fopen($tmp, 'rb');
			if ($lesen === false) {
				throw new DateiFehler('speicher');
			}
			try {
				$schluessel = $this->speicher->schreiben($lesen, $sha, $groesse);
			} catch (SpeicherFehler $e) {
				throw new DateiFehler($e->getMessage() === 'belegt' ? 'belegt' : 'speicher', 0, $e);
			} finally {
				/** @psalm-suppress RedundantCondition schreiben() kann den Strom schon geschlossen haben */
				if (is_resource($lesen)) {
					fclose($lesen);
				}
			}
			$suchtext = self::suchtext($name, $groesse <= AnhangText::MAX ? (string)file_get_contents($tmp) : '', $mime, $this->temp->getTempBaseDir());
		} finally {
			@unlink($tmp);
		}
		$jetzt = $this->zeit->getTime();
		$frist = DateiArt::fristBis($jetzt, $this->konfig->jahre()[$art] ?? 0);
		// Ein Eintrag einer früher abgebrochenen Ablage derselben Prüfsumme bleibt stehen; die Prüfung verlangt nur, dass
		// jede Prüfsumme mit echtem Eintrag eine Zeile hat und jede Zeile zu ihrem eigenen Eintrag passt.
		$seq = $this->protokoll->schreiben('datei_archiviert', $akteur, $sha, self::eintragDaten($groesse, $art, $quelle, $frist, $name, $mime, $herkunft));
		$qb = $this->db->getQueryBuilder();
		$qb->insert('ma_datei')->values([
			'sha256' => $qb->createNamedParameter($sha),
			'groesse' => $qb->createNamedParameter($groesse, IQueryBuilder::PARAM_INT),
			'name' => $qb->createNamedParameter($name),
			'mime' => $qb->createNamedParameter($mime),
			'art' => $qb->createNamedParameter($art),
			'quelle' => $qb->createNamedParameter($quelle),
			'herkunft' => $qb->createNamedParameter($herkunft === null ? null : self::herkunftKurz($herkunft)),
			'nc_datei' => $qb->createNamedParameter($ncDatei, $ncDatei === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT),
			'nutzer' => $qb->createNamedParameter(mb_substr($akteur, 0, 64)),
			'archiviert_am' => $qb->createNamedParameter($jetzt, IQueryBuilder::PARAM_INT),
			'frist_bis' => $qb->createNamedParameter($frist, $frist === null ? IQueryBuilder::PARAM_NULL : IQueryBuilder::PARAM_INT),
			'speicher' => $qb->createNamedParameter($this->speicher->art()),
			'speicher_schluessel' => $qb->createNamedParameter($schluessel),
			'seq' => $qb->createNamedParameter($seq, IQueryBuilder::PARAM_INT),
			'suchtext' => $qb->createNamedParameter($suchtext),
		]);
		try {
			$qb->executeStatement();
		} catch (DbException $e) {
			if ($e->getReason() !== DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw $e;
			}
			$z = $this->nachSha($sha);
			return ['id' => $z === null ? 0 : Zeile::int($z, 'id'), 'neu' => false, 'sha256' => $sha, 'art' => $art];
		}
		return ['id' => $qb->getLastInsertId(), 'neu' => true, 'sha256' => $sha, 'art' => $art];
	}

	/**
	 * Daten des Protokolleintrags: nur Technisches, Name und Herkunft nur als Prüfsumme (keine Namen oder Pfade im
	 * Protokoll). So fällt jede Änderung dieser Felder in der Zeile beim Abgleich auf (DateiPruefung::passt).
	 *
	 * @return array<string, mixed>
	 */
	public static function eintragDaten(int $groesse, string $art, string $quelle, ?int $frist, string $name, string $mime = '', ?string $herkunft = null): array {
		return ['groesse' => $groesse, 'art' => $art, 'quelle' => $quelle, 'frist_bis' => $frist, 'name_sha256' => hash('sha256', $name),
			'mime' => $mime, 'herkunft_sha256' => $herkunft === null ? null : hash('sha256', self::herkunftKurz($herkunft))];
	}

	/** Herkunft, wie sie in der Zeile steht (höchstens 1000 Zeichen) */
	public static function herkunftKurz(string $herkunft): string {
		return mb_substr($herkunft, 0, 1000);
	}

	/**
	 * Strom in eine Datei kopieren, dabei SHA-256 rechnen.
	 *
	 * @param resource $strom
	 * @return array{0: string, 1: int, 2: string} Prüfsumme, Größe, erste 4 KB
	 */
	public static function kopieren($strom, string $ziel, int $max): array {
		$aus = fopen($ziel, 'wb');
		if ($aus === false) {
			throw new DateiFehler('speicher');
		}
		$ctx = hash_init('sha256');
		$groesse = 0;
		$anfang = '';
		try {
			while (!feof($strom)) {
				$teil = fread($strom, 1048576);
				if ($teil === false) {
					throw new DateiFehler('nicht_lesbar');
				}
				if ($teil === '') {
					continue;
				}
				$groesse += strlen($teil);
				if ($groesse > $max) {
					throw new DateiFehler('zu_gross');
				}
				if (strlen($anfang) < 4096) {
					$anfang .= substr($teil, 0, 4096 - strlen($anfang));
				}
				hash_update($ctx, $teil);
				if (fwrite($aus, $teil) !== strlen($teil)) {
					throw new DateiFehler('speicher');
				}
			}
		} finally {
			fclose($aus);
		}
		if ($groesse === 0) {
			throw new DateiFehler('leer');
		}
		return [hash_final($ctx), $groesse, $anfang];
	}

	/** MIME-Typ: angegebener, wenn er wie ein Typ aussieht, sonst aus der Endung, sonst octet-stream */
	public static function mime(?string $mime, string $name): string {
		$mime = strtolower(trim((string)$mime));
		if ($mime !== '' && strlen($mime) <= 127 && preg_match('#^[a-z0-9.+-]+/[a-z0-9.+-]+$#', $mime) === 1 && $mime !== 'application/octet-stream') {
			return $mime;
		}
		return match (strtolower(pathinfo($name, PATHINFO_EXTENSION))) {
			'pdf' => 'application/pdf',
			'xml' => 'application/xml',
			'txt' => 'text/plain',
			'csv' => 'text/csv',
			'jpg', 'jpeg' => 'image/jpeg',
			'png' => 'image/png',
			'tif', 'tiff' => 'image/tiff',
			'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
			'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
			'odt' => 'application/vnd.oasis.opendocument.text',
			'ods' => 'application/vnd.oasis.opendocument.spreadsheet',
			'eml' => 'message/rfc822',
			'zip' => 'application/zip',
			default => 'application/octet-stream',
		};
	}

	/** Wörter aus Name und (wenn lesbar) Inhalt, mit Leerzeichen umschlossen für die Suche per LIKE */
	public static function suchtext(string $name, string $inhalt, string $mime, ?string $tmpOrdner): string {
		$text = $name . ' ' . pathinfo($name, PATHINFO_FILENAME);
		if ($inhalt !== '') {
			$t = AnhangText::text($mime, $name, $inhalt, $tmpOrdner);
			if ($t !== null) {
				$text .= ' ' . $t;
			}
		}
		$s = ' ';
		foreach (Wortbildner::woerter($text) as $w) {
			if (strlen($s) + strlen($w) + 1 > self::MAX_SUCHTEXT) {
				break;
			}
			$s .= $w . ' ';
		}
		return $s;
	}

	/** @return array<string, mixed>|null */
	public function nachSha(string $sha): ?array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ma_datei')->where($qb->expr()->eq('sha256', $qb->createNamedParameter($sha)));
		return Zeile::eine($qb->executeQuery());
	}

	/** @return array<string, mixed>|null */
	public function zeile(int $id): ?array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ma_datei')->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		return Zeile::eine($qb->executeQuery());
	}

	/** @return array<string, mixed>|null */
	public function eintrag(int $seq): ?array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ma_protokoll')->where($qb->expr()->eq('seq', $qb->createNamedParameter($seq, IQueryBuilder::PARAM_INT)));
		return Zeile::eine($qb->executeQuery());
	}

	/**
	 * Suche: q (Wörter UND, Wortanfang mit *, Phrasen), art, von/bis (Ablagedatum JJJJ-MM-TT), quelle.
	 *
	 * @param array<array-key, mixed> $filter
	 * @return array{treffer: list<array<string, mixed>>, gesamt: int, weiter: bool}
	 */
	public function suchen(array $filter, int $offset, int $limit): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'name', 'mime', 'art', 'groesse', 'archiviert_am', 'frist_bis', 'quelle', 'sha256')->from('ma_datei');
		$this->filtern($qb, $filter);
		$qb->orderBy('archiviert_am', 'DESC')->addOrderBy('id', 'DESC')->setFirstResult($offset)->setMaxResults($limit + 1);
		$zeilen = Zeile::alle($qb->executeQuery());
		$weiter = count($zeilen) > $limit;
		$treffer = array_map(fn (array $z): array => self::kurz($z), array_slice($zeilen, 0, $limit));
		$c = $this->db->getQueryBuilder();
		$c->select($c->func()->count('id', 'n'))->from('ma_datei');
		$this->filtern($c, $filter);
		return ['treffer' => $treffer, 'gesamt' => Zeile::int(Zeile::eine($c->executeQuery()) ?? [], 'n'), 'weiter' => $weiter];
	}

	/**
	 * IDs in der Reihenfolge der Ablage ab einer ID (für Export).
	 *
	 * @param array<array-key, mixed> $filter
	 * @return list<int>
	 */
	public function ids(array $filter, int $abId, int $limit): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from('ma_datei')->where($qb->expr()->gt('id', $qb->createNamedParameter($abId, IQueryBuilder::PARAM_INT)));
		$this->filtern($qb, $filter);
		$qb->orderBy('id')->setMaxResults($limit);
		return array_map(fn (array $z): int => Zeile::int($z, 'id'), Zeile::alle($qb->executeQuery()));
	}

	/**
	 * Liegt die Datei im Umfang (z. B. Zeitraum eines Prüferzugangs)?
	 *
	 * @param array<string, int> $umfang ab_ts, bis_ts
	 */
	public function imUmfang(int $id, array $umfang): bool {
		return $this->ids(['ids' => [$id]] + $umfang, 0, 1) === [$id];
	}

	/** Nur die Filter, die eine Anfrage setzen darf */
	public const FILTER = ['q', 'art', 'von', 'bis', 'quelle'];

	/** @param array<array-key, mixed> $filter */
	private function filtern(IQueryBuilder $qb, array $filter): void {
		$q = is_string($filter['q'] ?? null) ? $filter['q'] : '';
		if ($q !== '') {
			$a = Wortbildner::anfrage($q);
			foreach ($a['woerter'] as $w) {
				$qb->andWhere($qb->expr()->like('suchtext', $qb->createNamedParameter('% ' . $this->db->escapeLikeParameter($w) . ' %')));
			}
			foreach ($a['anfaenge'] as $w) {
				$qb->andWhere($qb->expr()->like('suchtext', $qb->createNamedParameter('% ' . $this->db->escapeLikeParameter($w) . '%')));
			}
			if ($a['woerter'] === [] && $a['anfaenge'] === []) {
				// nichts Suchbares (nur Stoppwörter oder Zeichen): keine Treffer statt alles
				$qb->andWhere($qb->expr()->eq($qb->createFunction('1'), $qb->createFunction('0')));
			}
		}
		$art = $filter['art'] ?? null;
		if (is_string($art) && in_array($art, DateiArt::ARTEN, true)) {
			$qb->andWhere($qb->expr()->eq('art', $qb->createNamedParameter($art)));
		}
		$quelle = $filter['quelle'] ?? null;
		if (is_string($quelle) && in_array($quelle, ['hochladen', 'ordner', 'regel', 'occ'], true)) {
			$qb->andWhere($qb->expr()->eq('quelle', $qb->createNamedParameter($quelle)));
		}
		foreach (['von' => 'gte', 'bis' => 'lte'] as $k => $op) {
			$v = $filter[$k] ?? null;
			if (is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1) {
				$t = strtotime($v . ($k === 'bis' ? ' 23:59:59' : ' 00:00:00') . ' UTC');
				if ($t !== false) {
					$qb->andWhere($qb->expr()->$op('archiviert_am', $qb->createNamedParameter($t, IQueryBuilder::PARAM_INT)));
				}
			}
		}
		// nur intern gesetzt (Umfang eines Prüferzugangs), nie aus der Anfrage übernommen
		foreach (['ab_ts' => 'gte', 'bis_ts' => 'lte'] as $k => $op) {
			if (is_int($filter[$k] ?? null)) {
				$qb->andWhere($qb->expr()->$op('archiviert_am', $qb->createNamedParameter($filter[$k], IQueryBuilder::PARAM_INT)));
			}
		}
		$ids = $filter['ids'] ?? null;
		if (is_array($ids) && $ids !== []) {
			$liste = array_values(array_filter(array_map(fn (mixed $i): int => is_numeric($i) ? (int)$i : 0, array_slice($ids, 0, 1000)), fn (int $i): bool => $i > 0));
			$qb->andWhere($qb->expr()->in('id', $qb->createNamedParameter($liste === [] ? [0] : $liste, IQueryBuilder::PARAM_INT_ARRAY)));
		}
	}

	/**
	 * @param array<string, mixed> $z
	 * @return array<string, mixed>
	 */
	public static function kurz(array $z): array {
		return [
			'id' => Zeile::int($z, 'id'),
			'name' => Zeile::str($z, 'name'),
			'mime' => Zeile::str($z, 'mime'),
			'art' => Zeile::str($z, 'art'),
			'groesse' => Zeile::int($z, 'groesse'),
			'archiviert_am' => Zeile::int($z, 'archiviert_am'),
			'frist_bis' => Zeile::intOderNull($z, 'frist_bis'),
			'quelle' => Zeile::str($z, 'quelle'),
			'sha256' => Zeile::str($z, 'sha256'),
		];
	}

	/**
	 * Einzelheiten: Zeile und Protokolleintrag (echt?). Den Anker ergänzt der Controller (DateiAnker::fuerSeq, Zeit aus der
	 * geprüften Quittung).
	 *
	 * @return array<string, mixed>|null
	 */
	public function details(int $id): ?array {
		$z = $this->zeile($id);
		if ($z === null) {
			return null;
		}
		$seq = Zeile::int($z, 'seq');
		$e = $seq > 0 ? $this->eintrag($seq) : null;
		$echt = $e !== null && $this->protokoll->echt($e) && Zeile::str($e, 'art') === 'datei_archiviert'
			&& hash_equals(Zeile::str($z, 'sha256'), (string)Zeile::strOderNull($e, 'bezug'));
		return self::kurz($z) + [
			'herkunft' => Zeile::strOderNull($z, 'herkunft'),
			'nutzer' => Zeile::str($z, 'nutzer'),
			'seq' => $seq,
			'eintrag' => $e === null ? null : ['seq' => $seq, 'zeit' => Zeile::int($e, 'zeit'), 'hash' => Zeile::str($e, 'hash'), 'echt' => $echt],
			// -1: Die letzte Prüfung der Prüfsumme wich ab (DateiPruefung)
			'geprueft_am' => Zeile::int($z, 'geprueft_am') > 0 ? Zeile::int($z, 'geprueft_am') : null,
			'pruefung_abweichung' => Zeile::intOderNull($z, 'geprueft_am') === -1,
		];
	}

	/**
	 * Original öffnen.
	 *
	 * @return array{name: string, mime: string, strom: resource, groesse: int, sha256: string}|null
	 */
	public function oeffnen(int $id): ?array {
		$z = $this->zeile($id);
		if ($z === null) {
			return null;
		}
		try {
			$s = $this->speicher->lesen(Zeile::str($z, 'speicher_schluessel'));
		} catch (SpeicherFehler) {
			return null;
		}
		return ['name' => Zeile::str($z, 'name'), 'mime' => Zeile::str($z, 'mime'), 'strom' => $s, 'groesse' => Zeile::int($z, 'groesse'), 'sha256' => Zeile::str($z, 'sha256')];
	}

	/**
	 * Prüfsumme einer Datei jetzt neu rechnen: true = stimmt, false = weicht ab oder fehlt, null = unbekannte ID. Verglichen
	 * wird mit dem signierten Eintrag „datei_archiviert“ (echt, gleiche Prüfsumme), nicht nur mit der Zeile: Wer Datei
	 * und Zeile gemeinsam tauscht, bekommt hier kein „unverändert“.
	 */
	public function pruefsumme(int $id): ?bool {
		$z = $this->zeile($id);
		if ($z === null) {
			return null;
		}
		$seq = Zeile::int($z, 'seq');
		$e = $seq > 0 ? $this->eintrag($seq) : null;
		if ($e === null || !$this->protokoll->echt($e) || Zeile::str($e, 'art') !== 'datei_archiviert'
			|| !hash_equals(Zeile::str($z, 'sha256'), (string)Zeile::strOderNull($e, 'bezug'))) {
			return false;
		}
		$ist = '';
		try {
			$s = $this->speicher->lesen(Zeile::str($z, 'speicher_schluessel'));
			$ctx = hash_init('sha256');
			hash_update_stream($ctx, $s);
			fclose($s);
			$ist = hash_final($ctx);
		} catch (\Throwable) {
		}
		return $ist !== '' && hash_equals(Zeile::str($z, 'sha256'), $ist);
	}
}
