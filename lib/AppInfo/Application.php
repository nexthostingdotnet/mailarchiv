<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\AppInfo;

use OCA\MailArchiv\Diagnose\AppDiagnose;
use OCA\MailArchiv\Listener\KontoGeloeschtListener;
use OCA\MailArchiv\Lizenz\DiagnoseQuelle;
use OCA\MailArchiv\Lizenz\FunktionenQuelle;
use OCA\MailArchiv\Lizenz\Notifier;
use OCA\MailArchiv\Lizenz\PlusMiddleware;
use OCA\MailArchiv\Notification\Notifier as ArchivNotifier;
use OCA\MailArchiv\Plus\Funktionen;
use OCA\MailArchiv\Search\SuchAnbieter;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\Group\Events\GroupDeletedEvent;
use OCP\User\Events\UserDeletedEvent;

/** @psalm-api */
class Application extends App implements IBootstrap {
	public const APP_ID = 'mailarchiv';

	public function __construct(array $urlParams = []) {
		parent::__construct(self::APP_ID, $urlParams);
	}

	#[\Override]
	public function register(IRegistrationContext $context): void {
		// Laufzeit-Bibliothek (smalot/pdfparser für die Anhangsuche); fehlt sie, wird nur PDF nicht durchsucht
		$autoload = __DIR__ . '/../../vendor/autoload.php';
		if (is_file($autoload)) {
			require_once $autoload;
		}
		// Lizenzpaket (lib/Lizenz, erzeugt aus pakete/lizenz): Plus-Funktionen der App und Benachrichtigungen
		$context->registerServiceAlias(FunktionenQuelle::class, Funktionen::class);
		$context->registerServiceAlias(DiagnoseQuelle::class, AppDiagnose::class);
		// #[Plus(…)] an Controller-Methoden serverseitig durchsetzen (403 plus_noetig, bevor der Controller läuft);
		// PlusMiddleware des Lizenzpakets (antwortet bei OCS-Routen selbst mit fertiger OCS-Antwort)
		$context->registerMiddleware(PlusMiddleware::class);
		$context->registerNotifierService(Notifier::class);
		$context->registerNotifierService(ArchivNotifier::class);
		$context->registerSearchProvider(SuchAnbieter::class);
		// Gelöschte Konten und Gruppen: Zuweisungen entfernen (eine neue Gruppe/ein neues Konto gleicher ID erbt nichts)
		$context->registerEventListener(UserDeletedEvent::class, KontoGeloeschtListener::class);
		$context->registerEventListener(GroupDeletedEvent::class, KontoGeloeschtListener::class);
	}

	#[\Override]
	public function boot(IBootContext $context): void {
	}
}
