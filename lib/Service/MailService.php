<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Service;

use OCA\MailArchiv\Db\Zeile;
use OCA\MailArchiv\Mime\HtmlReiniger;
use OCA\MailArchiv\Mime\MailInhalt;
use OCA\MailArchiv\Mime\MimeLeser;
use OCA\MailArchiv\Speicher\SpeicherVerwaltung;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Lesen einzelner Mails – immer erst nach SucheService::darfMail() mit dem Umfang des Aufrufers.
 * Zugriffe über Einsicht (Revisor) und Prüferzugang werden je Mail protokolliert.
 */
class MailService {
	public function __construct(
		private IDBConnection $db,
		private SucheService $suche,
		private SpeicherVerwaltung $speicher,
		private ProtokollService $protokoll,
	) {
	}

	/** @return array<string, mixed>|null */
	private function zeile(int $id): ?array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ma_mail')->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNull('geloescht_am'));
		return Zeile::eine($qb->executeQuery());
	}

	/** @return array{0: array<string, mixed>, 1: MailInhalt}|null */
	private function laden(Umfang $u, int $id, string $zweck): ?array {
		if (!$this->suche->darfMail($u, $id)) {
			return null;
		}
		$m = $this->zeile($id);
		if ($m === null) {
			return null;
		}
		if ($u->einsichtId !== null || $u->prueferId !== null) {
			$this->protokoll->schreiben($u->prueferId !== null ? 'pruefer_zugriff' : 'einsicht_zugriff', $u->akteur(), Zeile::str($m, 'sha256'),
				['zweck' => $zweck] + ($u->einsichtId !== null ? ['einsicht' => $u->einsichtId] : []));
		}
		$s = $this->speicher->fuer(Zeile::str($m, 'speicher'))->lesen(Zeile::str($m, 'speicher_schluessel'));
		try {
			$journal = Zeile::int($m, 'journal') === 1;
			if (Zeile::int($m, 'groesse') > MimeLeser::MAX_BYTES) {
				$inhalt = MailInhalt::aus(MimeLeser::nurKopf((string)fread($s, 262144)), $journal);
			} else {
				$inhalt = MailInhalt::aus(MimeLeser::lesen((string)stream_get_contents($s)), $journal);
			}
		} finally {
			fclose($s);
		}
		return [$m, $inhalt];
	}

	/** @return array<string, mixed>|null */
	public function ansicht(Umfang $u, int $id): ?array {
		$r = $this->laden($u, $id, 'ansicht');
		if ($r === null) {
			return null;
		}
		[$m, $i] = $r;
		$html = null;
		$blockiert = 0;
		if ($i->html !== null) {
			$erg = HtmlReiniger::reinigen($i->html, function (string $cid) use ($i): ?string {
				$t = $i->cid[$cid] ?? null;
				if ($t === null || preg_match('#^image/(png|gif|jpe?g|webp|bmp)$#', $t->typ) !== 1) {
					return null;
				}
				$daten = $t->inhalt();
				return strlen($daten) > 5 * 1024 * 1024 ? null : 'data:' . $t->typ . ';base64,' . base64_encode($daten);
			});
			$html = $erg['html'];
			$blockiert = $erg['blockiert'];
		}
		$kopfzeilen = [];
		foreach ($i->wurzel->kopf as $name => $werte) {
			foreach ($werte as $w) {
				$kopfzeilen[] = ['name' => $name, 'wert' => mb_substr(\OCA\MailArchiv\Mime\Zeichensatz::kopf($w), 0, 2000)];
				if (count($kopfzeilen) >= 300) {
					break 2;
				}
			}
		}
		return [
			'id' => $id,
			'sha256' => Zeile::str($m, 'sha256'),
			'groesse' => Zeile::int($m, 'groesse'),
			'betreff' => $i->betreff,
			'message_id' => $i->messageId,
			'datum' => $i->datum ?? Zeile::int($m, 'datum'),
			'von' => $i->von,
			'an' => $i->an,
			'cc' => $i->cc,
			'bcc' => $i->bcc,
			'umschlag' => $i->umschlag,
			'text' => mb_substr($i->text, 0, 1024 * 1024),
			'html' => $html,
			'blockiert' => $blockiert,
			'anhaenge' => array_map(fn (array $a): array => ['nr' => $a['nr'], 'name' => $a['name'], 'typ' => $a['typ'], 'groesse' => $a['groesse']], $i->anhaenge),
			'kopfzeilen' => $kopfzeilen,
			'archiviert_am' => Zeile::int($m, 'archiviert_am'),
			'frist_bis' => Zeile::intOderNull($m, 'frist_bis'),
			'klasse_id' => Zeile::intOderNull($m, 'klasse_id'),
			'halt' => Zeile::int($m, 'halt') > 0,
			'journal' => $i->journal,
			// aus einer Datei eingespielt: Absender und Datum sind nicht vom Mailserver bestätigt (Anzeige-Hinweis)
			'importiert' => Zeile::strOderNull($m, 'quelle') === 'import',
			'zu_gross' => Zeile::int($m, 'groesse') > MimeLeser::MAX_BYTES,
			// nur Postfächer nennen, die der Aufrufer selbst sehen darf
			'postfaecher' => array_values(array_filter($this->postfaecherDerMail($id), fn (array $p): bool => $u->postfaecher === null || in_array($p['id'], $u->postfaecher, true))),
		];
	}

	/** @return array{name: string, typ: string, inhalt: string}|null */
	public function anhang(Umfang $u, int $id, int $nr): ?array {
		$r = $this->laden($u, $id, 'anhang');
		if ($r === null) {
			return null;
		}
		foreach ($r[1]->anhaenge as $a) {
			if ($a['nr'] === $nr) {
				return ['name' => $a['name'], 'typ' => $a['typ'], 'inhalt' => $a['teil']->inhalt()];
			}
		}
		return null;
	}

	/** @return array{name: string, strom: resource, groesse: int}|null */
	public function original(Umfang $u, int $id): ?array {
		if (!$this->suche->darfMail($u, $id)) {
			return null;
		}
		$m = $this->zeile($id);
		if ($m === null) {
			return null;
		}
		if ($u->einsichtId !== null || $u->prueferId !== null) {
			$this->protokoll->schreiben($u->prueferId !== null ? 'pruefer_zugriff' : 'einsicht_zugriff', $u->akteur(), Zeile::str($m, 'sha256'), ['zweck' => 'original']);
		}
		$strom = $this->speicher->fuer(Zeile::str($m, 'speicher'))->lesen(Zeile::str($m, 'speicher_schluessel'));
		return ['name' => 'mail-' . $id . '-' . substr(Zeile::str($m, 'sha256'), 0, 12) . '.eml', 'strom' => $strom, 'groesse' => Zeile::int($m, 'groesse')];
	}

	/**
	 * Prüfsumme jetzt neu rechnen.
	 *
	 * @return array{ok: bool, sha256: string, ist: string}|null
	 */
	public function pruefsummePruefen(Umfang $u, int $id, string $akteur): ?array {
		if (!$this->suche->darfMail($u, $id)) {
			return null;
		}
		$m = $this->zeile($id);
		if ($m === null) {
			return null;
		}
		$soll = Zeile::str($m, 'sha256');
		try {
			$s = $this->speicher->fuer(Zeile::str($m, 'speicher'))->lesen(Zeile::str($m, 'speicher_schluessel'));
			$ctx = hash_init('sha256');
			hash_update_stream($ctx, $s);
			fclose($s);
			$ist = hash_final($ctx);
		} catch (\Throwable) {
			$ist = '';
		}
		$ok = $ist !== '' && hash_equals($soll, $ist);
		if (!$ok) {
			$this->protokoll->schreiben('pruefung_abweichung', $akteur, $soll, ['mail' => $id, 'fehlt' => $ist === '']);
		}
		return ['ok' => $ok, 'sha256' => $soll, 'ist' => $ist];
	}

	/** @return list<array{id: int, name: string}> */
	private function postfaecherDerMail(int $id): array {
		$qb = $this->db->getQueryBuilder();
		$qb->selectDistinct('p.id')->addSelect('p.name')->from('ma_vorkommen', 'v')
			->innerJoin('v', 'ma_postfach', 'p', $qb->expr()->eq('p.id', 'v.postfach_id'))
			->where($qb->expr()->eq('v.mail_id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		return array_map(fn (array $z): array => ['id' => Zeile::int($z, 'id'), 'name' => Zeile::str($z, 'name')], Zeile::alle($qb->executeQuery()));
	}
}
