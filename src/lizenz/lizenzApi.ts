// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.5.1 – erzeugt aus pakete/lizenz/ui/lizenzApi.ts, nicht hier ändern (node ops/lizenz-kopieren.mjs)
//
// Aufrufe der Plus-Routen (lib/Controller/LizenzController.php). Alle Routen sind nur für Admins; @nextcloud/axios
// schickt das CSRF-Token selbst mit. Schreibende Aktionen fragen vorher nach dem Passwort (Nextcloud-Dialog, 30 Minuten
// gültig) – der Server verlangt die Bestätigung ohnehin. Der Klartext-Schlüssel wird nur beim Speichern gesendet und
// nirgends im Browser gespeichert.
import axios, { isAxiosError } from '@nextcloud/axios'
import { confirmPassword } from '@nextcloud/password-confirmation'
import { generateUrl } from '@nextcloud/router'

export type Zustand = 'keine' | 'test' | 'aktiv' | 'kulanz' | 'abgelaufen' | 'gesperrt' | 'belegt'

export interface PlusFunktion {
	name: string
	titel: string
	an: boolean
	/** freigeschaltet, aber gerade nur eingeschränkt nutzbar (z. B. im Test): kurze Erklärung; sonst null */
	eingeschraenkt?: string | null
}

export interface Gesendet {
	ziel: string
	instanz: string
	kennung: string
	adresse: string
	ort: string
	ort_senden: boolean
	app: string
	app_version: string
	nc_version: string
}

/** Stand für Admins (Uebersicht::fuerAdmin) – enthält nie den Klartext-Schlüssel. */
/** Stand eines gepflegten Inhaltspakets (SCHNITTSTELLE 3.15) */
export interface InhaltStand {
	paket: string
	funktion: string
	zustand: 'aktuell' | 'veraltet' | 'abgelaufen' | 'ohne_plus' | 'keins' | 'ungueltig' | string
	version: number | null
	stand: string | null
	pruefen_bis: string | null
	nutzbar_bis: string | null
	letzter_abruf: string | null
	letzter_fehler: string | null
}

export interface PlusStand {
	app: string
	paket_version: string
	zustand: Zustand
	plus_an: boolean
	art: string | null
	stufe: string | null
	plaetze: number | null
	plaetze_genutzt: number | null
	plaetze_bezeichnung: string | null
	funktionen: PlusFunktion[]
	gueltig_bis: string | null
	frist_bis: string | null
	endet_am: string | null
	grund: string | null
	hinweis: string | null
	inhaber: string | null
	ueberlappung_bis: string | null
	schluessel_verdeckt: string | null
	fingerabdruck: string | null
	schluessel_art: string | null
	ausgestellt: string | null
	letzter_erfolg: string | null
	letzter_versuch: string | null
	letzter_fehler: string | null
	/** Lizenzserver hat „test_verbraucht“ gemeldet: kein Test-Knopf mehr */
	test_genutzt?: boolean
	/** laufender Test wurde entfernt; bis dahin lässt er sich hier fortsetzen */
	test_fortsetzen_bis?: string | null
	testmodus: boolean
	sodium: boolean
	gesendet: Gesendet
	links: { shop: string, kundenbereich: string }
	jetzt: string
	/** gepflegte Inhaltspakete dieser App (leer, wenn die App keine hat) */
	inhalte?: InhaltStand[]
	/** echter Nextcloud-Admin (nicht nur delegiert): sieht Diagnose und Statistik */
	echter_admin?: boolean
	/** Test- und Bewertungshinweise in der Startansicht an (appconfig „hinweise“) */
	hinweise_an?: boolean
	/** Zahlen für „Im Test …“: n = Plätze der Stufe test, dazu je App z. B. gb */
	im_test?: Record<string, number>
}

/** Antwort jeder Aktion: fehler = lokaler/technischer Grund, abgelehnt = Grund des Lizenzservers (signiert). */
export interface Ergebnis {
	fehler: string | null
	abgelehnt: string | null
	stand: PlusStand
}

export type Aktion = 'speichern' | 'test' | 'pruefen' | 'umzug' | 'entfernen' | 'inhalte'

const ROUTEN: Record<Aktion, { methode: 'POST' | 'DELETE', pfad: string, passwort: boolean }> = {
	speichern: { methode: 'POST', pfad: '/schluessel', passwort: true },
	test: { methode: 'POST', pfad: '/test', passwort: true },
	pruefen: { methode: 'POST', pfad: '/pruefen', passwort: false },
	umzug: { methode: 'POST', pfad: '/umzug', passwort: true },
	entfernen: { methode: 'DELETE', pfad: '/schluessel', passwort: true },
	inhalte: { methode: 'POST', pfad: '/inhalte', passwort: false },
}

export function lizenzUrl(pfad = ''): string {
	return generateUrl('/apps/mailarchiv/lizenz' + pfad)
}

/** Aktuellen Stand neu laden (z. B. nach einer Aktion in einem anderen Tab). */
export async function standLaden(): Promise<PlusStand> {
	const antwort = await axios.get<PlusStand>(lizenzUrl())
	return antwort.data
}

/**
 * Aktion ausführen. Wirft nur, wenn der Nutzer die Passwortabfrage abbricht oder die Nextcloud gar nicht antwortet;
 * fachliche Fehler (400/409/429/502/503) kommen als Ergebnis mit fehler und aktuellem Stand zurück.
 */
export async function ausfuehren(aktion: Aktion, schluessel?: string): Promise<Ergebnis> {
	const r = ROUTEN[aktion]
	if (r.passwort) {
		await confirmPassword()
	}
	try {
		const antwort = await axios.request<Ergebnis>({
			method: r.methode,
			url: lizenzUrl(r.pfad),
			data: aktion === 'speichern' ? { schluessel } : undefined,
		})
		return antwort.data
	} catch (e) {
		if (isAxiosError(e) && e.response && istErgebnis(e.response.data)) {
			return e.response.data
		}
		if (isAxiosError(e) && e.response?.status === 429) {
			// Drossel von Nextcloud selbst (UserRateLimit) – ohne Stand
			return { fehler: 'gedrosselt', abgelehnt: null, stand: await standLaden() }
		}
		throw e
	}
}

function istErgebnis(d: unknown): d is Ergebnis {
	return typeof d === 'object' && d !== null && 'stand' in d && 'fehler' in d
}

export type HinweisArt = 'test' | 'bewertung'
export type HinweisAktion = 'spaeter' | 'nie' | 'geklickt'

/** Knopf der Test- oder Bewertungskarte melden (HinweisController, nur Admins). Fehler bleiben still: die Karte ist weg. */
export async function hinweisMelden(art: HinweisArt, aktion: HinweisAktion): Promise<void> {
	await axios.post(generateUrl('/apps/mailarchiv/hinweis/{art}/{aktion}', { art, aktion }))
}

/** Schalter „Hinweise in dieser App“ auf der Plus-Seite; gibt den neuen Stand zurück. */
export async function hinweiseSchalten(an: boolean): Promise<boolean> {
	const antwort = await axios.post<{ an: boolean }>(lizenzUrl('/hinweise'), { an })
	return antwort.data.an
}
