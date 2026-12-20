<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Notification;

use OCA\MailArchiv\AppInfo\Application;
use OCP\IURLGenerator;
use OCP\L10N\IFactory;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

/**
 * Texte der Benachrichtigungen aus Melder.
 *
 * @psalm-api
 */
class Notifier implements INotifier {
	public function __construct(
		private IFactory $l10nFactory,
		private IURLGenerator $url,
	) {
	}

	#[\Override]
	public function getID(): string {
		return Application::APP_ID;
	}

	#[\Override]
	public function getName(): string {
		return $this->l10nFactory->get(Application::APP_ID)->t('Mail Archive');
	}

	#[\Override]
	public function prepare(INotification $notification, string $languageCode): INotification {
		if ($notification->getApp() !== Application::APP_ID || $notification->getObjectType() !== Melder::OBJEKT) {
			throw new UnknownNotificationException();
		}
		$l = $this->l10nFactory->get(Application::APP_ID, $languageCode);
		$p = $notification->getSubjectParameters();
		$einstellungen = $this->url->linkToRouteAbsolute('settings.AdminSettings.index', ['section' => Application::APP_ID]);
		$ziel = $einstellungen;
		switch ($notification->getSubject()) {
			case 'abholfehler':
				$notification->setParsedSubject($l->t('Mail archive: mailbox "%s" cannot be fetched', [(string)($p['name'] ?? '')]));
				$notification->setParsedMessage($l->t('The archive retries automatically. Check the access data on the mailbox page.'));
				break;
			case 'neu_anmelden':
				$notification->setParsedSubject($l->t('Mail archive: sign in again for mailbox "%s"', [(string)($p['name'] ?? '')]));
				$notification->setParsedMessage($l->t('The provider no longer accepts the sign-in (expired or revoked). Nothing is retrieved until someone signs in again: open the mailbox page and choose “Sign in again”. Nothing was deleted.'));
				break;
			case 'konto_anmeldung':
				$notification->setParsedSubject($l->n('Mail archive: %n mailbox with Google or Microsoft sign-in paused', 'Mail archive: %n mailboxes with Google or Microsoft sign-in paused', (int)($p['pausiert'] ?? 0)));
				$notification->setParsedMessage($l->t('Sign-in with Google or Microsoft is part of Plus. Nothing was deleted and everything archived stays readable. Retrieval resumes automatically when Plus is active again.'));
				break;
			case 'abweichung':
				$notification->setParsedSubject($l->t('Mail archive: the integrity check found a deviation'));
				$notification->setParsedMessage($l->t('Files with a different checksum: %1$s. Log chain broken: %2$s. Seals that do not match: %3$s. Mails that do not match the log (missing, added, deleted or retention changed): %4$s. Open the integrity page for details.', [
					(string)($p['dateien'] ?? 0), !empty($p['kette']) ? $l->t('yes') : $l->t('no'), (string)($p['siegel'] ?? 0), (string)($p['abgleich'] ?? 0),
				]));
				break;
			case 'datei_abweichung':
				$notification->setParsedSubject($l->t('File archive: the integrity check found a deviation'));
				$notification->setParsedMessage($l->t('Files or entries that do not match the log: %1$s. Timestamp anchors that do not match the log chain: %2$s. Open the file archive page in the administration for details.', [
					(string)($p['abweichungen'] ?? 0), (string)($p['anker'] ?? 0),
				]));
				break;
			case 'datei_abgelehnt':
				$notification->setParsedSubject($l->n('File archive: %n file could not be archived', 'File archive: %n files could not be archived', (int)($p['anzahl'] ?? 0)));
				$notification->setParsedMessage($l->t('The files are too large, empty or could not be read. They stay where they are, but they are not in the archive. The file archive page in the administration lists them.'));
				break;
			case 'datei_loeschantrag':
				$notification->setParsedSubject($l->t('File archive: a deletion request waits for your approval'));
				$notification->setParsedMessage($l->t('Requested by %1$s. A second archive administrator has to approve or reject it on the file archive page in the administration.', [(string)($p['von'] ?? '')]));
				break;
			case 'datei_kontingent':
				$notification->setParsedSubject($l->n('File archive: %n file is waiting because the storage quota is used up', 'File archive: %n files are waiting because the storage quota is used up', (int)($p['wartend'] ?? 0)));
				$notification->setParsedMessage($l->t('Everything archived so far stays readable. Book a larger file archive package; waiting files are stored automatically afterwards.'));
				break;
			case 'kontingent':
				$notification->setParsedSubject($l->n('Mail archive: %n mailbox paused because the package is full', 'Mail archive: %n mailboxes paused because the package is full', (int)($p['pausiert'] ?? 0)));
				$notification->setParsedMessage($l->t('Everything archived so far stays readable. Choose a larger package or retire mailboxes you no longer need.'));
				break;
			case 'rueckstand':
				$notification->setParsedSubject(($p['was'] ?? '') === 'kette'
					? $l->n('Mail archive: the log chain has not been checked completely for %n day', 'Mail archive: the log chain has not been checked completely for %n days', (int)($p['tage'] ?? 0))
					: $l->n('Mail archive: the log and the mails have not been compared completely for %n day', 'Mail archive: the log and the mails have not been compared completely for %n days', (int)($p['tage'] ?? 0)));
				$notification->setParsedMessage($l->t('The daily check stops when its time is up and continues the next day. Run “occ mailarchiv:pruefen --voll” or give background jobs more time.'));
				break;
			case 'index_fehler':
				$notification->setParsedSubject($l->n('Mail archive: %n mail could not be indexed', 'Mail archive: %n mails could not be indexed', (int)($p['anzahl'] ?? 0)));
				$notification->setParsedMessage($l->t('These mails are archived but not found by full-text search and are not deleted when their retention ends. The overview lists them; a single mail can still be deleted with a deletion request.'));
				break;
			case 'loeschantrag':
				$notification->setParsedSubject($l->t('Mail archive: %s requests deleting a mail before its retention period ends', [(string)($p['von'] ?? '')]));
				$notification->setParsedMessage($l->t('A second person must approve the request on the retention page.'));
				break;
			case 'einsicht':
				$notification->setParsedSubject($l->t('Mail archive: %s requests access to other mailboxes', [(string)($p['von'] ?? '')]));
				$notification->setParsedMessage($l->t('A second person must approve the request on the access page.'));
				break;
			case 'zuweisung':
				$notification->setParsedSubject($l->t('Mail archive: %1$s changed who can read mailbox "%2$s"', [(string)($p['von'] ?? ''), (string)($p['name'] ?? '')]));
				$notification->setParsedMessage($l->t('Check the access list on the mailbox page. Every change is recorded in the log.'));
				$ziel = $this->url->linkToRouteAbsolute('mailarchiv.seite.index');
				break;
			case 'kennungen':
				$notification->setParsedSubject($l->t('Mail archive: %s changed which journal addresses belong to which users', [(string)($p['von'] ?? '')]));
				$notification->setParsedMessage($l->t('Check the address list on the journal page. Every change is recorded in the log.'));
				break;
			case 'pruefer':
				$notification->setParsedSubject($l->t('Mail archive: %s created an auditor access', [(string)($p['von'] ?? '')]));
				$notification->setParsedMessage($l->t('An auditor access can read archived mails. Check its scope on the auditor page.'));
				break;
			case 'halt_aufhebung':
				$notification->setParsedSubject($l->t('Mail archive: %1$s wants to lift the legal hold "%2$s"', [(string)($p['von'] ?? ''), (string)($p['name'] ?? '')]));
				$notification->setParsedMessage($l->t('A second person must confirm this on the legal hold page.'));
				break;
			case 'auftrag':
				$notification->setParsedSubject($l->t('Mail archive: your job is finished'));
				$ziel = $this->url->linkToRouteAbsolute('mailarchiv.seite.index');
				break;
			default:
				throw new UnknownNotificationException();
		}
		$notification->setLink($ziel);
		$notification->setIcon($this->url->getAbsoluteURL($this->url->imagePath(Application::APP_ID, 'app-dark.svg')));
		return $notification;
	}
}
