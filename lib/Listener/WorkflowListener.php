<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Listener;

use OCA\MailArchiv\AppInfo\Application;
use OCA\MailArchiv\Datei\DateiOperation;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Util;
use OCP\WorkflowEngine\Events\LoadSettingsScriptsEvent;
use OCP\WorkflowEngine\Events\RegisterOperationsEvent;

/**
 * Meldet die Ablaufregel „Im Dateiarchiv ablegen“ bei der App „Flow“ (workflowengine) an und lädt deren Auswahlfeld
 * für die Art (src/workflow.ts) auf der Flow-Seite der Verwaltung.
 *
 * @template-implements IEventListener<Event>
 */
class WorkflowListener implements IEventListener {
	public function __construct(
		private DateiOperation $operation,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if ($event instanceof RegisterOperationsEvent) {
			$event->registerOperation($this->operation);
		} elseif ($event instanceof LoadSettingsScriptsEvent) {
			Util::addScript(Application::APP_ID, Application::APP_ID . '-workflow', 'workflowengine');
		}
	}
}
