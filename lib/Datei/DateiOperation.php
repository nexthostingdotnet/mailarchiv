<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Datei;

use OCA\MailArchiv\AppInfo\Application;
use OCA\MailArchiv\Lizenz\Lizenz;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\GenericEvent;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\SystemTag\MapperEvent;
use OCP\WorkflowEngine\IManager;
use OCP\WorkflowEngine\IRuleMatcher;
use OCP\WorkflowEngine\ISpecificOperation;
use Psr\Log\LoggerInterface;

/**
 * Ablaufregel („Flow“) „Im Dateiarchiv ablegen“: z. B. „Wenn Tag ‚Beleg‘ zugewiesen“ oder „Wenn Datei erstellt und
 * MIME-Typ XML“. Nur in der Verwaltung (SCOPE_ADMIN), nie für einzelne Nutzer: Wer eine Regel anlegt, bestimmt, was ins
 * Archiv kommt. Die Operation ist die gewünschte Art (auto, beleg, erechnung, …). Abgelegt wird im Hintergrund.
 */
class DateiOperation implements ISpecificOperation {
	public function __construct(
		private IL10N $l,
		private IURLGenerator $url,
		private DateiAuftrag $auftrag,
		private Lizenz $lizenz,
		private IRootFolder $root,
		private IUserSession $sitzung,
		private LoggerInterface $log,
	) {
	}

	#[\Override]
	public function getEntityId(): string {
		// Klasse der App workflowengine (nicht in OCP): als Text, damit nichts davon geladen werden muss
		return 'OCA\WorkflowEngine\Entity\File';
	}

	#[\Override]
	public function getDisplayName(): string {
		return $this->l->t('Store in file archive');
	}

	#[\Override]
	public function getDescription(): string {
		return $this->l->t('Stores a copy of the file in the file archive of the Mail Archive app, protected against unnoticed changes.');
	}

	#[\Override]
	public function getIcon(): string {
		return $this->url->imagePath(Application::APP_ID, 'app-dark.svg');
	}

	#[\Override]
	public function isAvailableForScope(int $scope): bool {
		return $scope === IManager::SCOPE_ADMIN;
	}

	#[\Override]
	public function validateOperation(string $name, array $checks, string $operation): void {
		if ($checks === []) {
			throw new \UnexpectedValueException($this->l->t('No rule given'));
		}
		if (!DateiArt::gueltig($operation === '' ? DateiArt::AUTO : $operation)) {
			throw new \UnexpectedValueException($this->l->t('Unknown document type'));
		}
	}

	#[\Override]
	public function onEvent(string $eventName, Event $event, IRuleMatcher $ruleMatcher): void {
		if (str_ends_with($eventName, '::postDelete') || str_ends_with($eventName, '::postTouch')) {
			return;
		}
		try {
			$knoten = $this->knoten($event);
			if (!$knoten instanceof File) {
				return;
			}
			$flows = $ruleMatcher->getFlows(false);
			if ($flows === [] || !$this->lizenz->hat('dateiarchiv')) {
				return;
			}
			$art = DateiArt::AUTO;
			foreach ($flows as $f) {
				$op = is_array($f) && is_string($f['operation'] ?? null) ? $f['operation'] : '';
				if ($op !== '' && $op !== DateiArt::AUTO && DateiArt::gueltig($op)) {
					$art = $op;
					break;
				}
			}
			$nutzer = $knoten->getOwner()?->getUID() ?? $this->sitzung->getUser()?->getUID();
			if (DateiAuftrag::leer($nutzer)) {
				// Ordner ohne Besitzer (Gruppenordner): Nutzer aus dem Pfad /<uid>/files/…
				$teile = explode('/', ltrim($knoten->getPath(), '/'));
				$nutzer = ($teile[1] ?? '') === 'files' ? $teile[0] : '';
			}
			if ($nutzer !== '') {
				$this->auftrag->vormerken($knoten->getId(), $nutzer, 'regel', $art);
			}
		} catch (\Throwable $e) {
			$this->log->warning('mailarchiv: Ablaufregel Dateiarchiv – Vormerken fehlgeschlagen', ['app' => 'mailarchiv', 'klasse' => get_class($e)]);
		}
	}

	private function knoten(Event $event): ?Node {
		if ($event instanceof MapperEvent) {
			if ($event->getObjectType() !== 'files') {
				return null;
			}
			return $this->root->getFirstNodeById((int)$event->getObjectId());
		}
		if ($event instanceof GenericEvent) {
			/** @psalm-suppress DeprecatedMethod Flow liefert Dateiereignisse noch als GenericEvent (wie die Apps des Kerns) */
			$s = $event->getSubject();
			if (is_array($s)) {
				$s = $s[1] ?? null;
			}
			return $s instanceof Node ? $s : null;
		}
		return null;
	}
}
