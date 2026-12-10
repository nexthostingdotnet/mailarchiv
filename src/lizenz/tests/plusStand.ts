// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.0.0 – erzeugt aus pakete/lizenz/ui/tests/plusStand.ts, nicht hier ändern (node ops/lizenz-kopieren.mjs)
//
// Beispiel-Stände je Zustand für die vitest-Tests der Plus-Seite.
import type { PlusStand, Zustand } from '../lizenzApi.ts'

export const JETZT = '2026-12-09T12:00:00Z'
const TAG = 86400000
export const plus = (tage: number): string => new Date(Date.parse(JETZT) + tage * TAG).toISOString().replace('.000', '')

export const INSTANZ = 'AbCdEfGhIjKlMnOpQrStUvWxYz0123456789-_abcde'
export const ORT = 'OrtOrtOrtOrtOrtOrtOrtOrtOrtOrtOrtOrtOrtOrtO'

export function standFuer(zustand: Zustand, mehr: Partial<PlusStand> = {}): PlusStand {
	const mitSchluessel = zustand !== 'keine'
	const an = ['test', 'aktiv', 'kulanz'].includes(zustand)
	return {
		app: 'mailarchiv',
		paket_version: '1.0.0',
		zustand,
		plus_an: an,
		art: zustand === 'test' ? 'test' : (mitSchluessel ? 'abo' : null),
		stufe: zustand === 'test' ? 'test' : (mitSchluessel ? 's2' : null),
		plaetze: mitSchluessel ? 10 : null,
		plaetze_genutzt: null,
		plaetze_bezeichnung: 'active things',
		funktionen: [
			{ name: 'f1', titel: 'First function', an },
			{ name: 'f2', titel: 'Second function', an },
		],
		gueltig_bis: mitSchluessel ? plus(zustand === 'test' ? 30 : 20) : null,
		frist_bis: an ? plus(14) : null,
		endet_am: null,
		grund: null,
		hinweis: null,
		inhaber: null,
		ueberlappung_bis: null,
		schluessel_verdeckt: mitSchluessel ? 'NHX1-•••••-•••••-•••••-•••••-•••••-AB12' : null,
		fingerabdruck: mitSchluessel ? 'a1b2c3d4' : null,
		schluessel_art: mitSchluessel ? (zustand === 'test' ? 'T' : 'X') : null,
		ausgestellt: mitSchluessel ? plus(-0.5) : null,
		letzter_erfolg: mitSchluessel ? plus(-0.5) : null,
		letzter_versuch: mitSchluessel ? plus(-0.5) : null,
		letzter_fehler: null,
		testmodus: false,
		sodium: true,
		gesendet: { ziel: 'lizenz.nexthosting.net', instanz: INSTANZ, kennung: INSTANZ, adresse: 'cloud.example.com', ort: ORT, ort_senden: true, app: 'mailarchiv', app_version: '0.1.0', nc_version: '35.0.3.1' },
		links: { shop: 'https://nexthosting.net/nextcloud-apps/mailarchiv', kundenbereich: 'https://nexthosting.net/kundenbereich' },
		jetzt: JETZT,
		...mehr,
	}
}
