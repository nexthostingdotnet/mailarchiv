<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Service;

use OCA\MailArchiv\Anker\AnkerService;
use OCA\MailArchiv\Anker\Beleg;
use OCA\MailArchiv\Db\Zeile;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\Mail\IMailer;
use Psr\Log\LoggerInterface;

/**
 * Tagessiegel: Kopf der Protokollkette, Zahl der Mails, Summe der Bytes. Der Kopf geht per Mail an eingestellte
 * Empfänger (auch gratis) und mit Plus „anker“ an den Anker-Dienst. Erst dieser Abfluss nach außen macht ein
 * nachträgliches Umschreiben der Kette samt Datenbank erkennbar.
 */
class SiegelService {
	public function __construct(
		private IDBConnection $db,
		private ProtokollService $protokoll,
		private AnkerService $anker,
		private Konfig $konfig,
		private IMailer $mailer,
		private IL10N $l,
		private ITimeFactory $zeit,
		private LoggerInterface $log,
		private Hochwasser $hochwasser,
	) {
	}

	/**
	 * Siegel für heute (UTC-Tag), wenn es noch keines gibt.
	 *
	 * @return array<string, mixed>|null
	 */
	public function siegeln(bool $erzwingen = false): ?array {
		$tag = gmdate('Y-m-d', $this->zeit->getTime());
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from('ma_siegel')->where($qb->expr()->eq('tag', $qb->createNamedParameter($tag)));
		if (Zeile::eine($qb->executeQuery()) !== null) {
			if (!$erzwingen) {
				return null;
			}
			$d = $this->db->getQueryBuilder();
			$d->delete('ma_siegel')->where($d->expr()->eq('tag', $d->createNamedParameter($tag)))->executeStatement();
		}
		[$seq, $kopf] = $this->protokoll->kopf();
		$s = $this->db->getQueryBuilder();
		$s->select($s->func()->count('id', 'mails'))->selectAlias($s->func()->sum('groesse'), 'bytes')->from('ma_mail')->where($s->expr()->isNull('geloescht_am'));
		$z = Zeile::eine($s->executeQuery()) ?? [];
		$mails = Zeile::int($z, 'mails');
		$bytes = Zeile::int($z, 'bytes');
		$beleg = $this->anker->verankern($tag, $seq, $kopf);
		$empfaenger = $this->konfig->siegelEmpfaenger();
		$gemailt = $this->mailen($empfaenger, $tag, $seq, $kopf, $mails, $bytes);
		$qb = $this->db->getQueryBuilder();
		$qb->insert('ma_siegel')->values([
			'tag' => $qb->createNamedParameter($tag),
			'seq_bis' => $qb->createNamedParameter($seq, IQueryBuilder::PARAM_INT),
			'kopf_hash' => $qb->createNamedParameter($kopf),
			'mails' => $qb->createNamedParameter($mails, IQueryBuilder::PARAM_INT),
			'bytes' => $qb->createNamedParameter($bytes, IQueryBuilder::PARAM_INT),
			'anker_art' => $qb->createNamedParameter($beleg === null ? null : 'nexthosting'),
			'anker_beleg' => $qb->createNamedParameter($beleg),
			'gemailt_an' => $qb->createNamedParameter($gemailt, IQueryBuilder::PARAM_INT),
		])->executeStatement();
		$this->protokoll->schreiben('siegel', 'system', null, ['tag' => $tag, 'seq_bis' => $seq, 'kopf_hash' => $kopf, 'mails' => $mails, 'bytes' => $bytes, 'anker' => $beleg !== null, 'gemailt' => $gemailt]);
		return ['tag' => $tag, 'seq_bis' => $seq, 'kopf_hash' => $kopf, 'mails' => $mails, 'anker' => $beleg !== null, 'gemailt' => $gemailt];
	}

	/** @param list<string> $empfaenger */
	private function mailen(array $empfaenger, string $tag, int $seq, string $kopf, int $mails, int $bytes): int {
		if ($empfaenger === []) {
			return 0;
		}
		try {
			$m = $this->mailer->createMessage();
			$m->setTo($empfaenger);
			$m->setSubject($this->l->t('Mail archive: daily seal %s', [$tag]));
			$m->setPlainBody(implode("\n", [
				$this->l->t('Daily seal of the mail archive. Keep this message outside the IT system that runs the archive.'),
				'',
				$this->l->t('Day (UTC): %s', [$tag]),
				$this->l->t('Last log entry: %s', [(string)$seq]),
				$this->l->t('Chain head (SHA-256): %s', [$kopf]),
				$this->l->t('Archived mails: %s', [(string)$mails]),
				$this->l->t('Bytes: %s', [(string)$bytes]),
				'',
				$this->l->t('If the archive log is ever changed afterwards, the chain head will no longer match this value.'),
			]));
			$this->mailer->send($m);
			return count($empfaenger);
		} catch (\Throwable $e) {
			$this->log->warning('mailarchiv: Siegel-Mail fehlgeschlagen', ['app' => 'mailarchiv', 'klasse' => get_class($e)]);
			return 0;
		}
	}

	/** @return list<array<string, mixed>> */
	public function liste(int $limit = 60): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from('ma_siegel')->orderBy('tag', 'DESC')->setMaxResults($limit);
		return array_map(fn (array $z): array => [
			'tag' => Zeile::str($z, 'tag'),
			'seq_bis' => Zeile::int($z, 'seq_bis'),
			'kopf_hash' => Zeile::str($z, 'kopf_hash'),
			'mails' => Zeile::int($z, 'mails'),
			'bytes' => Zeile::int($z, 'bytes'),
			'anker' => Zeile::strOderNull($z, 'anker_art'),
			'gemailt_an' => Zeile::int($z, 'gemailt_an'),
		], Zeile::alle($qb->executeQuery()));
	}

	/**
	 * Siegel gegen die Kette prüfen: Hash an Position seq_bis muss dem gesiegelten Kopf entsprechen, und jede Siegel-Zeile
	 * muss zu ihrem signierten Protokolleintrag passen (wer Beleg und Anker-Art einer Zeile entfernt, fällt so auf).
	 * Dazu das Hochwasser außerhalb der Datenbank: eine gekürzte oder ganz gelöschte Kette meldet nicht mehr „in Ordnung“
	 * (Sicherheit-4, Rest von 18).
	 *
	 * @return list<string> abweichende Tage, dazu ggf. kette_gekuerzt, kette_umgeschrieben, hochwasser_fehlt, hochwasser_ungueltig
	 */
	public function siegelPruefen(): array {
		$abw = [];
		$schluessel = $this->anker->schluessel();
		// Neuester signierter Siegel-Eintrag je Tag
		$eintraege = [];
		foreach ($this->protokoll->letzteEchte('siegel', 4000) as $e) {
			$tag = $e['daten']['tag'] ?? null;
			if (is_string($tag) && !isset($eintraege[$tag])) {
				$eintraege[$tag] = $e['daten'];
			}
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('tag', 'seq_bis', 'kopf_hash', 'anker_art', 'anker_beleg')->from('ma_siegel')->orderBy('tag', 'DESC')->setMaxResults(4000);
		foreach (Zeile::alle($qb->executeQuery()) as $s) {
			$seq = Zeile::int($s, 'seq_bis');
			if ($seq === 0) {
				continue;
			}
			$qb = $this->db->getQueryBuilder();
			$qb->select('hash')->from('ma_protokoll')->where($qb->expr()->eq('seq', $qb->createNamedParameter($seq, IQueryBuilder::PARAM_INT)));
			$z = Zeile::eine($qb->executeQuery());
			$ok = $z !== null && hash_equals(Zeile::str($s, 'kopf_hash'), Zeile::str($z, 'hash'));
			if ($ok && !self::belegPasst(Zeile::strOderNull($s, 'anker_art'), Zeile::strOderNull($s, 'anker_beleg'), Zeile::str($s, 'tag'), $seq, Zeile::str($z, 'hash'), $schluessel)) {
				$ok = false;
			}
			$e = $eintraege[Zeile::str($s, 'tag')] ?? null;
			unset($eintraege[Zeile::str($s, 'tag')]);
			if ($ok && $e !== null && (($e['seq_bis'] ?? null) !== $seq || ($e['kopf_hash'] ?? null) !== Zeile::str($s, 'kopf_hash')
				|| (($e['anker'] ?? false) === true && Zeile::strOderNull($s, 'anker_beleg') === null))) {
				$ok = false;
			}
			if (!$ok) {
				$abw[] = Zeile::str($s, 'tag');
			}
		}
		// Signierte Siegel ohne Zeile: Zeile gelöscht
		foreach ($eintraege as $tag => $e) {
			if (($e['seq_bis'] ?? 0) !== 0) {
				$abw[] = $tag;
			}
		}
		return array_merge($abw, $this->hochwasser->pruefen());
	}

	/** Hochwasser auf den jetzigen Kopf setzen (occ, nach Klärung einer Abweichung) */
	public function hochwasserNeu(string $akteur): void {
		$seq = $this->hochwasser->neu();
		$this->protokoll->schreiben('hochwasser_neu', $akteur, null, ['seq' => $seq]);
	}

	/**
	 * Zeitanker-Beleg gegen die Kette prüfen: Die extern signierten Werte (Tag, seq, Kopf-Hash) müssen zum heutigen
	 * Stand der Kette passen. So fällt auch eine komplett neu gerechnete Kette samt neu geschriebener Siegel-Zeile auf.
	 * Ein Beleg zu einem (noch) unbekannten Schlüssel lässt sich nicht prüfen und zählt nicht als Abweichung.
	 *
	 * @param array<string, string> $schluessel
	 */
	public static function belegPasst(?string $ankerArt, ?string $beleg, string $tag, int $seq, string $kettenHash, array $schluessel): bool {
		if ($beleg === null || $beleg === '') {
			// Als verankert markiert, aber der Beleg fehlt: entfernt
			return $ankerArt === null;
		}
		$u = json_decode($beleg, true);
		if (!is_array($u) || !is_string($u['kid'] ?? null)) {
			return false;
		}
		if (!isset($schluessel[$u['kid']])) {
			return true;
		}
		$d = Beleg::pruefen($u, $schluessel);
		return $d !== null && ($d['tag'] ?? null) === $tag && ($d['seq'] ?? null) === $seq && is_string($d['kopf_hash'] ?? null)
			&& hash_equals($d['kopf_hash'], $kettenHash);
	}
}
