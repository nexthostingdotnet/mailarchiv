<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Notification;

use OCA\MailArchiv\AppInfo\Application;
use OCA\MailArchiv\Service\ZugriffService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Notification\IManager;

/**
 * Nextcloud-Benachrichtigungen der App an die Verwalter (Gruppe admin): Abholfehler, Prüfabweichung, Kontingent,
 * Löschantrag, Einsichtsantrag, fertige Aufträge. Ohne Inhalte, Adressen oder Betreffs – nur Zahlen und IDs.
 */
class Melder {
	public const OBJEKT = 'mailarchiv';

	public function __construct(
		private IManager $notifications,
		private ZugriffService $zugriff,
		private ITimeFactory $zeit,
	) {
	}

	/** @param array<string, scalar> $parameter */
	private function senden(string $art, string $objekt, array $parameter, ?array $an = null): void {
		foreach ($an ?? $this->zugriff->verwalter() as $uid) {
			$n = $this->notifications->createNotification();
			$n->setApp(Application::APP_ID)
				->setUser($uid)
				->setDateTime(new \DateTime('@' . $this->zeit->getTime()))
				->setObject(self::OBJEKT, $art . ':' . $objekt)
				->setSubject($art, $parameter);
			$this->notifications->notify($n);
		}
	}

	public function zurueckziehen(string $art, string $objekt): void {
		$n = $this->notifications->createNotification();
		$n->setApp(Application::APP_ID)->setObject(self::OBJEKT, $art . ':' . $objekt);
		$this->notifications->markProcessed($n);
	}

	public function abholFehler(int $postfachId, string $name): void {
		$this->senden('abholfehler', (string)$postfachId, ['postfach' => $postfachId, 'name' => mb_substr($name, 0, 128)]);
	}

	/** Einzelanmeldung abgelaufen oder widerrufen: jemand muss sich beim Anbieter neu anmelden. */
	public function neuAnmelden(int $postfachId, string $name): void {
		$this->zurueckziehen('neu_anmelden', (string)$postfachId);
		$this->senden('neu_anmelden', (string)$postfachId, ['postfach' => $postfachId, 'name' => mb_substr($name, 0, 128)]);
	}

	/** Plus beendet: Postfächer mit Google- oder Microsoft-Anmeldung pausiert (ohne Bestandsschutz). */
	public function kontoAnmeldungPausiert(int $pausiert): void {
		$this->zurueckziehen('konto_anmeldung', 'stand');
		$this->senden('konto_anmeldung', 'stand', ['pausiert' => $pausiert]);
	}

	/** @param int $abgleich Mails, deren Zeile, Löschung oder Frist nicht zum Protokoll passt */
	public function abweichung(int $dateien, bool $kette, int $siegel, int $abgleich = 0): void {
		$this->senden('abweichung', gmdate('Y-m-d', $this->zeit->getTime()), ['dateien' => $dateien, 'kette' => $kette, 'siegel' => $siegel, 'abgleich' => $abgleich]);
	}

	/** Dateiarchiv: Dateien oder Zeilen passen nicht zum Protokoll, oder Datei-Anker passen nicht zur Kette. */
	public function dateiAbweichung(int $abweichungen, int $anker): void {
		$this->senden('datei_abweichung', gmdate('Y-m-d', $this->zeit->getTime()), ['abweichungen' => $abweichungen, 'anker' => $anker]);
	}

	/** Dateiarchiv: Dateien aus Eingangsordnern oder Regeln endgültig nicht archiviert; ersetzt die vorige Meldung. */
	public function dateiAbgelehnt(int $anzahl): void {
		$this->zurueckziehen('datei_abgelehnt', 'stand');
		$this->senden('datei_abgelehnt', 'stand', ['anzahl' => $anzahl]);
	}

	/** Dateiarchiv: Löschantrag für eine Datei wartet auf die Freigabe einer zweiten Person. */
	public function dateiLoeschantrag(int $antrag, string $von): void {
		$this->senden('datei_loeschantrag', (string)$antrag, ['antrag' => $antrag, 'von' => $von]);
	}

	/** Dateiarchiv: Kontingent des Zusatzbausteins erreicht, Aufträge warten. */
	public function dateiKontingent(int $wartend): void {
		$this->zurueckziehen('datei_kontingent', 'stand');
		$this->senden('datei_kontingent', 'stand', ['wartend' => $wartend]);
	}

	/** Kette oder Abgleich ist seit $tage Tagen nicht mehr ganz durchgelaufen (eine Meldung je Tag). */
	public function rueckstand(string $was, int $tage): void {
		$this->senden('rueckstand', $was . ':' . gmdate('Y-m-d', $this->zeit->getTime()), ['was' => $was, 'tage' => $tage]);
	}

	/** Mails endgültig ohne Index (Stand 9 nach allen Wiederholungen); ersetzt die vorige Meldung. */
	public function indexFehler(int $anzahl): void {
		$this->zurueckziehen('index_fehler', 'stand');
		$this->senden('index_fehler', 'stand', ['anzahl' => $anzahl]);
	}

	public function kontingent(int $pausiert): void {
		$this->senden('kontingent', 'stand', ['pausiert' => $pausiert]);
	}

	public function loeschantrag(int $antragId, string $von): void {
		$this->senden('loeschantrag', (string)$antragId, ['antrag' => $antragId, 'von' => $von]);
	}

	public function einsichtAntrag(int $id, string $von): void {
		$this->senden('einsicht', (string)$id, ['einsicht' => $id, 'von' => $von]);
	}

	/**
	 * Lesezugriff auf ein Postfach geändert: alle Admins und die Betroffenen (bisherige und neue Nutzer mit Zugriff)
	 * erfahren es, außer der handelnden Person selbst.
	 *
	 * @param list<string> $betroffene
	 */
	public function zuweisung(int $postfachId, string $name, string $akteur, array $betroffene): void {
		// Eine Meldung je Postfach: eine neue ersetzt die alte, statt dass sich viele anhäufen (Sicherheit-3 Nr. 79)
		$this->zurueckziehen('zuweisung', (string)$postfachId);
		$this->senden('zuweisung', (string)$postfachId, ['postfach' => $postfachId, 'name' => mb_substr($name, 0, 128), 'von' => $akteur],
			$this->empfaenger($akteur, $betroffene));
	}

	/** @param list<string> $betroffene */
	public function kennungen(string $akteur, array $betroffene): void {
		$this->zurueckziehen('kennungen', 'stand');
		$this->senden('kennungen', 'stand', ['von' => $akteur], $this->empfaenger($akteur, $betroffene));
	}

	public function prueferAngelegt(int $id, string $akteur): void {
		$this->senden('pruefer', (string)$id, ['pruefer' => $id, 'von' => $akteur], $this->empfaenger($akteur, []));
	}

	public function haltAufhebung(int $antragId, string $name, string $von): void {
		$this->senden('halt_aufhebung', (string)$antragId, ['antrag' => $antragId, 'name' => mb_substr($name, 0, 128), 'von' => $von], $this->empfaenger($von, []));
	}

	/**
	 * @param list<string> $betroffene
	 * @return list<string>
	 */
	private function empfaenger(string $akteur, array $betroffene): array {
		return array_values(array_diff(array_unique(array_merge($this->zugriff->verwalter(), $betroffene)), [$akteur]));
	}

	public function auftragFertig(int $id, string $art, string $an): void {
		$this->senden('auftrag', (string)$id, ['auftrag' => $id, 'art' => $art], [$an]);
	}
}
