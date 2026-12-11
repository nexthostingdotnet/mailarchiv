# Changelog

## 0.5.0 – 2026-12-11

- New: diagnostic report under Administration settings → Mail Archive → Plus. It collects versions, settings and counts for support, never mail contents, addresses or keys, and is only shown to you. Nothing is sent automatically.
- New: anonymous usage statistics, off by default. When an administrator switches them on, the app sends version numbers and rounded counts once a week (no mails, no addresses, no IP address stored).
- Daily seal dates and search results follow the user's language, access requests show display names.

## 0.4.3 – 2026-12-11

- Security review 6: disabling the app, or Nextcloud disabling it during an upgrade, no longer removes the stored access data (passwords, tokens, client secrets, service account keys). They stay encrypted and retrieval continues after enabling the app again. New command `occ mailarchiv:zugangsdaten-entfernen --ja-wirklich` removes them; mailboxes without access data are marked on the mailbox page and reported at once.
- Every new message on the server is downloaded and its checksum decides whether it is already archived. Message-ID, arrival time and size alone no longer count as "already archived", so a second mail with the same Message-ID, size and arrival second but other content is archived as well. Only after the server renumbered a folder (UIDVALIDITY) a known message is recognised by these values, once per earlier occurrence.
- Date, subject and sender of a mail are always taken from the archived file when indexing. Before deleting while a legal hold by date, address or search word is active, they are restored from the file; a changed date or subject blocks that deletion and is reported.
- Signing in with Microsoft or Google starts with a POST request protected by the request token instead of a link.
- The HTML cleaner removes `@import` and `@font-face` until nothing is left.

## 0.4.2 – 2026-12-10

- Security review 5: the initial signing of existing log entries runs once and never again. A signed marker outside the database (app data) records how far entries are signed; clearing signatures in the database or re-running the migration signs nothing. Database migration Version1005; Version1004 only adds the column.
- New command `occ mailarchiv:signieren`: finishes an interrupted initial signing once the chain is intact. `--alles-neu` re-signs after a changed `secret` or a restored backup, only if the chain is intact, matches the high-water mark and nothing unsigned follows; this is logged.
- Deleting no longer relies on unsigned tables: the file follows from the checksum, legal holds, archiving time, arrival and mailboxes are checked against their signed log entries, and a retention period is never shorter than one that was ever logged. Any mismatch blocks every deletion and is reported (`loeschen_gesperrt`).
- Every deletion run first checks the whole chain with signatures, the high-water mark and the holds. If there is not enough time in the web interface, the job or `occ` deletes later (`loeschen_spaeter`).
- The high-water mark is written at the end of every operation that wrote to the log, so a cut-off chain end is noticed at once.
- Name and reason of a legal hold are only shown to full administrators and to whoever created it.

## 0.4.1 – 2026-12-10

- Security review 4: every log entry is signed with a key derived from `secret` in config.php. Someone who can only write to the database can no longer append a matching entry or recompute the chain from some point on. Back up config.php together with the database (the encrypted mailbox passwords need it, too).
- An interrupted deletion is only completed within 24 hours, and only after checking everything again: legal hold, index, the expired and logged retention period, and for single deletions the approval by a second person. Otherwise it is undone, logged and reported; the file stays.
- The daily check takes its starting point from the last signed check entry instead of the app configuration, and a check with more than 100 errors no longer counts as complete. "Check everything now" in the web interface works within a time limit and continues in the background.
- A shortened or wiped log chain is detected through a signed high-water mark outside the database; seal rows must match their signed log entries. After restoring an older backup: `occ mailarchiv:pruefen --hochwasser-neu`.
- Search words and addresses of legal holds, auditor accesses and inspections are hidden from delegated administrators in the lists as well.
- The MIME parser limits how much it copies for deeply nested mails.
- Database migration Version1004: checks the whole chain first, then signs the existing entries and takes over older data (in pages, retention period and log entry together). If the chain was already broken before the update, nothing is signed or taken over and administrators are notified.

## 0.4.0 – 2026-12-10

First version meant for customers; nothing before it was shipped. Updating from a test installation with 0.2.0/0.3.0 adds every older mail to the log once ("bestand_uebernommen"), never shortens a retention period, records whether a mail was imported and binds stored mailbox passwords to their current server – so mailboxes keep working without entering the password again. Check after the update who may read which mailbox: assignments made before 0.3.0 stay as they are.

- Security review 3: the daily check verifies the whole log chain (in parts, continued the next day) instead of only new entries; a rewritten old entry no longer goes unnoticed. Deleting checks the link to the next entry, too.
- The comparison of log and mail table runs in windows with little memory and continues the next day; administrators are told when a full check has not finished for a week.
- Mails that cannot be indexed are retried later (four rounds), shown in the overview and reported; a single one can still be deleted with a deletion request.
- Only full administrators grant read access, journal addresses, the time anchor switch and auditor exceptions. Assignment notices replace each other instead of piling up.
- Search words and filters in the log are shown to full administrators only. A legal hold by time range also covers mails whose arrival or archiving falls into the range.
- Deleting writes the log entry first; an interrupted deletion is completed by the next check. A deleted reviser group is cleared from the settings. Another server with the same user name counts as another mailbox. Database migration Version1003 (index retries).

## 0.3.0 – 2026-12-10

- Security review 2: mailbox password bound to server, port, method and user; OAuth tokens only go to the Microsoft and Google IMAP servers.
- Integrity check now compares the log with the mail table in both directions; retention counts from arrival in the archive; mails that are not fully indexed are never deleted.
- Delegated administrators cannot grant access to themselves or their own groups; lifting a legal hold, deletion requests and auditor access need two different people.
- Exports and searches by auditors are logged; deleted users and groups lose their access.
- Stricter IMAP limits (line, response, literal size) and more blocked address ranges.
- Texts: "protected against unnoticed changes" instead of "immutable". Database migration Version1002.

## 0.2.0 – 2026-12-10

- Mail archive protected against unnoticed changes: every mail stored once as .eml (SHA-256), log as hash chain with daily seal, rolling integrity check.
- IMAP retrieval (TLS only, protection against internal targets), Microsoft 365 and Google sign-in per mailbox, search with word index, export as ZIP with checksums, import of .eml/.mbox/.zip.
- Plus: more mailboxes (packages 9 to 250), journal, full-text search in attachments, retention deadlines with deletion runs, auditor access, Google service account.
- Settings can be delegated; allowing mail servers in local networks stays with full administrators.
- License: daily check, 14 days grace without server contact, data stays readable and exportable after Plus ends.

## 0.1.0 – 2026-12-10

- Skeleton: admin section, settings page, build and test setup.
