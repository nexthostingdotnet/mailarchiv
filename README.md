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
address only. Never sent: content, files, user names, email addresses, user counts. If our server cannot be reached,
Plus keeps working for 14 days. If Plus ends, all data stays readable and exportable.

## Development

```
npm ci && npm run build        # frontend
composer install               # PHP tools (psalm, php-cs-fixer, phpunit in vendor-bin/)
composer test:unit && composer psalm && composer cs:check
npm run lint && npm run typecheck && npm test
```

Support: support@nexthosting.net
