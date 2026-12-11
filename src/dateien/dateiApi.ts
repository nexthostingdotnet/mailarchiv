// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Dateiarchiv: Aufrufe (lib/Controller/DateiController.php, DateiVerwaltungController.php, PrueferController.php),
// Typen und Anzeige-Texte. Nutzer- und Prüferseiten nutzen Frontpage-Routen (/apps/mailarchiv/…), die Verwaltung OCS.
import type { Art } from './arten.ts'

import axios, { isAxiosError } from '@nextcloud/axios'
import { t } from '@nextcloud/l10n'
import { ApiFehler, appUrl } from '../api.ts'

export type { Art } from './arten.ts'
export { ARTEN, artName, quelleName } from './arten.ts'

export interface DateiKurz {
	id: number
	name: string
	mime: string
	art: Art
	groesse: number
	archiviert_am: number
	frist_bis: number | null
	quelle: string
	sha256: string
}

export interface DateiSeite {
	treffer: DateiKurz[]
	gesamt: number
	weiter: boolean
}

export interface DateiVoll extends DateiKurz {
	herkunft: string | null
	nutzer?: string
	seq: number
	eintrag: { seq: number, zeit: number, hash: string, echt: boolean } | null
	/** Zeit aus der geprüften Quittung; null, wenn sie nicht passt (gueltig = false) */
	anker: { tag: string, seq: number, zeit: number | null, kopf_hash: string, gueltig: boolean } | null
	geprueft_am: number | null
	pruefung_abweichung: boolean
}

export interface DateiStart {
	zugriff: boolean
	plus?: boolean
	kontingent?: number | null
	dateien?: number
	bytes?: number
	arten?: Art[]
	anker?: { zeit: number | null, seq: number, dateien: number } | null
	test?: boolean
}

export interface DateiFilter {
	q: string
	art: Art | ''
	quelle: string
	von: string
	bis: string
}

export const LEERER_FILTER: DateiFilter = { q: '', art: '', quelle: '', von: '', bis: '' }

export interface HochladeErgebnis {
	name: string
	id?: number
	neu?: boolean
	art?: Art
	fehler?: string
}

/** Leere Werte weglassen (Datumsangaben bleiben JJJJ-MM-TT, der Server rechnet in UTC-Tagen). */
export function dateiFilterFuerApi(f: DateiFilter): Record<string, string> {
	const aus: Record<string, string> = {}
	for (const [k, v] of Object.entries(f)) {
		if (typeof v === 'string' && v.trim() !== '') {
			aus[k] = v.trim()
		}
	}
	return aus
}

function fehlerAus(e: unknown): ApiFehler {
	if (isAxiosError(e)) {
		const d = e.response?.data ?? {}
		const code = typeof d?.fehler === 'string' ? d.fehler : (e.response?.status === 404 ? 'nicht_gefunden' : 'netz')
		return new ApiFehler(code, e.response?.status ?? 0, typeof d?.funktion === 'string' ? d.funktion : null)
	}
	return new ApiFehler('netz', 0)
}

/** JSON-Aufruf einer Frontpage-Route der App (CSRF-Token schickt @nextcloud/axios mit). */
export async function seitenApi<T>(methode: 'get' | 'post', pfad: string, daten?: Record<string, unknown> | FormData): Promise<T> {
	try {
		const url = appUrl(pfad)
		const r = methode === 'get' ? await axios.get(url, { params: daten }) : await axios.post(url, daten ?? {})
		return r.data as T
	} catch (e) {
		throw fehlerAus(e)
	}
}

/** Text zu einem Fehlercode beim Ablegen einer Datei. */
export function ablageFehlerText(code: string): string {
	const texte: Record<string, () => string> = {
		plus_noetig: () => t('mailarchiv', 'The file archive add-on is not active.'),
		kontingent: () => t('mailarchiv', 'The storage of your file archive plan is used up.'),
		zu_gross: () => t('mailarchiv', 'The file is larger than allowed.'),
		leer: () => t('mailarchiv', 'Empty files are not archived.'),
		nicht_lesbar: () => t('mailarchiv', 'The file could not be read.'),
		speicher: () => t('mailarchiv', 'The file could not be stored.'),
		keine_datei: () => t('mailarchiv', 'No file was received.'),
	}
	return texte[code] ? texte[code]() : t('mailarchiv', 'Error: {code}', { code })
}

/** Gründe, aus denen der Zeitanker-Dienst einen Datei-Anker ablehnt (Hinweis in der Verwaltung). */
export function ankerHinweisText(grund: string): string {
	const texte: Record<string, () => string> = {
		anker_vergeben: () => t('mailarchiv', 'The timestamp service already issued an anchor for this position of the log. This happens after restoring an older backup: entries made after that backup are missing here. New entries are anchored again as usual.'),
		kontingent: () => t('mailarchiv', 'The archived files exceed the storage of your plan. Choose a larger file archive plan; new files are not anchored until then.'),
		falsche_app: () => t('mailarchiv', 'Your key does not include the file archive add-on.'),
	}
	return texte[grund] ? texte[grund]() : t('mailarchiv', 'The timestamp service refused the anchor ({grund}).', { grund })
}
