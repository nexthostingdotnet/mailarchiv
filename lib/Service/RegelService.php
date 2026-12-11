<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Service;

use OCA\MailArchiv\Db\Zeile;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IL10N;

/**
 * Aufbewahrungsklassen und Regeln. Anlegen und Ändern ist Plus („fristen“, Prüfung im Controller); vorhandene
 * Klassen und Regeln wirken weiter, auch wenn Plus endet (PLAN-0 3.8: laufende Fristen bleiben wirksam).
 */
class RegelService {
	public const FELDER = ['postfach', 'absender', 'absender_domain', 'empfaenger', 'betreff', 'ordner'];
	public const AKTIONEN = ['klasse', 'ausschliessen'];

	/** @var array<int, array{monate: int, beginn: string}>|null */
	private ?array $klassenCache = null;
	/** @var list<array{id: int, feld: string, wert: string, aktion: string, klasse_id: ?int}>|null */
	private ?array $regelCache = null;

	public function __construct(
		private IDBConnection $db,
		private IL10N $l,
		private ?Aufbewahrungssaetze $saetze = null,
	) {
	}

	/**
	 * Vorschlagsklassen werden mit englischem Namen gespeichert und in der Sprache der Nutzerin angezeigt,
	 * solange niemand sie umbenannt hat.
	 */
	private function anzeigeName(?string $system, string $name): string {
		$uebersetzt = match ($system) {
			'de_10' => $this->l->t('Books, annual financial statements, organisational documents (10 years)'),
			'de_8' => $this->l->t('Accounting vouchers, e.g. invoices (8 years)'),
			'de_6' => $this->l->t('Commercial and business letters (6 years)'),
			default => null,
		};
		foreach (Frist::VORSCHLAG_DE as $v) {
			if ($v['system'] === $system && $v['name'] === $name && $uebersetzt !== null) {
				return $uebersetzt;
			}
		}
		// Klassen aus gepflegten Sätzen (Plus, Inhaltspaket „aufbewahrung“)
		return $this->saetze?->anzeigeName($system, $name) ?? $name;
	}

	/** @return list<array{id: int, name: string, monate: int, beginn: string, system: ?string, aktiv: bool, mails: int}> */
	public function klassen(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('k.*')->selectAlias($qb->createFunction('(SELECT COUNT(*) FROM *PREFIX*ma_mail mm WHERE mm.klasse_id = k.id AND mm.geloescht_am IS NULL)'), 'mails')
			->from('ma_klasse', 'k')->orderBy('k.monate', 'DESC')->addOrderBy('k.id');
		$aus = [];
		foreach (Zeile::alle($qb->executeQuery()) as $z) {
			$aus[] = [
				'id' => Zeile::int($z, 'id'),
				'name' => $this->anzeigeName(Zeile::strOderNull($z, 'system'), Zeile::str($z, 'name')),
				'monate' => Zeile::int($z, 'monate'),
				'beginn' => Zeile::str($z, 'beginn'),
				'system' => Zeile::strOderNull($z, 'system'),
				'aktiv' => Zeile::int($z, 'aktiv') === 1,
				'mails' => Zeile::int($z, 'mails'),
			];
		}
		return $aus;
	}

	public function klasseSpeichern(?int $id, string $name, int $monate, string $beginn): int {
		$name = mb_substr(trim($name), 0, 128);
		if ($name === '' || $monate < 1 || $monate > 600 || !in_array($beginn, ['jahresende', 'maildatum'], true)) {
			throw new \InvalidArgumentException('klasse_ungueltig');
		}
		$qb = $this->db->getQueryBuilder();
		if ($id === null) {
			$qb->insert('ma_klasse')->values([
				'name' => $qb->createNamedParameter($name),
				'monate' => $qb->createNamedParameter($monate, IQueryBuilder::PARAM_INT),
				'beginn' => $qb->createNamedParameter($beginn),
				'aktiv' => $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT),
			])->executeStatement();
			$this->klassenCache = null;
			return $qb->getLastInsertId();
		}
		// Bestehende Klasse: Name ändern ja; Dauer nur verlängern (archivierte Mails dürfen nicht früher fällig werden)
		$alt = $this->klasse($id) ?? throw new \InvalidArgumentException('klasse_unbekannt');
		if ($monate < $alt['monate'] || $beginn !== $alt['beginn']) {
			throw new \InvalidArgumentException('klasse_nur_verlaengern');
		}
		$qb->update('ma_klasse')
			->set('name', $qb->createNamedParameter($name))
			->set('monate', $qb->createNamedParameter($monate, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->executeStatement();
		$this->klassenCache = null;
		return $id;
	}

	/** @return array{monate: int, beginn: string}|null */
	public function klasse(int $id): ?array {
		if ($this->klassenCache === null) {
			$this->klassenCache = [];
			$qb = $this->db->getQueryBuilder();
			$qb->select('id', 'monate', 'beginn')->from('ma_klasse');
			foreach (Zeile::alle($qb->executeQuery()) as $z) {
				$this->klassenCache[Zeile::int($z, 'id')] = ['monate' => Zeile::int($z, 'monate'), 'beginn' => Zeile::str($z, 'beginn')];
			}
		}
		return $this->klassenCache[$id] ?? null;
	}

	public function fristFuer(int $klasseId, int $datum): ?int {
		$k = $this->klasse($klasseId);
		return $k === null ? null : Frist::bis($datum, $k['monate'], $k['beginn']);
	}

	/**
	 * Vorschlagssätze (eingebaut Deutschland, mit Plus die gepflegten Sätze vom Lizenzserver).
	 *
	 * @return array{saetze: list<array{land: string, name: string, klassen: list<array{system: string, monate: int, beginn: string, grundlage: string, name: string, name_en: string}>}>, hinweis: ?string, quelle: string}
	 */
	public function vorschlagSaetze(): array {
		if ($this->saetze !== null) {
			return $this->saetze->liste();
		}
		return ['saetze' => [['land' => 'de', 'name' => $this->l->t('Germany'), 'klassen' => array_map(fn (array $v): array => [
			'system' => $v['system'], 'monate' => $v['monate'], 'beginn' => $v['beginn'], 'grundlage' => '§ 257 HGB, § 147 AO',
			'name' => $this->anzeigeName($v['system'], $v['name']), 'name_en' => $v['name'],
		], Frist::VORSCHLAG_DE)]], 'hinweis' => null, 'quelle' => 'app'];
	}

	/**
	 * Vorschlagssatz eines Landes anlegen (nur fehlende Klassen). Gespeichert wird der englische Name; angezeigt wird
	 * er in der Sprache der Nutzerin, solange niemand ihn ändert.
	 *
	 * @return int Zahl neu angelegter Klassen
	 * @throws \InvalidArgumentException satz_unbekannt
	 */
	public function vorschlagAnlegen(string $land = 'de'): int {
		$satz = null;
		foreach ($this->vorschlagSaetze()['saetze'] as $s) {
			if ($s['land'] === $land) {
				$satz = $s;
			}
		}
		if ($satz === null) {
			throw new \InvalidArgumentException('satz_unbekannt');
		}
		$neu = 0;
		$vorhanden = array_filter(array_map(fn (array $k): ?string => $k['system'], $this->klassen()));
		foreach ($satz['klassen'] as $v) {
			if (in_array($v['system'], $vorhanden, true)) {
				continue;
			}
			$qb = $this->db->getQueryBuilder();
			$qb->insert('ma_klasse')->values([
				'name' => $qb->createNamedParameter(mb_substr($v['name_en'], 0, 128)),
				'monate' => $qb->createNamedParameter($v['monate'], IQueryBuilder::PARAM_INT),
				'beginn' => $qb->createNamedParameter($v['beginn']),
				'system' => $qb->createNamedParameter($v['system']),
				'aktiv' => $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT),
			])->executeStatement();
			$neu++;
		}
		$this->klassenCache = null;
		return $neu;
	}

	/** @return list<array{id: int, feld: string, wert: string, aktion: string, klasse_id: ?int}> */
	public function regeln(): array {
		if ($this->regelCache === null) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('*')->from('ma_regel')->orderBy('rang')->addOrderBy('id');
			$this->regelCache = array_map(fn (array $z): array => [
				'id' => Zeile::int($z, 'id'),
				'feld' => Zeile::str($z, 'feld'),
				'wert' => Zeile::str($z, 'wert'),
				'aktion' => Zeile::str($z, 'aktion'),
				'klasse_id' => Zeile::intOderNull($z, 'klasse_id'),
			], Zeile::alle($qb->executeQuery()));
		}
		return $this->regelCache;
	}

	/** @param list<array<array-key, mixed>> $regeln */
	public function regelnSetzen(array $regeln): void {
		$sauber = [];
		foreach (array_slice($regeln, 0, 200) as $r) {
			$feld = is_string($r['feld'] ?? null) ? $r['feld'] : '';
			$aktion = is_string($r['aktion'] ?? null) ? $r['aktion'] : '';
			$wert = is_scalar($r['wert'] ?? null) ? mb_substr(trim((string)$r['wert']), 0, 255) : '';
			$klasse = isset($r['klasse_id']) && is_numeric($r['klasse_id']) ? (int)$r['klasse_id'] : null;
			if (!in_array($feld, self::FELDER, true) || !in_array($aktion, self::AKTIONEN, true) || $wert === '') {
				throw new \InvalidArgumentException('regel_ungueltig');
			}
			if ($aktion === 'klasse' && ($klasse === null || $this->klasse($klasse) === null)) {
				throw new \InvalidArgumentException('regel_klasse');
			}
			$sauber[] = [$feld, $wert, $aktion, $aktion === 'klasse' ? $klasse : null];
		}
		$this->db->beginTransaction();
		try {
			$this->db->getQueryBuilder()->delete('ma_regel')->executeStatement();
			foreach ($sauber as $rang => [$feld, $wert, $aktion, $klasse]) {
				$qb = $this->db->getQueryBuilder();
				$qb->insert('ma_regel')->values([
					'rang' => $qb->createNamedParameter($rang, IQueryBuilder::PARAM_INT),
					'feld' => $qb->createNamedParameter($feld),
					'wert' => $qb->createNamedParameter($wert),
					'aktion' => $qb->createNamedParameter($aktion),
					'klasse_id' => $qb->createNamedParameter($klasse, IQueryBuilder::PARAM_INT),
				])->executeStatement();
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		$this->regelCache = null;
	}

	/**
	 * Erste passende Regel entscheidet; sonst Klasse des Postfachs; sonst keine (bleibt unbefristet).
	 *
	 * @param array{id: int, adresse: ?string, art: string, klasse_id: ?int} $postfach
	 * @param array{absender: string, empfaenger: list<string>, betreff: string, ordner: string} $mail
	 * @return array{0: ?int, 1: bool, 2: ?int} Klasse, ausschließen, Regel
	 */
	public function einordnen(array $postfach, array $mail): array {
		foreach ($this->regeln() as $r) {
			if ($this->passt($r['feld'], strtolower($r['wert']), $postfach, $mail)) {
				if ($r['aktion'] === 'ausschliessen') {
					return [null, true, $r['id']];
				}
				return [$r['klasse_id'], false, $r['id']];
			}
		}
		$k = $postfach['klasse_id'];
		return [$k !== null && $this->klasse($k) !== null ? $k : null, false, null];
	}

	/**
	 * @param array{id: int, adresse: ?string, art: string, klasse_id: ?int} $postfach
	 * @param array{absender: string, empfaenger: list<string>, betreff: string, ordner: string} $mail
	 */
	private function passt(string $feld, string $wert, array $postfach, array $mail): bool {
		return match ($feld) {
			'postfach' => (string)$postfach['id'] === $wert || strtolower((string)$postfach['adresse']) === $wert,
			'absender' => strtolower($mail['absender']) === $wert,
			'absender_domain' => str_ends_with(strtolower($mail['absender']), '@' . ltrim($wert, '@')),
			'empfaenger' => in_array($wert, array_map('strtolower', $mail['empfaenger']), true),
			'betreff' => $wert !== '' && str_contains(mb_strtolower($mail['betreff']), $wert),
			'ordner' => $wert !== '' && str_contains(mb_strtolower($mail['ordner']), $wert),
			default => false,
		};
	}
}
