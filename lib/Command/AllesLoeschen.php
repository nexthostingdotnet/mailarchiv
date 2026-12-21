<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Command;

use OCA\MailArchiv\AppInfo\Application;
use OCA\MailArchiv\Datei\DateiAnker;
use OCA\MailArchiv\Datei\DateiPruefung;
use OCA\MailArchiv\Db\Zeile;
use OCA\MailArchiv\Service\SiegelService;
use OCA\MailArchiv\Speicher\DateiSpeicher;
use OCA\MailArchiv\Speicher\SpeicherVerwaltung;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IAppConfig;
use OCP\IDBConnection;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * occ mailarchiv:alles-loeschen --ja-wirklich – löscht das gesamte Archiv (Dateien, Index, Protokoll, Einstellungen
 * bleiben nur in der App-Konfiguration). Nur für das endgültige Ende der Nutzung. Verweigert, solange ein Legal Hold
 * läuft. Das Deinstallieren der App allein löscht KEINE archivierten Mails.
 *
 * @psalm-api
 */
class AllesLoeschen extends Command {
	private const TABELLEN = ['ma_treffer', 'ma_wort', 'ma_adresse', 'ma_vorkommen', 'ma_mail', 'ma_ordner', 'ma_zugriff', 'ma_kennung', 'ma_postfach',
		'ma_oauth', 'ma_halt_mail', 'ma_halt', 'ma_pruefer_aus', 'ma_pruefer', 'ma_einsicht', 'ma_suche', 'ma_auftrag', 'ma_regel', 'ma_klasse',
		'ma_datei_auftrag', 'ma_datei_anker', 'ma_datei', 'ma_zeitstempel', 'ma_siegel', 'ma_protokoll'];

	public function __construct(
		private IDBConnection $db,
		private SpeicherVerwaltung $speicher,
		private SiegelService $siegel,
		private DateiSpeicher $dateiSpeicher,
		private IAppConfig $appConfig,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this->setName('mailarchiv:alles-loeschen')
			->setDescription('Delete the WHOLE archive irreversibly (refused while a legal hold is active)')
			->addOption('ja-wirklich', null, InputOption::VALUE_NONE, 'Required confirmation');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		if ($input->getOption('ja-wirklich') !== true) {
			$output->writeln('<error>Nur mit --ja-wirklich. Alle archivierten Mails werden endgültig gelöscht.</error>');
			return 1;
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'n'))->from('ma_halt')->where($qb->expr()->isNull('aufgehoben_am'));
		if (Zeile::int(Zeile::eine($qb->executeQuery()) ?? [], 'n') > 0) {
			$output->writeln('<error>Es läuft ein Legal Hold. Erst aufheben.</error>');
			return 1;
		}
		$n = 0;
		while (true) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('id', 'speicher', 'speicher_schluessel')->from('ma_mail')->where($qb->expr()->isNull('geloescht_am'))->setMaxResults(500);
			$zeilen = Zeile::alle($qb->executeQuery());
			if ($zeilen === []) {
				break;
			}
			foreach ($zeilen as $z) {
				$this->speicher->fuer(Zeile::str($z, 'speicher'))->loeschen(Zeile::str($z, 'speicher_schluessel'));
				$u = $this->db->getQueryBuilder();
				$u->update('ma_mail')->set('geloescht_am', $u->createNamedParameter(time()))->where($u->expr()->eq('id', $u->createNamedParameter(Zeile::int($z, 'id'))))->executeStatement();
				$n++;
			}
		}
		// Dateiarchiv: gespeicherte Dateien (die Zeilen gehen unten mit den Tabellen)
		$dateien = 0;
		$ab = 0;
		while (true) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('id', 'speicher_schluessel')->from('ma_datei')->where($qb->expr()->gt('id', $qb->createNamedParameter($ab, IQueryBuilder::PARAM_INT)))
				->orderBy('id')->setMaxResults(500);
			$zeilen = Zeile::alle($qb->executeQuery());
			if ($zeilen === []) {
				break;
			}
			foreach ($zeilen as $z) {
				$this->dateiSpeicher->loeschen(Zeile::str($z, 'speicher_schluessel'));
				$ab = Zeile::int($z, 'id');
				$dateien++;
			}
		}
		foreach ([DateiAnker::HINWEIS, DateiPruefung::ERGEBNIS] as $k) {
			$this->appConfig->deleteKey(Application::APP_ID, $k);
		}
		foreach (self::TABELLEN as $t) {
			$this->db->getQueryBuilder()->delete($t)->executeStatement();
		}
		// Neue, leere Kette: das Hochwasser beginnt neu (sonst meldete die Prüfung eine gekürzte Kette)
		$this->siegel->hochwasserNeu('occ');
		$output->writeln($n . ' Mails, ' . $dateien . ' Dateien und alle Tabellen gelöscht.');
		return 0;
	}
}
