<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Service;

use OCA\MailArchiv\Anker\AnkerService;
use OCA\MailArchiv\Db\Zeile;
use OCA\MailArchiv\Zeitstempel\ZeitstempelService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\Mail\IMailer;
use Psr\Log\LoggerInterface;

/**
 * Tagessiegel: Kopf der Protokollkette, Zahl der Mails, Summe der Bytes. Der Kopf geht per Mail an eingestellte
 * Empfänger (auch gratis), mit Plus „anker“ an den Anker-Dienst und mit Plus „zeitstempel“ als RFC-3161-Stempel an
 * eine Zeitstempelstelle (nur der Hash). Erst dieser Abfluss nach außen macht ein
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
		private ?IAppConfig $appConfig = null,
		private ?ZeitstempelService $zeitstempel = null,
	) {
	}

	/**
	 * Tägliches Siegel: ab 22 Uhr UTC für heute; vorher für gestern, wenn der Job gestern nicht mehr lief (Wartungsfenster,
	 * Server aus). Nachgeholt wird nur, wenn es vor heute schon Protokolleinträge gab und kein jüngeres Siegel da ist.
	 */
	public function taeglich(): void {
		$jetzt = $this->zeit->getTime();
		if ((int)gmdate('G', $jetzt) >= 22) {
			$this->siegeln();
			return;
		}
		$gestern = gmdate('Y-m-d', $jetzt - 86400);
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from('ma_siegel')->where($qb->expr()->gte('tag', $qb->createNamedParameter($gestern)))->setMaxResults(1);
		if (Zeile::eine($qb->executeQuery()) !== null) {
			return;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('seq')->from('ma_protokoll')
			->where($qb->expr()->lt('zeit', $qb->createNamedParameter($jetzt - $jetzt % 86400, IQueryBuilder::PARAM_INT)))->setMaxResults(1);
		if (Zeile::eine($qb->executeQuery()) !== null) {
			$this->siegeln(false, $gestern);
		}
	}

	/**
	 * Siegel für heute (UTC-Tag) bzw. den angegebenen Tag, wenn es noch keines gibt.
	 *
	 * @return array<string, mixed>|null
	 */
	public function siegeln(bool $erzwingen = false, ?string $tag = null): ?array {
		$tag ??= gmdate('Y-m-d', $this->zeit->getTime());
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from('ma_siegel')->where($qb->expr()->eq('tag', $qb->createNamedParameter($tag)));
		if (Zeile::eine($qb->executeQuery()) !== null) {
			if (!$erzwingen) {
				return null;
			}
			$d = $this->db->getQueryBuilder();
			// Der Zeitstempel des bisherigen Siegels bleibt, bis der neue da ist: scheitert der Abruf, ginge sonst ein Beleg verloren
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
		// RFC-3161-Stempel nach dem Siegel: schreibt einen eigenen Protokolleintrag „zeitstempel“; fehlt er, holt ihn der Job nach
		$stempel = $this->zeitstempel?->stempeln($tag, $seq, $kopf);
		return ['tag' => $tag, 'seq_bis' => $seq, 'kopf_hash' => $kopf, 'mails' => $mails, 'anker' => $beleg !== null, 'gemailt' => $gemailt, 'zeitstempel' => $stempel !== null];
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
		$stempel = $this->zeitstempel?->liste($limit + 7) ?? [];
		// Nur Stempel zu genau diesem Siegel: nach „Jetzt siegeln“ kann noch der des früheren Siegels vom selben Tag da sein
		$stempel = static function (array $z) use ($stempel): ?array {
			$s = $stempel[Zeile::str($z, 'tag')] ?? null;
			return $s !== null && $s['kopf'] === Zeile::str($z, 'kopf_hash') ? $s : null;
		};
		return array_map(fn (array $z): array => [
			'tag' => Zeile::str($z, 'tag'),
			'seq_bis' => Zeile::int($z, 'seq_bis'),
			'kopf_hash' => Zeile::str($z, 'kopf_hash'),
			'mails' => Zeile::int($z, 'mails'),
			'bytes' => Zeile::int($z, 'bytes'),
			'anker' => Zeile::strOderNull($z, 'anker_art'),
			'gemailt_an' => Zeile::int($z, 'gemailt_an'),
			'zeitstempel' => $stempel($z),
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
		$koepfe = [];
		foreach (Zeile::alle($qb->executeQuery()) as $s) {
			$koepfe[Zeile::str($s, 'tag')] = Zeile::str($s, 'kopf_hash');
			$seq = Zeile::int($s, 'seq_bis');
			if ($seq === 0) {
				continue;
			}
			$qb = $this->db->getQueryBuilder();
			$qb->select('hash')->from('ma_protokoll')->where($qb->expr()->eq('seq', $qb->createNamedParameter($seq, IQueryBuilder::PARAM_INT)));
			$z = Zeile::eine($qb->executeQuery());
			$ok = $z !== null && hash_equals(Zeile::str($s, 'kopf_hash'), Zeile::str($z, 'hash'));
			if ($ok && !$this->anker->belegPasst(Zeile::strOderNull($s, 'anker_art'), Zeile::strOderNull($s, 'anker_beleg'), Zeile::str($s, 'tag'), $seq, Zeile::str($z, 'hash'))) {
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
		// RFC-3161-Stempel: Signatur, Kette zur Wurzel und gestempelter Hash = Kopf des Siegels dieses Tages
		foreach ($this->zeitstempel?->pruefen($koepfe) ?? [] as $tag) {
			if (!in_array($tag, $abw, true)) {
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
	 * Siegel der letzten 7 Tage ohne Anker nachträglich verankern (Server war nicht erreichbar, Plus kam später). Die
	 * Quittung trägt die Zeit des Nachholens; sie belegt, dass der Kopf spätestens dann so aussah. Der signierte
	 * Protokolleintrag „siegel_anker“ hält fest, welche Zeile wann nachgeholt wurde.
	 *
	 * @return int Zahl nachgeholter Anker (für Tests und Diagnose; der Hintergrundjob braucht sie nicht)
	 * @psalm-suppress PossiblyUnusedReturnValue
	 */
	public function nachverankern(): int {
		if (!$this->anker->moeglich()) {
			return 0;
		}
		// höchstens alle 6 Stunden, damit ein ausgefallener Server nicht die Tagesgrenze für das neue Siegel aufbraucht
		$jetzt = $this->zeit->getTime();
		$zuletzt = $this->appConfig?->getValueInt('mailarchiv', 'anker_nachgeholt', 0, true) ?? 0;
		if ($jetzt - $zuletzt < 6 * 3600 && $jetzt >= $zuletzt) {
			return 0;
		}
		$this->appConfig?->setValueInt('mailarchiv', 'anker_nachgeholt', $jetzt, true);
		$ab = gmdate('Y-m-d', $this->zeit->getTime() - 7 * 86400);
		$qb = $this->db->getQueryBuilder();
		$qb->select('id', 'tag', 'seq_bis', 'kopf_hash')->from('ma_siegel')
			->where($qb->expr()->isNull('anker_beleg'))
			->andWhere($qb->expr()->gte('tag', $qb->createNamedParameter($ab)))
			->andWhere($qb->expr()->gt('seq_bis', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->orderBy('tag', 'ASC')->setMaxResults(7);
		$n = 0;
		foreach (Zeile::alle($qb->executeQuery()) as $s) {
			$tag = Zeile::str($s, 'tag');
			$seq = Zeile::int($s, 'seq_bis');
			$kopf = Zeile::str($s, 'kopf_hash');
			$beleg = $this->anker->verankern($tag, $seq, $kopf);
			if ($beleg === null) {
				break; // Server weg oder Grenze erreicht: morgen wieder
			}
			$u = $this->db->getQueryBuilder();
			$u->update('ma_siegel')
				->set('anker_art', $u->createNamedParameter('nexthosting'))
				->set('anker_beleg', $u->createNamedParameter($beleg))
				->where($u->expr()->eq('id', $u->createNamedParameter(Zeile::int($s, 'id'), IQueryBuilder::PARAM_INT)))
				->andWhere($u->expr()->isNull('anker_beleg'))
				->executeStatement();
			$this->protokoll->schreiben('siegel_anker', 'system', null, ['tag' => $tag, 'seq_bis' => $seq, 'kopf_hash' => $kopf]);
			$n++;
		}
		return $n;
	}
}
