// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.1.0 – erzeugt aus pakete/lizenz/ui/tests/usePlus.spec.ts, nicht hier ändern (node ops/lizenz-kopieren.mjs)
import { afterEach, describe, expect, it, vi } from 'vitest'
import { fehlerText, tageBis } from '../plusTexte.ts'
import { plusAktualisieren, plusZuruecksetzen, usePlus } from '../usePlus.ts'
import { JETZT, plus, standFuer } from './plusStand.ts'

const zustand = vi.hoisted(() => ({ wert: null as unknown }))
vi.mock('@nextcloud/initial-state', () => ({
	loadState: (_app: string, _key: string, vorgabe: unknown) => zustand.wert ?? vorgabe,
}))

afterEach(() => {
	plusZuruecksetzen()
	zustand.wert = null
})

describe('usePlus', () => {
	it('ohne Initial State: keine Lizenz, nichts freigeschaltet', () => {
		const p = usePlus()
		expect(p.stand.value.zustand).toBe('keine')
		expect(p.plusAn.value).toBe(false)
		expect(p.hat('f1')).toBe(false)
		expect(p.plaetze.value).toBeNull()
	})

	it('liest den Kurzstand „lizenz“', () => {
		zustand.wert = { zustand: 'kulanz', art: 'abo', stufe: 's1', plaetze: 0, funktionen: ['f1'], frist_bis: plus(10) }
		const p = usePlus()
		expect(p.plusAn.value).toBe(true)
		expect(p.hat('f1')).toBe(true)
		expect(p.hat('f2')).toBe(false)
		expect(p.plaetze.value).toBe(0)
	})

	it('plusAktualisieren gleicht nach einer Aktion an', () => {
		const p = usePlus()
		plusAktualisieren(standFuer('aktiv'))
		expect(p.hat('f2')).toBe(true)
		plusAktualisieren(standFuer('abgelaufen'))
		expect(p.plusAn.value).toBe(false)
		expect(p.hat('f2')).toBe(false)
	})
})

describe('plusTexte', () => {
	it('tageBis rundet auf und wird nie negativ', () => {
		expect(tageBis(plus(30), JETZT)).toBe(30)
		expect(tageBis(plus(0.1), JETZT)).toBe(1)
		expect(tageBis(plus(-2), JETZT)).toBe(0)
		expect(tageBis(null, JETZT)).toBe(0)
	})

	it('jeder bekannte Fehlergrund hat einen eigenen Satz', () => {
		const vorgabe = fehlerText('gibt-es-nicht')
		for (const g of ['format', 'pruefzeichen', 'falsche_app', 'kein_schluessel', 'schluessel_vorhanden', 'gedrosselt', 'server_429',
			'sodium_fehlt', 'netz', 'server_5xx', 'server_antwort', 'antwort_ungueltig', 'veraltet', 'test_ohne_schluessel']) {
			expect(fehlerText(g), g).not.toBe(vorgabe)
		}
	})
})
