<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Service;

use OCA\MailArchiv\AppInfo\Application;
use OCA\MailArchiv\Db\Zeile;
use OCA\MailArchiv\Settings\AdminSettings;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Settings\IManager as SettingsManager;

/**
 * Die eine Stelle für Rechte:
 * - Archivverwalter: Nextcloud-Admins und Gruppen, denen die Einstellung „Mail-Archiv“ delegiert ist. Sie richten ein,
 *   sehen aber keine Inhalte fremder Postfächer.
 * - Nutzer: sehen Postfächer, die ihnen oder ihrer Gruppe zugewiesen sind, und Journal-Mails mit ihren Kennungen.
 * - Revisor: Gruppe aus der Einstellung, darf Einsicht beantragen (Freigabe durch eine zweite Person).
 * - Prüfer: kein Nextcloud-Konto, Umfang aus ma_pruefer (PrueferService).
 */
class ZugriffService {
	public function __construct(
		private IDBConnection $db,
		private IGroupManager $gruppen,
		private IUserManager $nutzer,
		private SettingsManager $einstellungen,
		private Konfig $konfig,
		private ITimeFactory $zeit,
	) {
	}

	public function istAdmin(string $uid): bool {
		return $uid !== '' && $this->gruppen->isAdmin($uid);
	}

	/**
	 * Lesezugriffe auf Postfächer und Journal-Kennungen vergeben nur echte Admins (G.10). Ein delegierter Verwalter
	 * könnte sonst über ein Zweitkonto, eine fremde Gruppe, der er später beitritt, oder eine Kennung auf eigene
	 * Adresse doch an fremde Mails kommen (Sicherheit-3, Rest von Nr. 8). Alle anderen Admins werden benachrichtigt.
	 *
	 * @throws Verboten
	 */
	public function zuweisenErlaubt(string $akteur): void {
		if (!$this->istAdmin($akteur)) {
			throw new Verboten('nur_admin');
		}
	}

	/**
	 * Vier-Augen-Regel für Freigaben (Einsicht, Löschantrag, Aufheben eines Legal Hold): zwei verschiedene Personen,
	 * mindestens eine davon echter Admin. Ein delegierter Verwalter kann sich so nicht mit einem Zweitkonto selbst freigeben.
	 *
	 * @throws Verboten
	 */
	public function zweitePerson(string $antragsteller, string $entscheider): void {
		if ($antragsteller === $entscheider) {
			throw new Verboten('selbst');
		}
		if (!$this->istAdmin($antragsteller) && !$this->istAdmin($entscheider)) {
			throw new Verboten('admin_noetig');
		}
	}

	/** Zuweisungen, Journal-Kennungen und Einsichten eines gelöschten Nutzers entfernen (neues Konto mit gleicher ID erbt nichts). */
	public function nutzerEntfernt(string $uid): int {
		$n = 0;
		$qb = $this->db->getQueryBuilder();
		$n += $qb->delete('ma_zugriff')->where($qb->expr()->eq('art', $qb->createNamedParameter('nutzer')))
			->andWhere($qb->expr()->eq('wer', $qb->createNamedParameter($uid)))->executeStatement();
		$qb = $this->db->getQueryBuilder();
		$n += $qb->delete('ma_kennung')->where($qb->expr()->eq('nutzer', $qb->createNamedParameter($uid)))->executeStatement();
		$qb = $this->db->getQueryBuilder();
		$n += $qb->update('ma_einsicht')->set('zustand', $qb->createNamedParameter('beendet'))
			->set('gueltig_bis', $qb->createNamedParameter($this->zeit->getTime(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('antragsteller', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->in('zustand', $qb->createNamedParameter(['beantragt', 'frei'], IQueryBuilder::PARAM_STR_ARRAY)))->executeStatement();
		return $n;
	}

	/** Zuweisungen einer gelöschten Gruppe entfernen (eine neue Gruppe mit gleicher ID erbt nichts). */
	public function gruppeEntfernt(string $gid): int {
		$qb = $this->db->getQueryBuilder();
		return $qb->delete('ma_zugriff')->where($qb->expr()->eq('art', $qb->createNamedParameter('gruppe')))
			->andWhere($qb->expr()->eq('wer', $qb->createNamedParameter($gid)))->executeStatement();
	}

	/**
	 * Nutzer-IDs mit direktem Zugriff auf ein Postfach (Betroffene, die über Änderungen informiert werden).
	 *
	 * @return list<string>
	 */
	public function nutzerMitZugriff(int $postfachId): array {
		$aus = [];
		foreach ($this->zugriffe($postfachId) as $z) {
			if ($z['art'] === 'nutzer') {
				$aus[] = $z['wer'];
			}
		}
		return $aus;
	}

	public function istVerwalter(string $uid): bool {
		if ($uid === '') {
			return false;
		}
		if ($this->gruppen->isAdmin($uid)) {
			return true;
		}
		$u = $this->nutzer->get($uid);
		if (!$u instanceof IUser) {
			return false;
		}
		foreach ($this->einstellungen->getAllowedAdminSettings(Application::APP_ID, $u) as $liste) {
			foreach ($liste as $s) {
				if ($s instanceof AdminSettings) {
					return true;
				}
			}
		}
		return false;
	}

	public function istRevisor(string $uid): bool {
		$g = $this->konfig->revisorGruppe();
		return $g !== '' && $uid !== '' && $this->gruppen->isInGroup($uid, $g);
	}

	/** @return list<int> */
	public function erlaubtePostfaecher(string $uid): array {
		if ($uid === '') {
			return [];
		}
		$u = $this->nutzer->get($uid);
		$gruppen = $u instanceof IUser ? $this->gruppen->getUserGroupIds($u) : [];
		$qb = $this->db->getQueryBuilder();
		$qb->selectDistinct('z.postfach_id')->from('ma_zugriff', 'z')
			->innerJoin('z', 'ma_postfach', 'p', $qb->expr()->eq('p.id', 'z.postfach_id'))
			->where($qb->expr()->andX(
				$qb->expr()->eq('z.art', $qb->createNamedParameter('nutzer')),
				$qb->expr()->eq('z.wer', $qb->createNamedParameter($uid)),
			));
		if ($gruppen !== []) {
			$qb->orWhere($qb->expr()->andX(
				$qb->expr()->eq('z.art', $qb->createNamedParameter('gruppe')),
				$qb->expr()->in('z.wer', $qb->createNamedParameter($gruppen, IQueryBuilder::PARAM_STR_ARRAY)),
			));
		}
		$aus = [];
		foreach (Zeile::alle($qb->executeQuery()) as $z) {
			$aus[] = Zeile::int($z, 'postfach_id');
		}
		sort($aus);
		return array_values(array_unique($aus));
	}

	/** @return list<string> */
	public function kennungen(string $uid): array {
		if ($uid === '') {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('adresse')->from('ma_kennung')->where($qb->expr()->eq('nutzer', $qb->createNamedParameter($uid)));
		return array_map(fn (array $z): string => Zeile::str($z, 'adresse'), Zeile::alle($qb->executeQuery()));
	}

	public function nutzerUmfang(string $uid): Umfang {
		return new Umfang($uid, $this->erlaubtePostfaecher($uid), $this->kennungen($uid));
	}

	/**
	 * Freigegebene, laufende Einsicht des Revisors als Umfang (null, wenn es sie nicht gibt oder sie abgelaufen ist).
	 */
	public function einsichtUmfang(string $uid, int $einsichtId): ?Umfang {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ma_einsicht')
			->where($qb->expr()->eq('id', $qb->createNamedParameter($einsichtId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('antragsteller', $qb->createNamedParameter($uid)))
			->andWhere($qb->expr()->eq('zustand', $qb->createNamedParameter('frei')));
		$z = Zeile::eine($qb->executeQuery());
		// Wer die Revisionsgruppe verlassen hat, verliert auch eine laufende Einsicht
		if ($z === null || Zeile::int($z, 'gueltig_bis') < $this->zeit->getTime() || !$this->istRevisor($uid)) {
			return null;
		}
		$f = Zeile::json($z, 'filter');
		return new Umfang(
			$uid,
			self::intListe($f['postfaecher'] ?? null),
			[],
			isset($f['von']) && is_int($f['von']) ? $f['von'] : null,
			isset($f['bis']) && is_int($f['bis']) ? $f['bis'] : null,
			self::strListe($f['adressen'] ?? null),
			null,
			null,
			[],
			null,
			$einsichtId,
		);
	}

	/** @return list<int>|null */
	public static function intListe(mixed $w): ?array {
		if (!is_array($w) || $w === []) {
			return null;
		}
		$aus = [];
		foreach ($w as $v) {
			if (is_numeric($v)) {
				$aus[] = (int)$v;
			}
		}
		return $aus;
	}

	/** @return list<string> */
	public static function strListe(mixed $w): array {
		if (!is_array($w)) {
			return [];
		}
		$aus = [];
		foreach ($w as $v) {
			if (is_string($v) && trim($v) !== '') {
				$aus[] = strtolower(trim($v));
			}
		}
		return $aus;
	}

	/**
	 * Postfächer mit Zugriffen (für die Verwaltung).
	 *
	 * @return list<array{art: string, wer: string}>
	 */
	public function zugriffe(int $postfachId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('art', 'wer')->from('ma_zugriff')->where($qb->expr()->eq('postfach_id', $qb->createNamedParameter($postfachId, IQueryBuilder::PARAM_INT)))->orderBy('art')->addOrderBy('wer');
		return array_map(fn (array $z): array => ['art' => Zeile::str($z, 'art'), 'wer' => Zeile::str($z, 'wer')], Zeile::alle($qb->executeQuery()));
	}

	/** @param list<array{art: string, wer: string}> $liste */
	public function zugriffeSetzen(int $postfachId, array $liste): void {
		$this->db->beginTransaction();
		try {
			$qb = $this->db->getQueryBuilder();
			$qb->delete('ma_zugriff')->where($qb->expr()->eq('postfach_id', $qb->createNamedParameter($postfachId, IQueryBuilder::PARAM_INT)))->executeStatement();
			foreach ($liste as $z) {
				$qb = $this->db->getQueryBuilder();
				$qb->insert('ma_zugriff')->values([
					'postfach_id' => $qb->createNamedParameter($postfachId, IQueryBuilder::PARAM_INT),
					'art' => $qb->createNamedParameter($z['art']),
					'wer' => $qb->createNamedParameter($z['wer']),
				])->executeStatement();
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	public function nutzerGibtEs(string $uid): bool {
		return $this->nutzer->userExists($uid);
	}

	public function gruppeGibtEs(string $gid): bool {
		return $this->gruppen->groupExists($gid);
	}

	/**
	 * Empfänger für Betriebsmeldungen: aktive Mitglieder der Gruppe „admin“ (delegierte Gruppen kennt die öffentliche
	 * Nextcloud-Schnittstelle nicht; sie sehen die Warnungen auf der Verwaltungsseite).
	 *
	 * @return list<string>
	 */
	public function verwalter(): array {
		$aus = [];
		$admin = $this->gruppen->get('admin');
		if ($admin !== null) {
			foreach ($admin->getUsers() as $u) {
				if ($u->isEnabled()) {
					$aus[] = $u->getUID();
				}
			}
		}
		return array_values(array_unique($aus));
	}
}
