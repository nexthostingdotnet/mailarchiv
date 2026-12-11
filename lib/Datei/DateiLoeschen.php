<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Datei;

use OCA\MailArchiv\Db\Zeile;
use OCA\MailArchiv\Notification\Melder;
use OCA\MailArchiv\Service\ProtokollService;
use OCA\MailArchiv\Speicher\DateiSpeicher;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Löschen einer archivierten Datei, immer mit zweiter Person (wie die Einzel-Löschung von Mails):
 * 1. Ein Archivverwalter beantragt mit Begründung: signierter Eintrag „datei_loeschantrag“.
 * 2. Ein anderer Archivverwalter gibt frei oder lehnt ab: „datei_geloescht“ bzw. „datei_loeschantrag_abgelehnt“.
 *
 * Antrag und Entscheidung stehen nur in der Protokollkette (keine eigene Tabelle): Wer sie in der Datenbank ändert,
 * fällt bei der Kettenprüfung auf. Der Abgleich (DateiPruefung::abgleichen) nimmt eine fehlende Zeile nur hin, wenn ein
 * echter Eintrag „datei_geloescht“ für diese Prüfsumme nach der Ablage steht.
 *
 * Vor Ablauf der Aufbewahrung ist das möglich (z. B. Datei versehentlich abgelegt, Löschanspruch), der Antrag zeigt das
 * aber deutlich („vor Fristende“). Solange irgendein Aufbewahrungsstopp (Legal Hold) aktiv ist, wird nichts gelöscht.
 * Nach der Löschung bleibt im Protokoll nur Technisches: Prüfsumme, Größe, Art, wer beantragt und wer freigegeben hat.
 */
class DateiLoeschen {
	/** Ein offener Antrag gilt so lange (Sekunden) */
	public const ANTRAG_GILT = 30 * 86400;
	public const GRUND_MIN = 10;
	public const GRUND_MAX = 500;

	public function __construct(
		private IDBConnection $db,
		private DateiService $dateien,
		private DateiSpeicher $speicher,
		private ProtokollService $protokoll,
		private Melder $melder,
		private ITimeFactory $zeit,
	) {
	}

	/**
	 * @return int seq des Antrags
	 * @throws DateiFehler nicht_gefunden, grund, antrag_offen, halt_aktiv
	 */
	public function beantragen(int $id, string $grund, string $akteur): int {
		$z = $this->dateien->zeile($id);
		if ($z === null) {
			throw new DateiFehler('nicht_gefunden');
		}
		$grund = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $grund) ?? '');
		if (mb_strlen($grund) < self::GRUND_MIN || mb_strlen($grund) > self::GRUND_MAX) {
			throw new DateiFehler('grund');
		}
		if ($this->haltAktiv()) {
			throw new DateiFehler('halt_aktiv');
		}
		foreach ($this->antraege() as $a) {
			if ($a['datei'] === $id) {
				throw new DateiFehler('antrag_offen');
			}
		}
		$frist = Zeile::intOderNull($z, 'frist_bis');
		$seq = $this->protokoll->schreiben('datei_loeschantrag', $akteur, Zeile::str($z, 'sha256'), [
			'datei' => $id, 'grund' => $grund, 'vor_fristende' => $frist === null || $frist > $this->zeit->getTime(),
		]);
		$this->melder->dateiLoeschantrag($seq, $akteur);
		return $seq;
	}

	/**
	 * Offene Anträge (echt, jünger als ANTRAG_GILT, noch nicht entschieden, Datei noch da).
	 *
	 * @return list<array{antrag: int, zeit: int, von: string, grund: string, vor_fristende: bool, datei: int, name: string, art: string, frist_bis: ?int, groesse: int}>
	 */
	public function antraege(): array {
		$entschieden = [];
		foreach ($this->protokoll->echteNachArten(['datei_geloescht', 'datei_loeschantrag_abgelehnt']) as $e) {
			if (is_int($e['daten']['antrag'] ?? null)) {
				$entschieden[$e['daten']['antrag']] = true;
			}
		}
		$ab = $this->zeit->getTime() - self::ANTRAG_GILT;
		$aus = [];
		foreach ($this->protokoll->echteNachArten(['datei_loeschantrag']) as $e) {
			if (isset($entschieden[$e['seq']]) || !is_int($e['daten']['datei'] ?? null)) {
				continue;
			}
			$voll = $this->dateien->eintrag($e['seq']);
			$z = $this->dateien->zeile($e['daten']['datei']);
			if ($voll === null || Zeile::int($voll, 'zeit') < $ab || $z === null
				|| !hash_equals(Zeile::str($z, 'sha256'), (string)Zeile::strOderNull($voll, 'bezug'))) {
				continue;
			}
			$aus[] = [
				'antrag' => $e['seq'], 'zeit' => Zeile::int($voll, 'zeit'), 'von' => Zeile::str($voll, 'akteur'),
				'grund' => is_string($e['daten']['grund'] ?? null) ? $e['daten']['grund'] : '', 'vor_fristende' => ($e['daten']['vor_fristende'] ?? true) === true,
				'datei' => $e['daten']['datei'], 'name' => Zeile::str($z, 'name'), 'art' => Zeile::str($z, 'art'),
				'frist_bis' => Zeile::intOderNull($z, 'frist_bis'), 'groesse' => Zeile::int($z, 'groesse'),
			];
		}
		return $aus;
	}

	/**
	 * Freigeben oder ablehnen. Die zweite Person muss eine andere sein als die beantragende.
	 *
	 * @return string ok, nicht_gefunden, selbst, halt_aktiv
	 */
	public function entscheiden(int $antrag, bool $freigeben, string $akteur): string {
		$a = null;
		foreach ($this->antraege() as $x) {
			if ($x['antrag'] === $antrag) {
				$a = $x;
			}
		}
		if ($a === null) {
			return 'nicht_gefunden';
		}
		if ($a['von'] === $akteur) {
			return 'selbst';
		}
		$z = $this->dateien->zeile($a['datei']);
		if ($z === null) {
			return 'nicht_gefunden';
		}
		$sha = Zeile::str($z, 'sha256');
		if (!$freigeben) {
			$this->protokoll->schreiben('datei_loeschantrag_abgelehnt', $akteur, $sha, ['antrag' => $antrag, 'datei' => $a['datei']]);
			return 'ok';
		}
		if ($this->haltAktiv()) {
			return 'halt_aktiv';
		}
		// Erst der Eintrag, dann Zeile und Datei: Bricht es dazwischen ab, bleibt höchstens eine Datei zu viel liegen,
		// nie eine fehlende Zeile ohne Eintrag (das wäre eine Abweichung).
		$this->protokoll->schreiben('datei_geloescht', $akteur, $sha, [
			'antrag' => $antrag, 'datei' => $a['datei'], 'archiviert_seq' => Zeile::int($z, 'seq'), 'beantragt_von' => $a['von'],
			'vor_fristende' => $a['vor_fristende'], 'groesse' => Zeile::int($z, 'groesse'), 'art' => Zeile::str($z, 'art'),
		]);
		$qb = $this->db->getQueryBuilder();
		$qb->delete('ma_datei')->where($qb->expr()->eq('id', $qb->createNamedParameter($a['datei'], IQueryBuilder::PARAM_INT)))->executeStatement();
		try {
			$this->speicher->loeschen(Zeile::str($z, 'speicher_schluessel'));
		} catch (\Throwable) {
			// Datei bleibt im Speicher liegen; ohne Zeile ist sie nicht mehr erreichbar
		}
		return 'ok';
	}

	/**
	 * Prüfsumme → höchste seq eines echten Eintrags „datei_geloescht“ (für den Abgleich).
	 *
	 * @return array<string, int>
	 */
	public function geloeschtBis(): array {
		$aus = [];
		foreach ($this->protokoll->echteNachArten(['datei_geloescht']) as $e) {
			$voll = $this->dateien->eintrag($e['seq']);
			$sha = $voll === null ? '' : (string)Zeile::strOderNull($voll, 'bezug');
			if ($sha !== '') {
				$aus[$sha] = max($aus[$sha] ?? 0, $e['seq']);
			}
		}
		return $aus;
	}

	/** Irgendein Aufbewahrungsstopp aktiv? Dann wird keine Datei gelöscht. */
	public function haltAktiv(): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->selectAlias($qb->func()->count('id'), 'n')->from('ma_halt')->where($qb->expr()->isNull('aufgehoben_am'));
		return Zeile::int(Zeile::eine($qb->executeQuery()) ?? [], 'n') > 0;
	}
}
