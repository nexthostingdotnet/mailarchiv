<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Service;

use OCA\MailArchiv\Db\Zeile;
use OCA\MailArchiv\Notification\Melder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Übernahme von Daten aus Versionen vor 0.3.0 (Migration auf 0.4.0, Sicherheit-3 Nr. 76). Läuft einmal beim Update
 * und danach ohne Wirkung (idempotent):
 * - Jede Mail ohne Anlage-Eintrag mit Mail-ID bekommt „bestand_uebernommen“ (Mail-ID, Frist, gelöscht). Ohne ihn
 *   meldete der Abgleich alte Mails dauerhaft als Abweichung, und das Löschen nach Fristablauf würde verweigert.
 * - Die Frist zählt jetzt ab Archiveingang statt ab dem Date-Kopf: alte Fristen werden nie verkürzt, nur verlängert.
 * - Herkunft (Abruf/Import) aus dem Protokoll nachtragen.
 * - Gespeicherte Passwörter an das aktuelle Ziel (Server, Port, Verfahren, Benutzer) binden; sonst stünden alle
 *   Passwort-Postfächer still, bis jemand das Passwort neu eingibt.
 */
class Bestandsuebernahme {
	public function __construct(
		private IDBConnection $db,
		private ProtokollService $protokoll,
		private RegelService $regeln,
		private GeheimnisService $geheimnis,
		private Melder $melder,
		private HaltService $halt,
	) {
	}

	/**
	 * Migration (Sicherheit-4 Nr. 94/106, Sicherheit-5 Nr. 109): einmalige Erst-Signatur, festgehalten in einem signierten
	 * Merker außerhalb der Datenbank (ProtokollService::erstSignieren). Nur beim ersten Signieren (oder beim Fortsetzen
	 * eines abgebrochenen) wird der Altbestand übernommen. Wer die Migration später erneut auslöst (Zeile in
	 * oc_migrations gelöscht, Signaturen geleert, Mails untergeschoben), erreicht nichts mehr: Der Merker steht auf
	 * „fertig“. Laufende Holds bekommen beim ersten Lauf den Fingerabdruck ihres Filters ins Protokoll (Nr. 110).
	 * Ist die Kette gebrochen, wird nichts signiert und nichts übernommen; nach Klärung: occ mailarchiv:signieren.
	 *
	 * @return array{zustand: string, signiert: int, mails: int, fristen: int, quelle: int, passwoerter: int, holds: int}
	 */
	public function migrieren(): array {
		$s = $this->protokoll->erstSignieren();
		$n = ['zustand' => $s['zustand'], 'signiert' => $s['signiert'], 'mails' => 0, 'fristen' => 0, 'quelle' => 0, 'passwoerter' => 0, 'holds' => 0];
		if (in_array($s['zustand'], ['neu', 'fortgesetzt'], true)) {
			$n = array_merge($n, $this->ausfuehren());
		}
		if (in_array($s['zustand'], ['neu', 'fortgesetzt', 'vorhanden'], true)) {
			$n['holds'] = $this->halt->bestandBestaetigen();
		} elseif ($s['zustand'] !== 'schon') {
			$this->protokoll->schreiben('bestand_migration', 'system', null, ['zustand' => $s['zustand'], 'kette_ok' => false,
				'fehler' => count($s['fehler']), 'beispiele' => array_slice($s['fehler'], 0, 10)]);
			$this->melder->abweichung(0, true, 0, 0);
		}
		return $n;
	}

	/** @return array{mails: int, fristen: int, quelle: int, passwoerter: int} */
	private function ausfuehren(): array {
		// Welche Mails im Protokoll schon einen Anlage-Eintrag haben: ein Bit je Mail-ID (10 Mio. Mails = 1,25 MB)
		$qb = $this->db->getQueryBuilder();
		$qb->selectAlias($qb->func()->max('id'), 'n')->from('ma_mail');
		$max = Zeile::int(Zeile::eine($qb->executeQuery()) ?? [], 'n');
		$mitAnlage = str_repeat("\0", intdiv($max, 8) + 1);
		$seq = 1;
		while (($zeilen = $this->protokoll->nachArten(Abgleich::ANLAGE, $seq)) !== []) {
			foreach ($zeilen as $z) {
				$seq = Zeile::int($z, 'seq') + 1;
				$m = Zeile::json($z, 'daten')['mail'] ?? null;
				if (is_int($m) && $m > 0 && $m <= $max) {
					$mitAnlage[$m >> 3] = chr(ord($mitAnlage[$m >> 3]) | (1 << ($m & 7)));
				}
			}
		}
		$n = ['mails' => 0, 'fristen' => 0, 'quelle' => 0, 'passwoerter' => 0];
		$ab = 0;
		while (true) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('id', 'sha256', 'klasse_id', 'frist_bis', 'archiviert_am', 'datum', 'geloescht_am', 'quelle')->from('ma_mail')
				->where($qb->expr()->gt('id', $qb->createNamedParameter($ab, IQueryBuilder::PARAM_INT)))
				->orderBy('id')->setMaxResults(1000);
			$zeilen = Zeile::alle($qb->executeQuery());
			if ($zeilen === []) {
				break;
			}
			$importiert = $this->importiert(array_values(array_map(fn (array $z): string => Zeile::str($z, 'sha256'),
				array_filter($zeilen, fn (array $z): bool => Zeile::strOderNull($z, 'quelle') === null))));
			foreach ($zeilen as $z) {
				$id = Zeile::int($z, 'id');
				$ab = $id;
				$sha = Zeile::str($z, 'sha256');
				if (Zeile::strOderNull($z, 'quelle') === null) {
					$this->setzen($id, 'quelle', isset($importiert[$sha]) ? 'import' : 'abruf');
					$n['quelle']++;
				}
				if ((ord($mitAnlage[$id >> 3]) & (1 << ($id & 7))) !== 0) {
					continue;
				}
				$geloescht = Zeile::intOderNull($z, 'geloescht_am') !== null;
				$alt = Zeile::intOderNull($z, 'frist_bis');
				$frist = $alt;
				$klasse = Zeile::intOderNull($z, 'klasse_id');
				if (!$geloescht && $klasse !== null) {
					$eingang = Zeile::int($z, 'archiviert_am') ?: Zeile::int($z, 'datum');
					$neu = $this->regeln->fristFuer($klasse, $eingang);
					if ($neu !== null && ($alt === null || $neu > $alt)) {
						$frist = $neu;
					}
				}
				// Frist und Eintrag gemeinsam oder gar nicht
				$this->db->beginTransaction();
				try {
					if ($frist !== $alt && $frist !== null) {
						$this->setzen($id, 'frist_bis', $frist);
						$n['fristen']++;
					}
					$this->protokoll->schreiben('bestand_uebernommen', 'system', $sha, ['mail' => $id, 'frist_bis' => $frist, 'geloescht' => $geloescht]
						+ ($frist !== $alt ? ['frist_vorher' => $alt] : []));
					$this->db->commit();
				} catch (\Throwable $e) {
					$this->db->rollBack();
					throw $e;
				}
				$n['mails']++;
			}
		}
		$n['passwoerter'] = $this->passwoerterBinden();
		if ($n['mails'] + $n['fristen'] + $n['quelle'] + $n['passwoerter'] > 0) {
			$this->protokoll->schreiben('bestand_migration', 'system', null, $n);
		}
		return $n;
	}

	/**
	 * @param list<string> $shas
	 * @return array<string, true> Prüfsummen, zu denen ein Eintrag „importiert“ steht
	 */
	private function importiert(array $shas): array {
		$aus = [];
		if ($shas === []) {
			return $aus;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('bezug')->from('ma_protokoll')->where($qb->expr()->eq('art', $qb->createNamedParameter('importiert')))
			->andWhere($qb->expr()->in('bezug', $qb->createNamedParameter($shas, IQueryBuilder::PARAM_STR_ARRAY)));
		foreach (Zeile::alle($qb->executeQuery()) as $z) {
			$aus[Zeile::str($z, 'bezug')] = true;
		}
		return $aus;
	}

	private function passwoerterBinden(): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'host', 'port', 'sicherheit', 'benutzer', 'geheimnis')->from('ma_postfach')
			->where($qb->expr()->eq('auth_art', $qb->createNamedParameter('passwort')))
			->andWhere($qb->expr()->isNotNull('geheimnis'));
		$n = 0;
		foreach (Zeile::alle($qb->executeQuery()) as $p) {
			$g = $this->geheimnis->entschluesseln(Zeile::strOderNull($p, 'geheimnis'));
			if (!is_string($g['passwort'] ?? null) || $g['passwort'] === '' || isset($g['ziel'])) {
				continue;
			}
			$g['ziel'] = PostfachService::ziel(Zeile::str($p, 'host'), Zeile::int($p, 'port'), Zeile::str($p, 'sicherheit'), Zeile::str($p, 'benutzer'));
			$up = $this->db->getQueryBuilder();
			$up->update('ma_postfach')->set('geheimnis', $up->createNamedParameter($this->geheimnis->verschluesseln($g)))
				->where($up->expr()->eq('id', $up->createNamedParameter(Zeile::int($p, 'id'), IQueryBuilder::PARAM_INT)))->executeStatement();
			$n++;
		}
		return $n;
	}

	private function setzen(int $id, string $spalte, int|string $wert): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update('ma_mail')->set($spalte, $qb->createNamedParameter($wert, is_int($wert) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
	}
}
