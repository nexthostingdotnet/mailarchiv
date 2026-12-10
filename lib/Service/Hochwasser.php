<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Service;

use OCA\MailArchiv\AppInfo\Application;
use OCA\MailArchiv\Db\Zeile;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IAppConfig;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * Hochwasser der Protokollkette außerhalb der Datenbank (Merker kette-hoch.json): höchste je gesehene seq und ihr Hash.
 * Steht die Kette darunter oder hat die gemerkte Zeile einen anderen Hash, wurde sie gekürzt oder umgeschrieben.
 *
 * Sicherheit-5 Nr. 117 c: Fortgeschrieben wird am Ende jedes Vorgangs, der ins Protokoll geschrieben hat, nicht nur
 * einmal am Tag. Sonst ließen sich die Einträge seit dem letzten Tageslauf am Ende unbemerkt abschneiden. Bei einer
 * Abweichung bleibt der Merker, wie er ist (Beleg), bis ein Admin `occ mailarchiv:pruefen --hochwasser-neu` ausführt.
 */
class Hochwasser {
	private bool $vorgemerkt = false;

	public function __construct(
		private IDBConnection $db,
		private Merker $merker,
		private IAppConfig $appConfig,
		private LoggerInterface $log,
	) {
	}

	/**
	 * Prüfen und (wenn in Ordnung) auf den jetzigen Kopf fortschreiben.
	 *
	 * @return list<string> leer, oder eines von hochwasser_ungueltig, hochwasser_fehlt, kette_gekuerzt, kette_umgeschrieben
	 */
	public function pruefen(): array {
		[$seq, $kopf] = $this->kopf();
		$alt = $this->merker->hochwasser();
		if ($alt === false) {
			return ['hochwasser_ungueltig'];
		}
		if ($alt === null && $this->appConfig->getValueBool(Application::APP_ID, 'hochwasser_an', false)) {
			return ['hochwasser_fehlt'];
		}
		if ($alt !== null) {
			if ($seq < $alt['seq']) {
				return ['kette_gekuerzt'];
			}
			if ($alt['seq'] > 0 && !hash_equals($alt['hash'], $this->hashBei($alt['seq']) ?? '')) {
				return ['kette_umgeschrieben'];
			}
			if ($alt['seq'] === $seq) {
				return [];
			}
		}
		$this->setzen($seq, $kopf);
		return [];
	}

	/** Auf den jetzigen Kopf setzen, ohne zu prüfen (occ, nach Klärung einer Abweichung; nach „alles löschen“) */
	public function neu(): int {
		[$seq, $kopf] = $this->kopf();
		$this->setzen($seq, $kopf);
		return $seq;
	}

	/** Nach einem Protokolleintrag: am Ende des Vorgangs fortschreiben (einmal je Vorgang) */
	public function vormerken(): void {
		if ($this->vorgemerkt) {
			return;
		}
		$this->vorgemerkt = true;
		register_shutdown_function(function (): void {
			try {
				$this->pruefen();
			} catch (\Throwable $e) {
				$this->log->warning('mailarchiv: Hochwasser nicht fortgeschrieben', ['app' => 'mailarchiv', 'klasse' => get_class($e)]);
			}
		});
	}

	public function hashBei(int $seq): ?string {
		$qb = $this->db->getQueryBuilder();
		$qb->select('hash')->from('ma_protokoll')->where($qb->expr()->eq('seq', $qb->createNamedParameter($seq, IQueryBuilder::PARAM_INT)));
		$z = Zeile::eine($qb->executeQuery());
		return $z === null ? null : Zeile::str($z, 'hash');
	}

	private function setzen(int $seq, string $kopf): void {
		$this->merker->hochwasserSetzen($seq, $kopf);
		$this->appConfig->setValueBool(Application::APP_ID, 'hochwasser_an', true);
	}

	/** @return array{0: int, 1: string} */
	private function kopf(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('seq', 'hash')->from('ma_protokoll')->orderBy('seq', 'DESC')->setMaxResults(1);
		$z = Zeile::eine($qb->executeQuery());
		return $z === null ? [0, Kette::ANFANG] : [Zeile::int($z, 'seq'), Zeile::str($z, 'hash')];
	}
}
