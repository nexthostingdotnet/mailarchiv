# Changelog

## 0.9.0 – 2026-12-21

- Plus: every daily seal also gets an independent timestamp under RFC 3161. Only the hash of the seal is sent (with a nonce), never any content. The app checks each answer before storing it: signature, chain to the root certificate, certificate purpose “timestamping”, hash, nonce and time.
- The Integrity page shows the timestamp per day with time and serial number; the integrity check verifies the stored timestamps again.
- Default authority is timestamp.nexthosting.net (electronic timestamps, not qualified under eIDAS). Administrators can enter their own timestamp authority with its root certificate, for example a qualified trust service provider, or switch timestamps off.
- Missing timestamps of the last seven days are fetched again automatically, at most eight requests a day.
- The audit export and the file archive export contain the timestamps (.tsr), the stamped hashes, the root certificates and a short guide for checking them with `openssl ts -verify`.
- The integrity check also notices a deleted or replaced timestamp, and names the seals affected. Timestamps stay valid after the certificate of the authority has expired: what counts is the time of the timestamp.
- Audit export button in the archive (Plus) for administrators and during revision access. The export contains the log of who opened a mail, so people who only read their own mailbox no longer get it.

### Security

- Auditor access: a limit to certain email addresses was ignored, the auditor could read all mails of all mailboxes. The limit now works. Accesses created before this version keep the wider scope: please block them and create new ones. The list now shows the scope of every access and every revision request.

### Fixed

- Daily seals were never created on servers with a maintenance window (`maintenance_window_start`). A missed seal is now made up the next day.
- Without Plus, saving the settings page failed with "Needs Plus (timestamp anchor)".
- "Retrieve now" reported success when the mail server had rejected the login. Error messages in the mailbox dialog are now scrolled into view, and many internal codes now have readable texts.
- Links to the Gmail and Microsoft guides were unreadable. Areas that can be opened show an arrow again.
- "Delete after days" is only shown for journal mailboxes. It never had an effect on others.
- Saved searches lost their date range.
- Mails without a valid multipart boundary looked empty and could not be found; their content is now shown and indexed as text. For mails already archived, run `occ mailarchiv:index --neu` once. Null bytes in a subject no longer cause false alarms on PostgreSQL.
- Importing an .mbox file with extremely long lines no longer uses up the memory.
- The back button returns from a mail to the list. Reloading the administration stays on the selected area. Auditor access: long subjects no longer break the page, and on phones an opened mail replaces the list.
- Blocked address ranges for mail servers extended (IPv4-compatible IPv6, local NAT64, site-local).

## 0.8.2 – 2026-12-21

- App store description: connecting Gmail / Google Workspace and Outlook in Microsoft 365 or Outlook.com is now described at the top, with links to the step-by-step guides, and what is free (IMAP with password) and what is Plus (sign-in with Google or Microsoft).
- New store screenshot: a connected mailbox with "Last retrieved" and the dialog with "Sign in with Google" and "Sign in with Microsoft". New text on the store tile.
- No change to how the app works.

## 0.8.1 – 2026-12-21

- Archive start page for administrators: if mailboxes are connected but none is shared with you, it now says "Mailbox connected, but not shared with you yet" with a button "Set up access" instead of "No mailbox connected yet". Only the number of mailboxes is sent for this, and only to administrators.
- Mailbox dialog: if nobody is listed under "Who may read it", a clear warning explains that nobody sees the mails in the archive until people or groups are added. Saving still works and shows the same warning. The field is deliberately not filled with your own account: connecting a mailbox does not mean you may read it.

## 0.8.0 – 2026-12-20

- Sign-in with Google or Microsoft is now part of Plus: "Sign in with Google" and "Sign in with Microsoft" in the mailbox dialog, and the Microsoft 365 app access. The free version archives one mailbox via IMAP with password; the Google service account stays a Plus function as before. The server checks this for creating and changing mailboxes, for the sign-in and for every retrieval.
- Mailboxes that already used a Google or Microsoft sign-in before this update keep working without Plus, including signing in again.
- When Plus ends, retrieval of the other Google and Microsoft mailboxes pauses with a clear note at the mailbox and a notification to the archive administrators. Nothing is deleted, and archived mails stay readable. When Plus is active again, retrieval resumes by itself. Paused mailboxes do not take the free mailbox place.
- New mailbox with Google or Microsoft: "Save and sign in" saves the mailbox and goes straight to the provider's sign-in page.
- If the provider no longer accepts the sign-in (expired or revoked), the mailbox shows "Sign-in expired or revoked" with a button "Sign in again", and archive administrators get a Nextcloud notification. The notification disappears after signing in again.
- Every mailbox shows "Last retrieved" (last successful retrieval) and "Next retrieval".
- The redirect URI of your Nextcloud is shown in the mailbox dialog and above the connections, with a "Copy" button and links to step-by-step guides for Google and Microsoft.

## 0.7.1 – 2026-12-20

- After starting the free trial (or entering a key or changing the plan) the administration updates by itself: the mailbox count, "Only for imports (Plus)" and other Plus choices unlock without reloading the page.
- First visit as an administrator without a mailbox: instead of the locked file archive you now see "No mailbox connected yet" with the button "Connect first mailbox". Users without access are told who can give it to them. The search and filter bar only appears once there is something to search, and the file archive only invites uploads when uploading is available.
- Import: a finished import no longer shows "done (0 %)". Progress counts messages; while the total is unknown it says "1 message processed", and a finished import shows "added, already archived, skipped". A percentage appears only when both numbers use the same unit.
- Mailbox dialog on narrow screens: shorter field names ("Delete after days", "Who may read it") with help text below that wraps, including an example for reading permissions.

## 0.7.0 – 2026-12-19

- Start page (administrators only): after a few days of real use the app may show one quiet card offering the free 30-day trial of Plus, and later one asking for an honest rating in the Nextcloud App Store. At most one card per page view, each with "Later" and "Don't show again". No notification, no pop-up. They can be switched off on the Plus page ("Hints in this app (trial, rating)").
- Plus hints at locked functions: administrators get a link straight to the trial button of the Plus page; other users are asked to contact their administrator.
- Plus page: a line "In the trial: …" says what the trial includes, and a link "What has changed?" leads to the list of maintained content changes (CHANGELOG-INHALTE.md).
- README and App Store description: store link, website, licence and supported Nextcloud versions at the top.

## 0.6.2 – 2026-12-18

- Plus page: the result of an action (for example starting the trial) appears right below the status, no longer at the bottom of the page.
- Plus page: a free trial can be paused at most 5 times. The dialog for removing the key says so, and after the 5th time the page explains why the trial cannot be continued again.

## 0.6.1 – 2026-12-18

- Plus page: if you remove the key of a running free trial, you can continue the trial on the same Nextcloud until its original end date (button "Continue free trial"). The confirmation dialog says so.
- Plus page: when the free trial has already been used, the page says so and shows "Buy Plus" instead of the trial button.
- Plus page: the links "Buy Plus" and "Prices and plans" open the right shop page. The message after too many attempts no longer says "wait a minute".

## 0.6.0 – 2026-12-11

- New: file archive for receipts, contracts, e-invoices (XRechnung, ZUGFeRD), business letters and annual accounts, as a Plus add-on (50, 250 or 1,000 GB). Files are copied into the app's own storage and protected against unnoticed changes: every file gets an entry in the signed log chain, and the daily check reports changed, missing or added files. Files are not deleted automatically; a deletion needs a reason and the approval of a second person, and is blocked while a legal hold is active. It supports you with retention duties (for example GoBD); it does not replace your own procedure documentation.
- Files arrive by upload on the new page "Documents", from input folders that the administrator sets per user, from a Nextcloud Flow rule ("Store in file archive", e.g. for a tag) or with `occ mailarchiv:datei-ablegen`. The type (receipt, e-invoice, …) is detected or chosen; the retention period follows the type and can be set per type.
- Timestamp anchor for the file archive: at most once per hour the head of the log chain, the number of archived files and their total size are confirmed and signed by lizenz.nexthosting.net (no names, no contents). After restoring an older backup the server keeps the earlier confirmation; the app shows this as "entries after the backup are missing", not as a broken chain.
- Search by text, type, source and date, download of the original, checksum check per file and for all files, ZIP export with checksums and anchor receipts (`occ mailarchiv:datei-export` works without Plus).
- Auditor access can include the file archive (read, download, export, each access logged).
- Files from input folders or rules that cannot be archived (too large, empty, unreadable) are listed in the administration, and administrators get a notification.
- The timestamp of a file anchor is always read from the signed receipt. The timestamp service only anchors the current day and each position of the log once, so a rewritten log cannot be backdated. A receipt with an unknown key or a test key counts as a deviation.
- Reading, checking and exporting archived files never needs Plus. Database migration Version1006.
- The external timestamp anchor for the daily seal (Plus) now uses the shared license package and works with the license server; until now no anchor could be fetched. Seals of the last seven days without an anchor (server unreachable, Plus added later) are anchored afterwards; this is logged. Receipts are only accepted from the built-in anchor keys, the configuration setting `mailarchiv.test_anker` is gone. A receipt with an unknown key, or one issued long after its day, counts as a deviation. The page "Integrity" says when the last timestamp could not be fetched.
- Plus: retention class suggestions for several countries (Germany, Austria, Switzerland) with legal basis, kept up to date by Nexthosting. Without Plus the built-in German suggestion stays; existing classes never change.
- The Plus page lists the maintained content packages with their state and has an "Update now" button; the box "What this app sends to us" names the extra values sent for content packages and timestamps.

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
