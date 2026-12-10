<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Service;

use OCA\MailArchiv\Abholung\Zeitbudget;
use OCA\MailArchiv\Db\Zeile;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DbException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Verkettetes, nur anhängendes Protokoll (ma_protokoll). Einträge werden nie geändert oder gelöscht.
 * seq wird als „letzte + 1“ eingefügt; bei Schlüsselkonflikt (paralleler Schreiber) wird neu gelesen und wiederholt.
 * In die Daten kommen keine Betreffs, Namen oder Inhalte – nur technische Angaben und Prüfsummen.
 */
class ProtokollService {
	public function __construct(
		private IDBConnection $db,
		private ITimeFactory $zeit,
		private Signatur $signatur,
		private Hochwasser $hochwasser,
		private Merker $merker,
	) {
	}

	/**
	 * @param array<array-key, mixed> $daten
	 * @return int seq des neuen Eintrags
	 * @psalm-suppress PossiblyUnusedReturnValue
	 */
	public function schreiben(string $art, string $akteur, ?string $bezug = null, array $daten = []): int {
		$akteur = mb_substr($akteur, 0, 64);
		for ($versuch = 0; $versuch < 20; $versuch++) {
			[$letzteSeq, $letzterHash] = $this->kopf();
			$seq = $letzteSeq + 1;
			$jetzt = $this->zeit->getTime();
			$hash = Kette::hash($letzterHash, $seq, $jetzt, $art, $akteur, $bezug, $daten);
			$qb = $this->db->getQueryBuilder();
			$qb->insert('ma_protokoll')->values([
				'seq' => $qb->createNamedParameter($seq, IQueryBuilder::PARAM_INT),
				'zeit' => $qb->createNamedParameter($jetzt, IQueryBuilder::PARAM_INT),
				'art' => $qb->createNamedParameter($art),
				'akteur' => $qb->createNamedParameter($akteur),
				'bezug' => $qb->createNamedParameter($bezug),
				'daten' => $qb->createNamedParameter(Kette::json($daten)),
				'vorher' => $qb->createNamedParameter($letzterHash),
				'hash' => $qb->createNamedParameter($hash),
				'sig' => $qb->createNamedParameter($this->signatur->von($hash)),
			]);
			try {
				$qb->executeStatement();
				// Hochwasser außerhalb der Datenbank am Ende des Vorgangs nachziehen (Sicherheit-5 Nr. 117 c)
				$this->hochwasser->vormerken();
				return $seq;
			} catch (DbException $e) {
				if ($e->getReason() !== DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
					throw $e;
				}
				usleep(random_int(1000, 20000));
			}
		}
		throw new \RuntimeException('protokoll_konflikt');
	}

	/** @return array{0: int, 1: string} letzte seq und deren Hash */
	public function kopf(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('seq', 'hash')->from('ma_protokoll')->orderBy('seq', 'DESC')->setMaxResults(1);
		$z = Zeile::eine($qb->executeQuery());
		if ($z === null) {
			return [0, Kette::ANFANG];
		}
		return [Zeile::int($z, 'seq'), Zeile::str($z, 'hash')];
	}

	/**
	 * Die (nicht zurückgenommene) Löschung einer Mail aus dem Protokoll, wenn ihr Eintrag echt, signiert und verkettet
	 * ist; sonst null. Grundlage für das Nachholen einer abgebrochenen Löschung (dort wird alles frisch geprüft).
	 *
	 * @return array{zeit: int, grund: string}|null
	 */
	public function protokollierteLoeschung(int $mailId, string $sha): ?array {
		$letzter = null;
		foreach ($this->zuBezuegen([$sha]) as $z) {
			if (in_array(Zeile::str($z, 'art'), ['geloescht', 'loeschung_abgebrochen'], true) && (Zeile::json($z, 'daten')['mail'] ?? null) === $mailId) {
				$letzter = $z;
			}
		}
		if ($letzter === null || Zeile::str($letzter, 'art') !== 'geloescht' || !$this->echt($letzter)
			|| !$this->nachfolgerPasst(Zeile::int($letzter, 'seq'), Zeile::str($letzter, 'hash'))) {
			return null;
		}
		$g = Zeile::json($letzter, 'daten')['grund'] ?? null;
		return ['zeit' => Zeile::int($letzter, 'zeit'), 'grund' => is_string($g) ? $g : ''];
	}

	/**
	 * Die jüngsten echten (signierten) Einträge einer Art, neueste zuerst. Grundlage für Zustände, die nicht in der
	 * änderbaren App-Konfiguration stehen dürfen (Fortsetzungspunkt der Prüfung, Sicherheit-4 Nr. 106).
	 *
	 * Seitenweise, bis $limit echte gefunden sind (höchstens 50 Seiten): Unsignierte Zeilen davor verdrängen die echten
	 * nicht mehr (Sicherheit-5 Nr. 123). $unechtAb ist danach die kleinste seq einer unechten Zeile, die neuer ist als der
	 * jüngste echte Eintrag, sonst null.
	 *
	 * @return list<array{seq: int, zeit: int, daten: array<array-key, mixed>}>
	 */
	public function letzteEchte(string $art, int $limit, ?int &$unechtAb = null): array {
		$unechtAb = null;
		$aus = [];
		$vor = null;
		for ($seite = 0; $seite < 50 && count($aus) < $limit; $seite++) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('*')->from('ma_protokoll')->where($qb->expr()->eq('art', $qb->createNamedParameter($art)))
				->orderBy('seq', 'DESC')->setMaxResults(400);
			if ($vor !== null) {
				$qb->andWhere($qb->expr()->lt('seq', $qb->createNamedParameter($vor, IQueryBuilder::PARAM_INT)));
			}
			$zeilen = Zeile::alle($qb->executeQuery());
			if ($zeilen === []) {
				break;
			}
			foreach ($zeilen as $z) {
				$vor = Zeile::int($z, 'seq');
				if ($this->echt($z)) {
					$aus[] = ['seq' => $vor, 'zeit' => Zeile::int($z, 'zeit'), 'daten' => Zeile::json($z, 'daten')];
					if (count($aus) >= $limit) {
						break;
					}
				} elseif ($aus === []) {
					$unechtAb = $vor;
				}
			}
		}
		return $aus;
	}

	/**
	 * Alle echten (signierten) Einträge bestimmter Arten, älteste zuerst. Nur für seltene Arten (Holds).
	 *
	 * @param list<string> $arten
	 * @return list<array{seq: int, art: string, daten: array<array-key, mixed>}>
	 */
	public function echteNachArten(array $arten): array {
		$aus = [];
		$ab = 0;
		while (true) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('*')->from('ma_protokoll')->where($qb->expr()->in('art', $qb->createNamedParameter($arten, IQueryBuilder::PARAM_STR_ARRAY)))
				->andWhere($qb->expr()->gt('seq', $qb->createNamedParameter($ab, IQueryBuilder::PARAM_INT)))
				->orderBy('seq', 'ASC')->setMaxResults(1000);
			$zeilen = Zeile::alle($qb->executeQuery());
			if ($zeilen === []) {
				return $aus;
			}
			foreach ($zeilen as $z) {
				$ab = Zeile::int($z, 'seq');
				if ($this->echt($z)) {
					$aus[] = ['seq' => $ab, 'art' => Zeile::str($z, 'art'), 'daten' => Zeile::json($z, 'daten')];
				}
			}
		}
	}

	/**
	 * Einmalige Erst-Signatur (Migration, Sicherheit-5 Nr. 109). Ein signierter Merker außerhalb der Datenbank hält fest,
	 * bis zu welcher seq sie reicht. Steht er auf „fertig“, wird nie wieder etwas signiert: Wer in der Datenbank alle
	 * Signaturen leert und die Migration erneut auslöst, bekommt seine Fälschungen nicht signiert. Fehlt der Merker, wird er
	 * vor allem anderen auf den jetzigen Kopf gesetzt; danach Angehängtes signiert die App selbst beim Schreiben.
	 *
	 * Zustände: neu (erstmals signiert), fortgesetzt (abgebrochene Erst-Signatur beendet), schon (fertig, nichts getan),
	 * vorhanden (signierte schon vor dem Merker: nur Merker gesetzt), kette_gebrochen (Kette bis zum Merker nicht in
	 * Ordnung: nichts signiert), merker_ungueltig, merker_passt_nicht (Zeile am Merker geändert: nichts signiert).
	 *
	 * @return array{zustand: string, signiert: int, fehler: list<array{seq: int, art: string}>}
	 */
	public function erstSignieren(): array {
		$m = $this->merker->signiert();
		$zustand = self::signierPlan($m, fn (): bool => $this->merker->hochwasser(false) !== null || $this->einEchter());
		if (in_array($zustand, ['merker_ungueltig', 'schon'], true)) {
			return ['zustand' => $zustand, 'signiert' => 0, 'fehler' => []];
		}
		if ($m === null || $m === false) {
			[$seq, $kopf] = $this->kopf();
			$this->merker->signiertSetzen($seq, $kopf, $zustand === 'vorhanden');
			if ($zustand === 'vorhanden') {
				return ['zustand' => $zustand, 'signiert' => 0, 'fehler' => []];
			}
			$m = ['bis' => $seq, 'hash' => $kopf, 'fertig' => false];
		}
		if ($m['bis'] > 0 && !hash_equals($m['hash'], $this->hochwasser->hashBei($m['bis']) ?? '')) {
			return ['zustand' => 'merker_passt_nicht', 'signiert' => 0, 'fehler' => []];
		}
		// Die Kette bis zum Merker liegt über den Hash seiner Zeile fest; geprüft wird sie trotzdem ganz (ohne Signatur)
		$k = $this->pruefen(1, $m['bis'], null, false);
		if (!$k['ok']) {
			return ['zustand' => 'kette_gebrochen', 'signiert' => 0, 'fehler' => $k['fehler']];
		}
		$n = $this->signierenBis($m['bis'], false);
		$this->merker->signiertSetzen($m['bis'], $m['hash'], true);
		return ['zustand' => $zustand, 'signiert' => $n, 'fehler' => []];
	}

	/**
	 * Alle Einträge neu signieren: nach einem geänderten `secret` oder nach dem Zurückspielen einer Sicherung (nur per occ,
	 * Sicherheit-5 Nr. 123). Nur wenn die Kette ohne Signatur in Ordnung ist, die Zeile am Hochwasser noch ihren Hash hat
	 * und nach dem Hochwasser keine Zeile ohne gültige Signatur steht (die schrieb dann nicht die App).
	 *
	 * @return array{ok: bool, grund: string, signiert: int}
	 */
	public function allesNeuSignieren(string $akteur): array {
		[$seq, $kopf] = $this->kopf();
		if (!$this->pruefen(1, $seq, null, false)['ok']) {
			return ['ok' => false, 'grund' => 'kette_gebrochen', 'signiert' => 0];
		}
		$h = $this->merker->hochwasser(false);
		if ($h === false) {
			return ['ok' => false, 'grund' => 'hochwasser_ungueltig', 'signiert' => 0];
		}
		if ($h !== null) {
			if ($h['seq'] > $seq || ($h['seq'] > 0 && !hash_equals($h['hash'], $this->hochwasser->hashBei($h['seq']) ?? ''))) {
				return ['ok' => false, 'grund' => 'hochwasser_passt_nicht', 'signiert' => 0];
			}
			$qb = $this->db->getQueryBuilder();
			$qb->select('*')->from('ma_protokoll')->where($qb->expr()->gt('seq', $qb->createNamedParameter($h['seq'], IQueryBuilder::PARAM_INT)));
			foreach (Zeile::alle($qb->executeQuery()) as $z) {
				if (!$this->echt($z)) {
					return ['ok' => false, 'grund' => 'unsigniert_nach_hochwasser', 'signiert' => 0];
				}
			}
		}
		$n = $this->signierenBis($seq, true);
		$this->merker->signiertSetzen($seq, $kopf, true);
		$this->hochwasser->neu();
		$this->schreiben('neu_signiert', $akteur, null, ['bis' => $seq, 'zeilen' => $n]);
		return ['ok' => true, 'grund' => '', 'signiert' => $n];
	}

	/**
	 * Was die Erst-Signatur tun darf (rein, für den Test des Angriffs aus Nr. 109). Ein fertiger Merker heißt immer
	 * „schon“, egal was in der Datenbank steht. Ohne Merker: „vorhanden“, wenn es schon ein Hochwasser oder eine gültig
	 * signierte Zeile gibt (dann wird nichts signiert), sonst „neu“.
	 *
	 * @param array{bis: int, hash: string, fertig: bool}|false|null $merker
	 * @param callable(): bool $vorhanden
	 */
	public static function signierPlan(array|false|null $merker, callable $vorhanden): string {
		if ($merker === false) {
			return 'merker_ungueltig';
		}
		if ($merker !== null) {
			return $merker['fertig'] ? 'schon' : 'fortgesetzt';
		}
		return $vorhanden() ? 'vorhanden' : 'neu';
	}

	/** Gibt es eine Zeile mit gültiger Signatur? */
	private function einEchter(): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ma_protokoll')->where($qb->expr()->isNotNull('sig'))->orderBy('seq', 'DESC')->setMaxResults(20);
		foreach (Zeile::alle($qb->executeQuery()) as $z) {
			if ($this->echt($z)) {
				return true;
			}
		}
		return false;
	}

	/** Zeilen bis $bis signieren, seitenweise in Transaktionen; $alle: auch schon signierte (neu) */
	private function signierenBis(int $bis, bool $alle): int {
		$n = 0;
		$ab = 0;
		while (true) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('seq', 'hash')->from('ma_protokoll')->where($qb->expr()->gt('seq', $qb->createNamedParameter($ab, IQueryBuilder::PARAM_INT)))
				->andWhere($qb->expr()->lte('seq', $qb->createNamedParameter($bis, IQueryBuilder::PARAM_INT)))->orderBy('seq')->setMaxResults(1000);
			if (!$alle) {
				$qb->andWhere($qb->expr()->isNull('sig'));
			}
			$zeilen = Zeile::alle($qb->executeQuery());
			if ($zeilen === []) {
				return $n;
			}
			$this->db->beginTransaction();
			try {
				foreach ($zeilen as $z) {
					$ab = Zeile::int($z, 'seq');
					$up = $this->db->getQueryBuilder();
					$up->update('ma_protokoll')->set('sig', $up->createNamedParameter($this->signatur->von(Zeile::str($z, 'hash'))))
						->where($up->expr()->eq('seq', $up->createNamedParameter($ab, IQueryBuilder::PARAM_INT)))->executeStatement();
					$n++;
				}
				$this->db->commit();
			} catch (\Throwable $e) {
				$this->db->rollBack();
				throw $e;
			}
		}
	}

	/**
	 * Suchwörter, Adressen und Zeiträume aus Einsicht, Prüferzugang, Hold-Vorschau und Export sehen nur echte Admins:
	 * ein delegierter Verwalter erführe sonst, wonach Revision oder Prüfer suchen (Sicherheit-3 Nr. 79). Der Eintrag
	 * selbst bleibt unverändert (Kette), Hash und Prüfung zeigen weiter, dass er echt ist.
	 *
	 * @param array<array-key, mixed> $daten
	 * @return array<array-key, mixed>
	 */
	public static function ohneFilter(array $daten): array {
		foreach (['filter', 'adressen', 'suche'] as $k) {
			if (array_key_exists($k, $daten)) {
				$daten[$k] = 'verborgen';
			}
		}
		return $daten;
	}

	/**
	 * Suchwörter und Adressen in einem gespeicherten Filter (Hold, Prüfer, Einsicht) für delegierte Verwalter verbergen.
	 * Zeitraum, Postfächer und Klassen bleiben sichtbar (sie verraten keinen Suchbegriff).
	 *
	 * @param array<array-key, mixed> $filter
	 * @return array<array-key, mixed>
	 */
	public static function filterVerbergen(array $filter): array {
		if (($filter['suche'] ?? '') !== '' && ($filter['suche'] ?? null) !== null) {
			$filter['suche'] = 'verborgen';
		}
		if (is_array($filter['adressen'] ?? null) && $filter['adressen'] !== []) {
			$filter['adressen'] = ['verborgen'];
		}
		return $filter;
	}

	/** Höchste Mail-ID in den letzten Anlage-Einträgen (Obergrenze für den Abgleich) */
	public function letzteMailId(array $arten): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select('daten')->from('ma_protokoll')
			->where($qb->expr()->in('art', $qb->createNamedParameter($arten, IQueryBuilder::PARAM_STR_ARRAY)))
			->orderBy('seq', 'DESC')->setMaxResults(500);
		$max = 0;
		foreach (Zeile::alle($qb->executeQuery()) as $z) {
			$m = Zeile::json($z, 'daten')['mail'] ?? null;
			if (is_int($m) && $m > $max) {
				$max = $m;
			}
		}
		return $max;
	}

	/** Der nächste Eintrag verweist auf diesen Hash (der jüngste Eintrag hat noch keinen Nachfolger). */
	private function nachfolgerPasst(int $seq, string $hash): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('vorher')->from('ma_protokoll')->where($qb->expr()->eq('seq', $qb->createNamedParameter($seq + 1, IQueryBuilder::PARAM_INT)));
		$n = Zeile::eine($qb->executeQuery());
		return $n === null ? $this->kopf()[0] === $seq : hash_equals($hash, Zeile::str($n, 'vorher'));
	}

	/**
	 * Einträge bestimmter Arten ab einer seq, seitenweise (für den Abgleich mit der Mail-Tabelle).
	 *
	 * @param list<string> $arten
	 * @return list<array<string, mixed>>
	 */
	public function nachArten(array $arten, int $abSeq, int $limit = 2000): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('seq', 'art', 'bezug', 'daten')->from('ma_protokoll')
			->where($qb->expr()->in('art', $qb->createNamedParameter($arten, IQueryBuilder::PARAM_STR_ARRAY)))
			->andWhere($qb->expr()->gte('seq', $qb->createNamedParameter($abSeq, IQueryBuilder::PARAM_INT)))
			->orderBy('seq', 'ASC')->setMaxResults($limit);
		return Zeile::alle($qb->executeQuery());
	}

	/** Passt ein gelesener Eintrag zu seinem eigenen Hash, und ist dieser signiert? (Einzelprüfung, z. B. vor dem Löschen) */
	public function echt(array $z): bool {
		$soll = Kette::hash(Zeile::str($z, 'vorher'), Zeile::int($z, 'seq'), Zeile::int($z, 'zeit'), Zeile::str($z, 'art'), Zeile::str($z, 'akteur'),
			Zeile::strOderNull($z, 'bezug'), Zeile::json($z, 'daten'));
		return hash_equals($soll, Zeile::str($z, 'hash')) && $this->signatur->passt(Zeile::strOderNull($z, 'sig'), $soll);
	}

	/**
	 * Protokollierte Frist einer Mail aus Anlage- und Klassen-Einträgen. null, wenn es keinen echten Anlage-Eintrag zu
	 * dieser Mail-ID UND dieser Prüfsumme gibt oder ein Eintrag nicht zu seinem Hash, seiner Signatur oder seinem
	 * Nachfolger passt. Sonst: frist = zuletzt protokollierte Frist, max = längste je protokollierte (eine Frist wird nie
	 * verkürzt, Sicherheit-5 Nr. 110), beginn = Zeitpunkt der Archivierung laut Protokoll, archiviert_am = derselbe Wert,
	 * wenn er genau so in der Tabelle stehen muss (sonst null), server_eingang = Eingang laut Mailserver (false: nicht
	 * protokolliert, ältere Version), postfaecher = protokollierte Postfächer.
	 *
	 * @return array{frist: ?int, max: ?int, beginn: int, archiviert_am: ?int, server_eingang: int|null|false, postfaecher: list<int>}|null
	 */
	public function protokollierteFrist(int $mailId, string $sha): ?array {
		$frist = null;
		$max = null;
		$beginn = null;
		$genau = null;
		$serverEingang = false;
		$postfaecher = [];
		foreach ($this->zuBezuegen([$sha]) as $z) {
			$art = Zeile::str($z, 'art');
			$d = Zeile::json($z, 'daten');
			if (!in_array($art, ['archiviert', 'importiert', 'bestand_uebernommen', 'klasse'], true) || ($d['mail'] ?? null) !== $mailId) {
				continue;
			}
			// Eigener Hash UND Verkettung zum Nachfolger: wer Frist und Hash einer alten Zeile neu rechnet, bricht die Kette
			if (!$this->echt($z) || !$this->nachfolgerPasst(Zeile::int($z, 'seq'), Zeile::str($z, 'hash'))) {
				return null;
			}
			$f = $d['frist_bis'] ?? null;
			$frist = is_int($f) ? $f : null;
			if ($frist !== null) {
				$max = max($max ?? $frist, $frist);
			}
			if (is_int($d['postfach'] ?? null)) {
				$postfaecher[] = $d['postfach'];
			}
			if ($art !== 'klasse' && $beginn === null) {
				$e = $d['eingang'] ?? null;
				$beginn = $art === 'bestand_uebernommen' || !is_int($e) ? Zeile::int($z, 'zeit') : $e;
				$genau = $art !== 'bestand_uebernommen' && is_int($e) ? $e : null;
				if (array_key_exists('server_eingang', $d)) {
					$serverEingang = is_int($d['server_eingang']) ? $d['server_eingang'] : null;
				}
			}
		}
		return $beginn === null ? null : ['frist' => $frist, 'max' => $max, 'beginn' => $beginn, 'archiviert_am' => $genau,
			'server_eingang' => $serverEingang, 'postfaecher' => array_values(array_unique($postfaecher))];
	}

	/**
	 * Prüft die Kette von $ab an (Lücken, Verkettung, Hash und Signatur jedes Eintrags).
	 *
	 * Mit $budget bricht die Prüfung nach einem Block ab ('fertig' => false); 'bis' ist dann der letzte geprüfte Eintrag.
	 * Nach mehr als 100 Fehlern ebenso: die nächste Prüfung setzt dahinter fort, statt die Runde als vollständig zu zählen.
	 * $signatur = false nur bei der Migration, die die Kette vor dem ersten Signieren prüft.
	 *
	 * @return array{ok: bool, geprueft: int, bis: int, fehler: list<array{seq: int, art: string}>, fertig: bool}
	 */
	public function pruefen(int $ab = 1, ?int $bis = null, ?Zeitbudget $budget = null, bool $signatur = true): array {
		$fertig = true;
		$fehler = [];
		$geprueft = 0;
		$erwartetSeq = $ab;
		if ($ab > 1) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('hash')->from('ma_protokoll')->where($qb->expr()->eq('seq', $qb->createNamedParameter($ab - 1, IQueryBuilder::PARAM_INT)));
			$z = Zeile::eine($qb->executeQuery());
			$vorher = $z === null ? null : Zeile::str($z, 'hash');
			if ($vorher === null) {
				$fehler[] = ['seq' => $ab - 1, 'art' => 'fehlt'];
			}
		} else {
			$vorher = Kette::ANFANG;
		}
		$letzte = $ab - 1;
		while (true) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('*')->from('ma_protokoll')
				->where($qb->expr()->gte('seq', $qb->createNamedParameter($erwartetSeq, IQueryBuilder::PARAM_INT)))
				->orderBy('seq', 'ASC')->setMaxResults(1000);
			if ($bis !== null) {
				$qb->andWhere($qb->expr()->lte('seq', $qb->createNamedParameter($bis, IQueryBuilder::PARAM_INT)));
			}
			$zeilen = Zeile::alle($qb->executeQuery());
			if ($zeilen === []) {
				break;
			}
			foreach ($zeilen as $z) {
				$seq = Zeile::int($z, 'seq');
				if ($seq !== $erwartetSeq) {
					$fehler[] = ['seq' => $erwartetSeq, 'art' => 'luecke'];
					$vorher = null;
				}
				$daten = Zeile::json($z, 'daten');
				$soll = Kette::hash(Zeile::str($z, 'vorher'), $seq, Zeile::int($z, 'zeit'), Zeile::str($z, 'art'), Zeile::str($z, 'akteur'), Zeile::strOderNull($z, 'bezug'), $daten);
				if (!hash_equals($soll, Zeile::str($z, 'hash'))) {
					$fehler[] = ['seq' => $seq, 'art' => 'hash'];
				} elseif ($signatur && !$this->signatur->passt(Zeile::strOderNull($z, 'sig'), $soll)) {
					$fehler[] = ['seq' => $seq, 'art' => 'signatur'];
				}
				if ($vorher !== null && !hash_equals($vorher, Zeile::str($z, 'vorher'))) {
					$fehler[] = ['seq' => $seq, 'art' => 'verkettung'];
				}
				$vorher = Zeile::str($z, 'hash');
				$erwartetSeq = $seq + 1;
				$letzte = $seq;
				$geprueft++;
				if (count($fehler) > 100) {
					$fertig = false;
					break 2;
				}
			}
			if ($budget !== null && $budget->abgelaufen()) {
				$fertig = false;
				break;
			}
		}
		return ['ok' => $fehler === [], 'geprueft' => $geprueft, 'bis' => $letzte, 'fehler' => $fehler, 'fertig' => $fertig];
	}

	/**
	 * @param array{art?: string, akteur?: string, bezug?: string, von?: int, bis?: int} $filter
	 * @return list<array<string, mixed>>
	 */
	public function liste(array $filter, int $offset = 0, int $limit = 100, bool $filterZeigen = true): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ma_protokoll')->orderBy('seq', 'DESC')->setFirstResult(max(0, $offset))->setMaxResults(max(1, min(1000, $limit)));
		if (($filter['art'] ?? '') !== '') {
			$qb->andWhere($qb->expr()->eq('art', $qb->createNamedParameter($filter['art'] ?? '')));
		}
		if (($filter['akteur'] ?? '') !== '') {
			$qb->andWhere($qb->expr()->eq('akteur', $qb->createNamedParameter($filter['akteur'] ?? '')));
		}
		if (($filter['bezug'] ?? '') !== '') {
			$qb->andWhere($qb->expr()->eq('bezug', $qb->createNamedParameter($filter['bezug'] ?? '')));
		}
		if (isset($filter['von'])) {
			$qb->andWhere($qb->expr()->gte('zeit', $qb->createNamedParameter($filter['von'], IQueryBuilder::PARAM_INT)));
		}
		if (isset($filter['bis'])) {
			$qb->andWhere($qb->expr()->lte('zeit', $qb->createNamedParameter($filter['bis'], IQueryBuilder::PARAM_INT)));
		}
		$aus = [];
		foreach (Zeile::alle($qb->executeQuery()) as $z) {
			$aus[] = [
				'seq' => Zeile::int($z, 'seq'),
				'zeit' => Zeile::int($z, 'zeit'),
				'art' => Zeile::str($z, 'art'),
				'akteur' => Zeile::str($z, 'akteur'),
				'bezug' => Zeile::strOderNull($z, 'bezug'),
				'daten' => $filterZeigen ? Zeile::json($z, 'daten') : self::ohneFilter(Zeile::json($z, 'daten')),
				'vorher' => Zeile::str($z, 'vorher'),
				'hash' => Zeile::str($z, 'hash'),
			];
		}
		return $aus;
	}

	/**
	 * Einträge zu bestimmten Prüfsummen (für den Prüfungsexport).
	 *
	 * @param list<string> $bezuege
	 * @return list<array<string, mixed>>
	 */
	public function zuBezuegen(array $bezuege): array {
		$aus = [];
		foreach (array_chunk($bezuege, 500) as $teil) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('*')->from('ma_protokoll')
				->where($qb->expr()->in('bezug', $qb->createNamedParameter($teil, IQueryBuilder::PARAM_STR_ARRAY)))
				->orderBy('seq', 'ASC');
			foreach (Zeile::alle($qb->executeQuery()) as $z) {
				$aus[] = $z;
			}
		}
		usort($aus, fn (array $a, array $b): int => Zeile::int($a, 'seq') <=> Zeile::int($b, 'seq'));
		return $aus;
	}
}
