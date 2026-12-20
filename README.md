<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Mail Archive

Archive mailboxes in your Nextcloud for retention requirements

[![Licence: AGPL-3.0-or-later](https://img.shields.io/badge/licence-AGPL--3.0--or--later-blue)](LICENSE)
[![GitHub release](https://img.shields.io/github/v/release/nexthostingdotnet/mailarchiv)](https://github.com/nexthostingdotnet/mailarchiv/releases)
[![Nextcloud 34–35](https://img.shields.io/badge/Nextcloud-34%E2%80%9335-0082c9)](https://apps.nextcloud.com/apps/mailarchiv)

- App Store: https://apps.nextcloud.com/apps/mailarchiv
- Website: https://nexthosting.net/en/apps/mail-archive
- Licence: AGPL-3.0-or-later
- Nextcloud: 34–35
- The free version sends nothing to us ([what the licence check sends](#what-the-licence-check-sends)).

App for Nextcloud by Nexthosting (nexthosting.net).

## Free and Plus

The free features work without any connection to Nexthosting. Plus is a paid subscription and is unlocked
with a key (Administration settings → Mail Archive → Plus). A 30-day trial can be started there as well.

The free version archives one mailbox via IMAP with password. Signing in with Google or Microsoft (Gmail, Google
Workspace, Microsoft 365, also the Microsoft 365 app access) is part of Plus since 0.8.0. Mailboxes that used such a
sign-in before 0.8.0 keep working without Plus. When Plus ends, retrieval of the other Google and Microsoft mailboxes
pauses; nothing is deleted, and retrieval resumes when Plus is active again. Step-by-step guides:
[Gmail and Google Workspace](https://nexthosting.net/en/blog/gmail-google-workspace-mailarchiv-verbinden),
[Microsoft 365 and Outlook](https://nexthosting.net/en/blog/microsoft-365-outlook-mailarchiv-verbinden).

### What the licence check sends

Without a key and without a trial this app sends nothing to us. With a key or trial it checks once a day with
lizenz.nexthosting.net (server in Germany) and sends only the key, a non-reversible identifier of this Nextcloud,
the address of this Nextcloud (host and path, in plain text, shown in your customer account), the app and Nextcloud
versions and a random number. The web server log keeps the IP address shortened for at most 7 days; the licence
database stores only a checksum of the shortened network (at most 30 days, for trials 12 months). When the trial starts it additionally sends a hash of the
address only. The licence check never sends: content, files, user names, email addresses, user counts. If our server cannot be reached,
Plus keeps working for 14 days. If Plus ends, all data stays readable and exportable.

### File archive add-on

An optional add-on to Plus (50, 250 or 1,000 GB) for receipts, contracts, e-invoices and business letters. Files are
stored in the app's own storage, protected against unnoticed changes: each file gets an entry in the signed log chain,
a daily check compares checksums and the log in both directions. Files arrive by upload, from input folders, through a
Flow rule ("Store in file archive", by tag, type or folder) or with `occ mailarchiv:datei-ablegen`. Search, export
(ZIP with checksums, log and anchor receipts) and auditor access work like for mail. Retention periods per type are
shown with each file; files are not deleted automatically. A file can be deleted on request with a reason and the
approval of a second archive administrator (not while a legal hold is active); the log keeps the checksum. It supports you with retention obligations (for example
under GoBD) but does not replace your own procedure documentation.

**What the timestamp anchor sends:** once an hour when new files were added, and when an administrator chooses
"Anchor now": the hash of the log chain head, its sequence number, the number of files and their total size, together
with the fields of the licence check. No file names, no contents. It can be switched off in the settings.

**Backup and restore:** back up the database and the data directory together (database first, then data, with
maintenance mode on). After restoring an older backup, read the input folders in again ("Read in now"). The timestamp
service may then refuse a position of the log that was already anchored before the restore; the app shows
this as a note, the chain is not broken, and the next anchor is accepted again.

### Maintained content and timestamps (Plus)

With Plus the app fetches **retention class suggestions** for several countries (today Germany, Austria, Switzerland, each with its legal basis) from lizenz.nexthosting.net once a day. The requests use the same fields as the licence check plus the package name and the version the app already has. Each package is signed by Nexthosting; the app checks the signature, that the package is meant for this app, this Nextcloud and this key, and its form before it uses it, and keeps the last good package. If our server cannot be reached the stored package keeps working; if Plus ends the app goes back to its built-in content. Nothing you created (channels, classes, findings) is changed or removed. `occ mailarchiv:lizenz:inhalte` shows the state.

With Plus the daily seal of the archive log gets a **signed timestamp** from Nexthosting (can be switched off in the general settings of the app). For timestamps the app sends only the day, a running number and a hash value (SHA-256) of the log chain — never content, names or addresses — and stores the signed receipt next to the chain. If the server cannot be reached, the app retries for up to seven days.

### Diagnostic report and anonymous usage statistics

Both are in the administration settings of the app (Nextcloud administrators only).

- **Diagnostic report:** a text report for support with versions, settings, background jobs and recent errors of this
  app. Names, email and web addresses, paths, contents, passwords and keys are removed. It is only shown in the
  browser to copy or download; nothing is sent automatically.
- **Anonymous usage statistics:** off by default; nothing is sent unless an administrator switches it on. "Show
  example" shows the exact data. When on, at most once a week: a random identifier created only for this (not
  derived from this Nextcloud, its address or a key; renewable), app and version, main versions of Nextcloud and PHP,
  database type, default language, Plus yes/no, the number of users and of objects of the app only as a rough range
  (for example 11-50) and which functions are set up (yes/no). Our server does not store the IP address and deletes
  the data after 13 months. Switching off stops the sending at once and deletes the identifier.

## Disabling, upgrading and removing

Archived mails are subject to retention duties, so the app never deletes them on its own.

- **Disabling the app, or Nextcloud disabling it during an upgrade,** keeps everything: archived mails, the log and the
  stored access data (mailbox passwords, tokens from the sign-in with Microsoft or Google, client secrets and service
  account keys of the connections). The access data stays encrypted with the `secret` from config.php. When the app is
  enabled again, retrieval continues where it stopped.
- **Removing the access data** is a separate step:
  `occ mailarchiv:zugangsdaten-entfernen --ja-wirklich`. Archived mails stay. Afterwards nothing is retrieved until the
  passwords are entered again and the sign-ins are repeated; the mailbox page (Administration settings → Mail Archive)
  marks these mailboxes with "Access data missing", and administrators get a notification at the next retrieval.
- **Deleting the whole archive** irreversibly (refused while a legal hold is active):
  `occ mailarchiv:alles-loeschen --ja-wirklich`.

## Development

```
npm ci && npm run build        # frontend
composer install               # PHP tools (psalm, php-cs-fixer, phpunit in vendor-bin/)
composer test:unit && composer psalm && composer cs:check
npm run lint && npm run typecheck && npm test
```

Support: support@nexthosting.net
