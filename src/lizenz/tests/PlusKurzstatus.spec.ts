// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.5.1 – erzeugt aus pakete/lizenz/ui/tests/PlusKurzstatus.spec.ts, nicht hier ändern (node ops/lizenz-kopieren.mjs)
//
// Kurzstatus oben auf der Admin-Seite (K01): eine Zeile Stand, Link zum Abschnitt „Plus“, folgt plusAktualisieren().
import { mount } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import PlusKurzstatus from '../PlusKurzstatus.vue'
import { datum } from '../plusTexte.ts'
import { plusAktualisieren, plusZuruecksetzen } from '../usePlus.ts'
import { plus, standFuer } from './plusStand.ts'

const zustand = vi.hoisted(() => ({ wert: null as unknown }))
vi.mock('@nextcloud/initial-state', () => ({
	loadState: (_app: string, _key: string, vorgabe: unknown) => zustand.wert ?? vorgabe,
}))
vi.mock('@nextcloud/router', () => ({ generateUrl: (p: string) => '/index.php' + p }))

afterEach(() => {
	plusZuruecksetzen()
	zustand.wert = null
	document.body.innerHTML = ''
	window.location.hash = ''
})

const kurz = () => mount(PlusKurzstatus, { attachTo: document.body })
const text = (w: ReturnType<typeof kurz>) => w.find('[data-test="plus-kurzstatus-text"]').text()

describe('PlusKurzstatus', () => {
	it('ohne Lizenz: „Free version“ und Link zum Abschnitt #plus der Admin-Seite', () => {
		const w = kurz()
		expect(text(w)).toBe('Free version')
		const link = w.find('[data-test="plus-kurzstatus-link"]')
		expect(link.text()).toBe('Plus and prices')
		expect(link.attributes('href')).toBe('/index.php/settings/admin/mailarchiv#plus')
		expect(w.find('[data-test="plus-kurzstatus-testserver"]').exists()).toBe(false)
	})

	it('Test mit Enddatum, aktiv, Kulanz, pausiert', () => {
		const ende = plus(30)
		zustand.wert = { zustand: 'test', art: 'test', stufe: 'test', plaetze: 0, funktionen: [], frist_bis: null, gueltig_bis: ende }
		expect(text(kurz())).toBe(`Free trial until ${datum(ende)}`)
		plusZuruecksetzen()
		zustand.wert = { zustand: 'test', art: 'test', stufe: 'test', plaetze: 0, funktionen: [], frist_bis: null }
		expect(text(kurz())).toBe('Free trial')
		for (const [z, erwartet] of [['aktiv', 'Plus active'], ['kulanz', 'Plus active'], ['abgelaufen', 'Plus paused'], ['gesperrt', 'Plus paused'], ['belegt', 'Plus paused']]) {
			plusZuruecksetzen()
			zustand.wert = { zustand: z, art: 'abo', stufe: 's1', plaetze: 5, funktionen: [], frist_bis: null }
			expect(text(kurz())).toBe(erwartet)
		}
	})

	it('folgt dem Teststart auf derselben Seite ohne Neuladen', async () => {
		const w = kurz()
		expect(text(w)).toBe('Free version')
		plusAktualisieren(standFuer('test'))
		await nextTick()
		expect(text(w)).toBe(`Free trial until ${datum(standFuer('test').gueltig_bis)}`)
	})

	it('Testserver nur, wenn der Kurzstand ihn meldet', () => {
		zustand.wert = { zustand: 'keine', art: null, stufe: null, plaetze: null, funktionen: [], frist_bis: null, testserver: true }
		expect(kurz().find('[data-test="plus-kurzstatus-testserver"]').text()).toBe('Test server active')
	})

	it('Klick springt auf derselben Seite zum Abschnitt und fokussiert ihn', async () => {
		const abschnitt = document.createElement('div')
		abschnitt.id = 'plus'
		abschnitt.tabIndex = -1
		document.body.appendChild(abschnitt)
		const w = kurz()
		await w.find('[data-test="plus-kurzstatus-link"]').trigger('click', { button: 0 })
		expect(document.activeElement).toBe(abschnitt)
		expect(window.location.hash).toBe('#plus')
	})
})
