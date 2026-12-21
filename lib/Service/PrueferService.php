<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Service;

use OCA\MailArchiv\Db\Zeile;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Security\IHasher;
use OCP\Security\ISecureRandom;

/**
 * Prüferzugang (Betriebsprüfung, Z1/Z2 lesend): eigener Link mit Zufallstoken plus Passwort, kein Nextcloud-Konto.
 * Höchstens 90 Tage, Umfang per Filter (Postfächer, Adressen, Zeitraum) und einzelne Ausnahmen, nur lesen, Export nur wenn
 * erlaubt. Nach 10 falschen Passwörtern gesperrt. Jeder Zugriff wird protokolliert.
 * Anlegen braucht Plus „pruefer“; bestehende Zugänge laufen bis zu ihrem Ende weiter (PLAN-0 3.8: nur Neues gesperrt).
 */
class PrueferService {
	public const MAX_TAGE = 90;
	public const MAX_FEHLVERSUCHE = 10;

	public function __construct(
		private IDBConnection $db,
		private IHasher $hasher,
		private ISecureRandom $zufall,
		private ProtokollService $protokoll,
		private ITimeFactory $zeit,
	) {
	}

	/**
	 * @param array<array-key, mixed> $filter postfaecher, adressen, von, bis, dateien
	 * @return array{id: int, token: string, passwort: string}
	 */
	public function anlegen(string $name, int $tage, array $filter, bool $darfExport, string $akteur): array {
		$name = mb_substr(trim($name), 0, 128);
		if ($name === '' || $tage < 1 || $tage > self::MAX_TAGE) {
			throw new \InvalidArgumentException('eingabe');
		}
		$token = $this->zufall->generate(40, ISecureRandom::CHAR_ALPHANUMERIC);
		$passwort = $this->zufall->generate(20, ISecureRandom::CHAR_HUMAN_READABLE);
		$jetzt = $this->zeit->getTime();
		$sauber = HaltService::filterSauber($filter);
		// Eine Einschränkung, die hier nicht wirkt, nie still weglassen: der Zugang sähe sonst mehr, als bestellt ist. Bis
		// 0.8.2 fielen die Adressen weg, und ein auf eine Adresse begrenzter Zugang sah alle Mails (Prüfung 21.12.2026).
		if (isset($sauber['suche']) || (!empty($filter['adressen']) && !isset($sauber['adressen']))) {
			throw new \InvalidArgumentException('eingabe');
		}
		// Dateiarchiv: nur auf ausdrücklichen Wunsch, Zeitraum gilt dann für den Archivierungszeitpunkt
		if (($filter['dateien'] ?? false) === true) {
			$sauber['dateien'] = true;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->insert('ma_pruefer')->values([
			'name' => $qb->createNamedParameter($name),
			'token_hash' => $qb->createNamedParameter(hash('sha256', $token)),
			'passwort_hash' => $qb->createNamedParameter($this->hasher->hash($passwort)),
			'gueltig_von' => $qb->createNamedParameter($jetzt, IQueryBuilder::PARAM_INT),
			'gueltig_bis' => $qb->createNamedParameter($jetzt + $tage * 86400, IQueryBuilder::PARAM_INT),
			'filter' => $qb->createNamedParameter(json_encode($sauber)),
			'darf_export' => $qb->createNamedParameter($darfExport ? 1 : 0, IQueryBuilder::PARAM_INT),
			'angelegt_von' => $qb->createNamedParameter($akteur),
		])->executeStatement();
		$id = $qb->getLastInsertId();
		$this->protokoll->schreiben('pruefer_angelegt', $akteur, null, ['pruefer' => $id, 'tage' => $tage, 'export' => $darfExport, 'filter' => $sauber]);
		return ['id' => $id, 'token' => $token, 'passwort' => $passwort];
	}

	/** @return list<array<string, mixed>> */
	public function liste(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ma_pruefer')->orderBy('id', 'DESC');
		$jetzt = $this->zeit->getTime();
		return array_map(fn (array $z): array => [
			'id' => Zeile::int($z, 'id'),
			'name' => Zeile::str($z, 'name'),
			'gueltig_von' => Zeile::int($z, 'gueltig_von'),
			'gueltig_bis' => Zeile::int($z, 'gueltig_bis'),
			'filter' => Zeile::json($z, 'filter'),
			'darf_export' => Zeile::int($z, 'darf_export') === 1,
			'gesperrt' => Zeile::int($z, 'gesperrt') === 1,
			'aktiv' => Zeile::int($z, 'gesperrt') === 0 && Zeile::int($z, 'gueltig_bis') > $jetzt,
			'fehlversuche' => Zeile::int($z, 'fehlversuche'),
			'letzter_zugriff' => Zeile::intOderNull($z, 'letzter_zugriff'),
			'angelegt_von' => Zeile::str($z, 'angelegt_von'),
			'ausnahmen' => count($this->ausnahmen(Zeile::int($z, 'id'))),
		], Zeile::alle($qb->executeQuery()));
	}

	public function sperren(int $id, string $akteur): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update('ma_pruefer')->set('gesperrt', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
		$this->protokoll->schreiben('pruefer_gesperrt', $akteur, null, ['pruefer' => $id]);
	}

	/** @param list<int> $mails */
	public function ausnahmenSetzen(int $id, array $mails, string $akteur): void {
		$d = $this->db->getQueryBuilder();
		$d->delete('ma_pruefer_aus')->where($d->expr()->eq('pruefer_id', $d->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
		foreach (array_slice(array_values(array_unique($mails)), 0, 10000) as $m) {
			$this->db->insertIgnoreConflict('ma_pruefer_aus', ['pruefer_id' => $id, 'mail_id' => $m]);
		}
		$this->protokoll->schreiben('pruefer_ausnahmen', $akteur, null, ['pruefer' => $id, 'anzahl' => count($mails)]);
	}

	/** @return list<int> */
	public function ausnahmen(int $id): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('mail_id')->from('ma_pruefer_aus')->where($qb->expr()->eq('pruefer_id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		return array_map(fn (array $z): int => Zeile::int($z, 'mail_id'), Zeile::alle($qb->executeQuery()));
	}

	/**
	 * Gültiger (nicht gesperrter, nicht abgelaufener) Zugang zum Token.
	 *
	 * @return array<string, mixed>|null
	 */
	public function zuToken(string $token): ?array {
		if (preg_match('/^[A-Za-z0-9]{40}$/', $token) !== 1) {
			return null;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ma_pruefer')->where($qb->expr()->eq('token_hash', $qb->createNamedParameter(hash('sha256', $token))));
		$z = Zeile::eine($qb->executeQuery());
		if ($z === null || Zeile::int($z, 'gesperrt') === 1 || Zeile::int($z, 'gueltig_bis') <= $this->zeit->getTime()) {
			return null;
		}
		return $z;
	}

	/** @return int|string ID bei Erfolg, sonst Fehlercode */
	public function anmelden(string $token, #[\SensitiveParameter] string $passwort): int|string {
		$z = $this->zuToken($token);
		if ($z === null) {
			return 'ungueltig';
		}
		$id = Zeile::int($z, 'id');
		if (!$this->hasher->verify($passwort, Zeile::str($z, 'passwort_hash'))) {
			$fehl = Zeile::int($z, 'fehlversuche') + 1;
			$qb = $this->db->getQueryBuilder();
			$qb->update('ma_pruefer')->set('fehlversuche', $qb->createNamedParameter($fehl, IQueryBuilder::PARAM_INT));
			if ($fehl >= self::MAX_FEHLVERSUCHE) {
				$qb->set('gesperrt', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT));
			}
			$qb->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
			$this->protokoll->schreiben('pruefer_fehlversuch', 'pruefer:' . $id, null, ['pruefer' => $id, 'zahl' => $fehl, 'gesperrt' => $fehl >= self::MAX_FEHLVERSUCHE]);
			return 'passwort';
		}
		$qb = $this->db->getQueryBuilder();
		$qb->update('ma_pruefer')->set('fehlversuche', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT))
			->set('letzter_zugriff', $qb->createNamedParameter($this->zeit->getTime(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
		$this->protokoll->schreiben('pruefer_anmeldung', 'pruefer:' . $id, null, ['pruefer' => $id]);
		return $id;
	}

	/** @param array<string, mixed> $z Zeile aus zuToken() */
	public function umfang(array $z): Umfang {
		$f = Zeile::json($z, 'filter');
		$id = Zeile::int($z, 'id');
		return new Umfang(
			'pruefer:' . $id,
			ZugriffService::intListe($f['postfaecher'] ?? null),
			[],
			isset($f['von']) && is_int($f['von']) ? $f['von'] : null,
			isset($f['bis']) && is_int($f['bis']) ? $f['bis'] : null,
			ZugriffService::strListe($f['adressen'] ?? null),
			null,
			null,
			$this->ausnahmen($id),
			$id,
		);
	}

	/**
	 * Umfang im Dateiarchiv: null = keine Dateien freigegeben, sonst Zeitraum (Archivierungszeitpunkt) für DateiService.
	 *
	 * @param array<string, mixed> $z
	 * @return array<string, int>|null
	 */
	public function dateiUmfang(array $z): ?array {
		$f = Zeile::json($z, 'filter');
		if (($f['dateien'] ?? false) !== true) {
			return null;
		}
		$u = [];
		if (isset($f['von']) && is_int($f['von'])) {
			$u['ab_ts'] = $f['von'];
		}
		if (isset($f['bis']) && is_int($f['bis'])) {
			$u['bis_ts'] = $f['bis'];
		}
		return $u;
	}
}
