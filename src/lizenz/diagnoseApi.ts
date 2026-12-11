// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.0.0 – erzeugt aus pakete/lizenz/ui/diagnoseApi.ts, nicht hier ändern (node ops/lizenz-kopieren.mjs)
//
// Aufrufe der Diagnose-Routen (lib/Controller/DiagnoseController.php). Nur für Nextcloud-Admins; @nextcloud/axios
// schickt das CSRF-Token selbst mit. Einschalten der Statistik fragt vorher nach dem Passwort (der Server verlangt es).
import axios from '@nextcloud/axios'
import { confirmPassword } from '@nextcloud/password-confirmation'
import { generateUrl } from '@nextcloud/router'

export interface StatistikStand {
	an: boolean
	ziel: string
	gesendet: string | null
	fehler: string | null
}

/** Genau das, was gesendet würde (Statistik::daten). */
export interface StatistikDaten {
	v: number
	kennung: string
	app: string
	app_version: string
	nc: number
	php: string
	db: string
	sprache: string
	plus: boolean
	nutzer: string
	werte: Record<string, string>
	funktionen: Record<string, boolean>
}

export function diagnoseUrl(pfad: string): string {
	return generateUrl('/apps/mailarchiv/diagnose' + pfad)
}

export async function berichtLaden(): Promise<string> {
	const antwort = await axios.get<{ bericht: string }>(diagnoseUrl('/bericht'))
	return antwort.data.bericht
}

export function istStatistikStand(d: unknown): d is StatistikStand {
	return typeof d === 'object' && d !== null && 'an' in d && typeof (d as StatistikStand).an === 'boolean' && 'ziel' in d
}

export async function statistikLaden(): Promise<StatistikStand> {
	const antwort = await axios.get<StatistikStand>(diagnoseUrl('/statistik'))
	if (!istStatistikStand(antwort.data)) {
		throw new Error('unerwartete Antwort')
	}
	return antwort.data
}

export async function beispielLaden(): Promise<StatistikDaten> {
	const antwort = await axios.get<{ daten: StatistikDaten }>(diagnoseUrl('/statistik/beispiel'))
	return antwort.data.daten
}

/** Schalter umlegen. Einschalten verlangt die Passwortbestätigung (wirft bei Abbruch). */
export async function statistikSchalten(an: boolean): Promise<StatistikStand> {
	if (an) {
		await confirmPassword()
	}
	const antwort = await axios.post<StatistikStand>(diagnoseUrl(an ? '/statistik/an' : '/statistik/aus'))
	return antwort.data
}

export async function neueKennung(): Promise<StatistikStand> {
	const antwort = await axios.post<StatistikStand>(diagnoseUrl('/statistik/kennung'))
	return antwort.data
}
