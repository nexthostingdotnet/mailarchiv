// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Anzeige-Helfer: Größen, Datumsangaben, Fehlercodes der API als Text.
import { getCanonicalLocale, t } from '@nextcloud/l10n'
import { ApiFehler } from './api.ts'

export function groesse(bytes: number): string {
	const e = ['B', 'KB', 'MB', 'GB', 'TB']
	let w = bytes
	let i = 0
	while (w >= 1024 && i < e.length - 1) {
		w /= 1024
		i++
	}
	return new Intl.NumberFormat(getCanonicalLocale(), { maximumFractionDigits: i === 0 ? 0 : 1 }).format(w) + ' ' + e[i]
}

export function zahl(n: number): string {
	return new Intl.NumberFormat(getCanonicalLocale()).format(n)
}

/** Unix-Sekunden als Datum (ohne Uhrzeit). */
export function datum(s: number | null | undefined): string {
	if (!s) {
		return '–'
	}
	return new Intl.DateTimeFormat(getCanonicalLocale(), { dateStyle: 'medium' }).format(new Date(s * 1000))
}

/** Tag „JJJJ-MM-TT“ (z. B. der Tag eines Siegels) als Datum in der Sprache des Nutzers; Unlesbares bleibt, wie es ist. */
export function tagDatum(tag: string | null | undefined): string {
	if (!tag) {
		return '–'
	}
	const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(tag)
	if (m === null) {
		return tag
	}
	const d = new Date(Date.UTC(Number(m[1]), Number(m[2]) - 1, Number(m[3])))
	if (d.getUTCMonth() !== Number(m[2]) - 1) {
		return tag
	}
	return new Intl.DateTimeFormat(getCanonicalLocale(), { dateStyle: 'medium', timeZone: 'UTC' }).format(d)
}

/** Unix-Sekunden als Datum mit Uhrzeit. */
export function datumZeit(s: number | null | undefined): string {
	if (!s) {
		return '–'
	}
	return new Intl.DateTimeFormat(getCanonicalLocale(), { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(s * 1000))
}

/** Speicherkontingente so, wie sie verkauft werden: dezimal (1 GB = 1 000 000 000 Bytes). */
export function groesseDezimal(bytes: number): string {
	const e = ['B', 'KB', 'MB', 'GB', 'TB']
	let w = bytes
	let i = 0
	while (w >= 1000 && i < e.length - 1) {
		w /= 1000
		i++
	}
	return new Intl.NumberFormat(getCanonicalLocale(), { maximumFractionDigits: i === 0 ? 0 : 1 }).format(w) + ' ' + e[i]
}

/** Kurz für Listen: heute nur Uhrzeit, sonst Datum. */
export function listenDatum(s: number): string {
	const d = new Date(s * 1000)
	const heute = new Date()
	if (d.toDateString() === heute.toDateString()) {
		return new Intl.DateTimeFormat(getCanonicalLocale(), { timeStyle: 'short' }).format(d)
	}
	return new Intl.DateTimeFormat(getCanonicalLocale(), { dateStyle: 'short' }).format(d)
}

const PLUS_NAMEN: Record<string, () => string> = {
	postfaecher: () => t('mailarchiv', 'more mailboxes'),
	konto_anmeldung: () => t('mailarchiv', 'sign-in with Google or Microsoft'),
	google_dienstkonto: () => t('mailarchiv', 'Google service account'),
	journal: () => t('mailarchiv', 'journaling'),
	anhang_volltext: () => t('mailarchiv', 'search in attachments'),
	fristen: () => t('mailarchiv', 'retention classes'),
	halt: () => t('mailarchiv', 'legal hold'),
	pruefer: () => t('mailarchiv', 'auditor access'),
	pruefexport: () => t('mailarchiv', 'audit export'),
	revision: () => t('mailarchiv', 'revision access'),
	anker: () => t('mailarchiv', 'timestamp anchor'),
	zeitstempel: () => t('mailarchiv', 'RFC 3161 timestamps'),
	vorlagen: () => t('mailarchiv', 'document templates'),
	dateiarchiv: () => t('mailarchiv', 'file archive add-on'),
}

export function plusName(funktion: string | null): string {
	return funktion && PLUS_NAMEN[funktion] ? PLUS_NAMEN[funktion]() : t('mailarchiv', 'this function')
}

/** Text zu einem Fehler der API (Code aus ApiFehler). */
export function fehlerText(e: unknown): string {
	if (!(e instanceof ApiFehler)) {
		if (e instanceof Error && e.name === 'PasswordConfirmationCancelledError') {
			return t('mailarchiv', 'Password confirmation was cancelled.')
		}
		return t('mailarchiv', 'Something went wrong. Please try again.')
	}
	const texte: Record<string, () => string> = {
		plus_noetig: () => t('mailarchiv', 'This needs Plus ({funktion}).', { funktion: plusName(e.funktion) }),
		paket_voll: () => t('mailarchiv', 'All mailboxes of your plan are in use. Choose a larger plan or shut down a mailbox.'),
		nicht_gefunden: () => t('mailarchiv', 'Not found or no access.'),
		netz: () => t('mailarchiv', 'The server could not be reached.'),
		gedrosselt: () => t('mailarchiv', 'Too many attempts. Please wait a moment.'),
		intern: () => t('mailarchiv', 'Something went wrong. Please try again.'),
		laeuft_schon: () => t('mailarchiv', 'Retrieval of this mailbox is already running.'),
		nicht_aktiv: () => t('mailarchiv', 'This mailbox is paused or shut down.'),
		zeitueberschreitung: () => t('mailarchiv', 'The mail server did not answer in time.'),
		oauth_id: () => t('mailarchiv', 'First add a connection for this provider below the list.'),
		dateityp: () => t('mailarchiv', 'Only .eml, .mbox and .zip files can be imported.'),
		zip: () => t('mailarchiv', 'The ZIP file could not be opened. It may be damaged or encrypted.'),
		abgebrochen: () => t('mailarchiv', 'The import stopped several times and was given up. Please split the file or ask your administrator.'),
		postfach: () => t('mailarchiv', 'Please choose a mailbox that is not shut down.'),
		klasse_nur_verlaengern: () => t('mailarchiv', 'An existing retention class can only be extended. Its period cannot be shortened and its start cannot be changed.'),
		klasse_ungueltig: () => t('mailarchiv', 'Please enter a name and a period between 1 and 600 months.'),
		verbindung: () => t('mailarchiv', 'The mail server could not be reached.'),
		tls: () => t('mailarchiv', 'The secure connection to the mail server failed (certificate or TLS).'),
		unverschluesselt: () => t('mailarchiv', 'Unencrypted connections are not allowed.'),
		kein_starttls: () => t('mailarchiv', 'The mail server does not offer STARTTLS.'),
		anmeldung: () => t('mailarchiv', 'The mail server rejected the login.'),
		login_deaktiviert: () => t('mailarchiv', 'The mail server does not allow password login here.'),
		kein_passwort: () => t('mailarchiv', 'No password is stored for this mailbox, or server, port, method or user changed since it was entered. Please enter the password again.'),
		port: () => t('mailarchiv', 'This port is not allowed. Allowed are 993 and 143.'),
		host: () => t('mailarchiv', 'Please enter a valid server name.'),
		lokal: () => t('mailarchiv', 'Mail servers in local or private networks are blocked. An administrator can allow them in the settings.'),
		aufloesung: () => t('mailarchiv', 'The server name could not be resolved.'),
		nur_admin: () => t('mailarchiv', 'Only administrators can change this.'),
		passwort: () => t('mailarchiv', 'Please enter the password.'),
		passwort_neu: () => t('mailarchiv', 'The server, port, security or user name has changed. Please enter the password again.'),
		oauth_host: () => t('mailarchiv', 'This sign-in type only connects to the provider’s own mail server.'),
		admin_noetig: () => t('mailarchiv', 'One of the two people has to be an administrator.'),
		schon_beantragt: () => t('mailarchiv', 'Lifting has already been requested. A second person has to confirm it.'),
		loeschen_gesperrt: () => t('mailarchiv', 'Nothing was deleted: the integrity check found a deviation (see Integrity and log). Deletion stays blocked until it is resolved.'),
		loeschen_spaeter: () => t('mailarchiv', 'Nothing was deleted yet: the log could not be checked completely in time. Please try again later.'),
		identitaet: () => t('mailarchiv', 'This mailbox already has archived mails. For another account or another server, add a new mailbox.'),
		gruss: () => t('mailarchiv', 'The server does not answer like a mail server (IMAP).'),
		zu_gross: () => t('mailarchiv', 'The mail server sent more data than allowed.'),
		art: () => t('mailarchiv', 'Unknown type.'),
		adresse: () => t('mailarchiv', 'Please enter a valid email address.'),
		name: () => t('mailarchiv', 'Please enter a name.'),
		benutzer: () => t('mailarchiv', 'Please enter the user name for the mail server.'),
		grund: () => t('mailarchiv', 'Please enter a reason.'),
		geprueft_von: () => t('mailarchiv', 'Please enter who checked the deletion list.'),
		selbst: () => t('mailarchiv', 'A second person has to decide this.'),
		zugriff_unbekannt: () => t('mailarchiv', 'Unknown user or group.'),
		kennung: () => t('mailarchiv', 'Unknown user or invalid address.'),
		gruppe: () => t('mailarchiv', 'This group does not exist.'),
		siegel_empfaenger: () => t('mailarchiv', 'Please enter valid email addresses, separated by commas.'),
		in_benutzung: () => t('mailarchiv', 'This connection is still used by a mailbox.'),
		datei: () => t('mailarchiv', 'The file was not found in your files.'),
		kein_revisor: () => t('mailarchiv', 'Only members of the revision group can request access.'),
		anmeldung_noetig: () => t('mailarchiv', 'Sign in with the provider again for this mailbox.'),
		halt_aktiv: () => t('mailarchiv', 'A legal hold is active.'),
		antrag_offen: () => t('mailarchiv', 'A deletion request for this file is already open.'),
		unbekannt: () => t('mailarchiv', 'Not found.'),
		filter_leer: () => t('mailarchiv', 'Please limit the scope (addresses, mailboxes or period).'),
		name_grund: () => t('mailarchiv', 'Please enter a name and a reason.'),
		eingabe: () => t('mailarchiv', 'Please check your input.'),
		kein_export: () => t('mailarchiv', 'This access does not allow exports.'),
	}
	const f = texte[e.code]
	const text = f ? f() : t('mailarchiv', 'Error: {code}', { code: e.code })
	return e.server ? text + ' (' + e.server + ')' : text
}
