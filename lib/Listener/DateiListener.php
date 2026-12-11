<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Listener;

use OCA\MailArchiv\Datei\DateiAuftrag;
use OCA\MailArchiv\Datei\DateiKonfig;
use OCA\MailArchiv\Lizenz\Lizenz;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\Events\Node\NodeCreatedEvent;
use OCP\Files\Events\Node\NodeWrittenEvent;
use OCP\Files\File;
use Psr\Log\LoggerInterface;

/**
 * Eingangsordner des Dateiarchivs: Eine neue oder geänderte Datei in einem eingestellten Ordner wird zur Ablage
 * vorgemerkt (DateiAuftrag). Hier passiert nur ein Pfadvergleich und ein Eintrag in die Warteschlange; ein Fehler darf
 * das Hochladen der Nutzer nie stören.
 *
 * @template-implements IEventListener<Event>
 */
class DateiListener implements IEventListener {
	public function __construct(
		private DateiKonfig $konfig,
		private DateiAuftrag $auftrag,
		private Lizenz $lizenz,
		private LoggerInterface $log,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if (!$event instanceof NodeCreatedEvent && !$event instanceof NodeWrittenEvent) {
			return;
		}
		try {
			$knoten = $event->getNode();
			if (!$knoten instanceof File) {
				return;
			}
			$ordner = $this->konfig->ordner();
			if ($ordner === [] || !$this->lizenz->hat('dateiarchiv')) {
				return;
			}
			$o = DateiAuftrag::ordnerFuer($knoten->getPath(), $ordner);
			if ($o === null) {
				// Über eine Freigabe hineingelegt: Pfad beim Besitzer (dessen Speicher, „files/…“)
				$besitzer = $knoten->getOwner()?->getUID();
				if (!DateiAuftrag::leer($besitzer)) {
					$o = DateiAuftrag::ordnerFuer('/' . $besitzer . '/' . $knoten->getInternalPath(), $ordner);
				}
			}
			if ($o !== null) {
				$this->auftrag->vormerken($knoten->getId(), $o['nutzer'], 'ordner', $o['art']);
			}
		} catch (\Throwable $e) {
			$this->log->warning('mailarchiv: Eingangsordner – Vormerken fehlgeschlagen', ['app' => 'mailarchiv', 'klasse' => get_class($e)]);
		}
	}
}
