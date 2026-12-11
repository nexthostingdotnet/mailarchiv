<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.1.0 – erzeugt aus pakete/lizenz/php/Meldungen.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Lizenz;

use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IGroupManager;
use OCP\Notification\IManager;

/**
 * Nextcloud-Benachrichtigungen an die Admin-Gruppe, jede höchstens einmal je Anlass:
 *   test_7   Test endet in 7 Tagen      test_1     Test endet morgen
 *   kulanz   Lizenzserver seit 3 Tagen nicht erreichbar (Plus läuft bis frist_bis)
 *   aus      Plus abgelaufen oder gesperrt               belegt   Schlüssel auf anderer Nextcloud belegt
 * Fällt der Anlass weg (Zustand wieder gut), wird die Benachrichtigung zurückgezogen und darf beim nächsten Anlass
 * erneut kommen. Kein Netzaufruf; läuft im LizenzPruefJob nach der Prüfung.
 *
 * @psalm-api
 */
class Meldungen {
	public const ARTEN = ['test_7', 'test_1', 'kulanz', 'aus', 'belegt'];
	public const OBJEKT = 'lizenz';
	private const TAG = 86400;

	public function __construct(
		private Lizenz $lizenz,
		private Speicher $speicher,
		private IManager $notifications,
		private IGroupManager $gruppen,
		private ITimeFactory $zeit,
	) {
	}

	/**
	 * Welche Meldungen gerade fällig sind: Art => Anlass (ändert sich der Anlass, gilt es als neue Meldung).
	 *
	 * @return array<string, string>
	 */
	public function faellige(): array {
		$schluessel = $this->speicher->schluessel();
		if ($schluessel === null) {
			return [];
		}
		$fp = Schluessel::fingerabdruck($schluessel);
		$jetzt = $this->zeit->getTime();
		$zustand = $this->lizenz->zustand();
		$f = [];
		if ($zustand === Zustand::Test) {
			$ende = $this->lizenz->gueltigBis();
			if ($ende !== null && $ende - $jetzt <= self::TAG) {
				$f['test_1'] = $fp . ':' . $ende;
			} elseif ($ende !== null && $ende - $jetzt <= 7 * self::TAG) {
				$f['test_7'] = $fp . ':' . $ende;
			}
		}
		if ($zustand === Zustand::Kulanz && $jetzt - $this->speicher->letzterErfolg() >= 3 * self::TAG) {
			$f['kulanz'] = $fp . ':' . $this->speicher->letzterErfolg();
		}
		if ($zustand === Zustand::Abgelaufen || $zustand === Zustand::Gesperrt) {
			$f['aus'] = $fp . ':' . $zustand->value;
		}
		if ($zustand === Zustand::Belegt) {
			$f['belegt'] = $fp;
		}
		return $f;
	}

	/** Neue Meldungen senden, erledigte zurückziehen. */
	public function aktualisieren(): void {
		$faellig = $this->faellige();
		$gemeldet = $this->speicher->gemeldet();
		$neu = [];
		foreach (self::ARTEN as $art) {
			$anlass = $faellig[$art] ?? null;
			$bisher = $this->anlassVon($gemeldet, $art);
			if ($anlass === null) {
				if ($bisher !== null) {
					$this->zurueckziehen($art);
				}
				continue;
			}
			if ($bisher !== $anlass) {
				if ($bisher !== null) {
					$this->zurueckziehen($art);
				}
				$this->senden($art);
			}
			$neu[$art . '|' . $anlass] = $this->zeit->getTime();
		}
		if ($neu !== $gemeldet) {
			$this->speicher->gemeldetSetzen($neu);
		}
	}

	/** Alle Meldungen dieser App zurückziehen (Schlüssel entfernt, Deinstallation). */
	public function alleZurueckziehen(): void {
		$n = $this->notifications->createNotification();
		$n->setApp(Paket::APP_ID);
		$this->notifications->markProcessed($n);
	}

	/** @param array<string, int> $gemeldet */
	private function anlassVon(array $gemeldet, string $art): ?string {
		foreach (array_keys($gemeldet) as $k) {
			if (str_starts_with($k, $art . '|')) {
				return substr($k, strlen($art) + 1);
			}
		}
		return null;
	}

	private function senden(string $art): void {
		$admins = $this->gruppen->get('admin');
		if ($admins === null) {
			return;
		}
		$zeitpunkt = $this->zeit->getDateTime();
		foreach ($admins->getUsers() as $nutzer) {
			if (!$nutzer->isEnabled()) {
				continue;
			}
			$n = $this->notifications->createNotification();
			$n->setApp(Paket::APP_ID)
				->setUser($nutzer->getUID())
				->setDateTime($zeitpunkt)
				->setObject(self::OBJEKT, $art)
				->setSubject($art);
			$this->notifications->notify($n);
		}
	}

	private function zurueckziehen(string $art): void {
		$n = $this->notifications->createNotification();
		$n->setApp(Paket::APP_ID)->setObject(self::OBJEKT, $art);
		$this->notifications->markProcessed($n);
	}
}
