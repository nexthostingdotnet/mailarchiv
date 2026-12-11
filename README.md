<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
# Mail Archive

Archive mailboxes in your Nextcloud for retention requirements

App for Nextcloud by Nexthosting (nexthosting.net). Licence: AGPL-3.0-or-later.

## Free and Plus

The free features work without any connection to Nexthosting. Plus is a paid subscription and is unlocked
with a key (Administration settings → Mail Archive → Plus). A 30-day trial can be started there as well.

### What the licence check sends

Without a key and without a trial this app sends nothing to us. With a key or trial it checks once a day with
lizenz.nexthosting.net (server in Germany) and sends only the key, a non-reversible identifier of this Nextcloud,
the address of this Nextcloud (host and path, in plain text, shown in your customer account), the app and Nextcloud
versions and a random number. The web server log keeps the IP address shortened for at most 7 days; the licence
database stores only a checksum of the shortened network (at most 30 days, for trials 12 months). When the trial starts it additionally sends a hash of the
address only. The licence check never sends: content, files, user names, email addresses, user counts. If our server cannot be reached,
Plus keeps working for 14 days. If Plus ends, all data stays readable and exportable.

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
