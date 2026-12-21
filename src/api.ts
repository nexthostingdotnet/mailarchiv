// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Aufrufe der OCS-API der App (lib/Controller/ArchivApiController.php, VerwaltungController.php).
// @nextcloud/axios schickt das CSRF-Token selbst mit. Aktionen, die der Server mit PasswordConfirmationRequired
// schützt, fragen vorher nach dem Passwort (Nextcloud-Dialog).
import axios, { isAxiosError } from '@nextcloud/axios'
import { confirmPassword } from '@nextcloud/password-confirmation'
import { generateOcsUrl, generateUrl } from '@nextcloud/router'

export const APP = 'mailarchiv'

/** Fehler der API mit festem Code (z. B. plus_noetig, paket_voll, nicht_gefunden). */
export class ApiFehler extends Error {

	code: string
	status: number
	funktion: string | null
	server: string | null

	constructor(code: string, status: number, funktion: string | null = null, server: string | null = null) {
		super(code)
		this.code = code
		this.status = status
		this.funktion = funktion
		this.server = server
	}

}

function ocs(pfad: string): string {
	return generateOcsUrl('/apps/mailarchiv/api/v1/' + pfad)
}

function fehlerAus(e: unknown): ApiFehler {
	if (isAxiosError(e)) {
		const d = e.response?.data?.ocs?.data ?? e.response?.data ?? {}
		const code = typeof d?.fehler === 'string' ? d.fehler : (({ 404: 'nicht_gefunden', 429: 'gedrosselt' } as Record<number, string>)[e.response?.status ?? 0] ?? 'netz')
		return new ApiFehler(code, e.response?.status ?? 0, typeof d?.funktion === 'string' ? d.funktion : null, typeof d?.server === 'string' ? d.server : null)
	}
	return new ApiFehler('netz', 0)
}

type Methode = 'get' | 'post' | 'put' | 'delete'

/** OCS-Aufruf; liefert ocs.data. passwort: vorher Passwort bestätigen lassen. */
export async function api<T = unknown>(methode: Methode, pfad: string, daten?: Record<string, unknown>, passwort = false): Promise<T> {
	if (passwort) {
		await confirmPassword()
	}
	try {
		const url = ocs(pfad)
		const r = methode === 'get' || methode === 'delete'
			? await axios[methode](url, { params: daten })
			: await axios[methode](url, daten ?? {})
		return r.data.ocs.data as T
	} catch (e) {
		throw fehlerAus(e)
	}
}

/** Adresse einer Seite oder eines Downloads der App (Frontpage-Routen). */
export function appUrl(pfad: string, parameter: Record<string, string | number | null | undefined> = {}): string {
	const q = Object.entries(parameter).filter(([, v]) => v !== null && v !== undefined && v !== '')
		.map(([k, v]) => encodeURIComponent(k) + '=' + encodeURIComponent(String(v))).join('&')
	return generateUrl('/apps/mailarchiv' + pfad) + (q ? '?' + q : '')
}

/**
 * Anmeldung beim Anbieter (Microsoft/Google) für ein Postfach beginnen: POST mit Requesttoken (@nextcloud/axios),
 * liefert die Anmeldeadresse beim Anbieter. Nur https-Adressen werden angenommen.
 */
export async function oauthStart(postfachId: number): Promise<string> {
	try {
		const r = await axios.post(appUrl('/oauth/' + postfachId + '/start'))
		const adresse: unknown = r.data?.adresse
		if (typeof adresse !== 'string' || !adresse.startsWith('https://')) {
			throw new ApiFehler('oauth_start', r.status)
		}
		return adresse
	} catch (e) {
		throw e instanceof ApiFehler ? e : fehlerAus(e)
	}
}

/**
 * Download per Formular-POST (Export, Vorlagen, Protokoll-CSV): Der Browser lädt die Datei selbst herunter,
 * große ZIPs werden gestreamt statt im Speicher gehalten. Das requesttoken schützt vor CSRF.
 */
export function formularSenden(pfad: string, felder: Record<string, string>): void {
	const f = document.createElement('form')
	f.method = 'POST'
	f.action = appUrl(pfad)
	f.style.display = 'none'
	const alle = { ...felder, requesttoken: (window as unknown as { OC?: { requestToken?: string } }).OC?.requestToken ?? document.head.dataset.requesttoken ?? '' }
	for (const [k, v] of Object.entries(alle)) {
		const i = document.createElement('input')
		i.type = 'hidden'
		i.name = k
		i.value = v
		f.appendChild(i)
	}
	document.body.appendChild(f)
	f.submit()
	f.remove()
}

// ----- Typen der Archiv-API -----

export interface Treffer {
	id: number
	datum: number
	absender: string
	absender_name: string
	betreff: string
	empfaenger: string
	anhaenge: number
	groesse: number
	halt: boolean
	frist_bis: number | null
	journal: boolean
}

export interface TrefferSeite {
	treffer: Treffer[]
	gesamt: number
	weiter: boolean
}

export interface Adresse {
	name: string
	adresse: string
}

export interface MailVoll {
	id: number
	sha256: string
	groesse: number
	betreff: string
	message_id: string | null
	datum: number
	von: Adresse | null
	an: Adresse[]
	cc: Adresse[]
	bcc: Adresse[]
	umschlag: string[]
	text: string
	html: string | null
	blockiert: number
	anhaenge: { nr: number, name: string, typ: string, groesse: number }[]
	kopfzeilen: { name: string, wert: string }[]
	archiviert_am: number
	frist_bis: number | null
	klasse_id: number | null
	halt: boolean
	journal: boolean
	importiert: boolean
	zu_gross: boolean
	postfaecher?: { id: number, name: string }[]
}

export interface Filter {
	q?: string
	postfach?: number | ''
	ordner?: number | ''
	richtung?: '' | 'ein' | 'aus'
	von?: string
	bis?: string
	anhang?: boolean
	klasse?: number | ''
	absender?: string
	empfaenger?: string
}

export interface PostfachKurz {
	id: number
	name: string
	adresse: string
	art: string
	ordner: { id: number, name: string }[]
}

export interface Einsicht {
	id: number
	antragsteller: string
	antragsteller_name?: string | null
	grund: string
	filter: Record<string, unknown>
	tage: number
	zustand: string
	freigabe_von: string | null
	freigabe_von_name?: string | null
	erstellt: number
	gueltig_bis: number | null
}

export interface Start {
	postfaecher: PostfachKurz[]
	journal: boolean
	klassen: { id: number, name: string }[]
	suchen: { id: number, name: string, abfrage: Filter }[]
	einsichten: Einsicht[]
	revisor: boolean
	verwalter: boolean
	/** Nur für Verwalter: Anzahl aller angebundenen Postfächer (sonst null) */
	postfaecher_gesamt: number | null
	plus: { anhang_volltext: boolean, revision: boolean, fristen: boolean, pruefexport: boolean }
}

/** Filter für die API: leere Werte weglassen, Datum (YYYY-MM-DD) in Unix-Sekunden (UTC-Tagesgrenzen). */
export function filterFuerApi(f: Filter): Record<string, string | number> {
	const aus: Record<string, string | number> = {}
	for (const [k, v] of Object.entries(f)) {
		if (v === '' || v === undefined || v === null || v === false) {
			continue
		}
		if (k === 'von' || k === 'bis') {
			const ms = Date.parse(String(v) + (k === 'von' ? 'T00:00:00' : 'T23:59:59'))
			if (!Number.isNaN(ms)) {
				aus[k] = Math.floor(ms / 1000)
			}
			continue
		}
		aus[k] = v === true ? 1 : (v as string | number)
	}
	return aus
}

/** Filter zum Speichern als Suche: so, wie er in der Maske steht (Datum als YYYY-MM-DD), ohne leere Felder. */
export function filterZumSpeichern(f: Filter): Filter {
	return Object.fromEntries(Object.entries(f).filter(([, v]) => v !== '' && v !== undefined && v !== null && v !== false))
}

/**
 * Gespeicherte Suche zurück in die Maske. Bis 0.8.2 lagen Datumsgrenzen als Unix-Sekunden in der Suche; das Datumsfeld
 * nahm sie nicht an, und die Suche lief dann ohne Zeitraum.
 */
export function filterAusSuche(f: Filter): Filter {
	const tag = (w: unknown): string => {
		if (typeof w !== 'number') {
			return typeof w === 'string' ? w : ''
		}
		const d = new Date(w * 1000)
		return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0')
	}
	return { ...f, von: tag(f.von), bis: tag(f.bis), anhang: Boolean(f.anhang) }
}
