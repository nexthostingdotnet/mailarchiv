// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.5.1 – erzeugt aus pakete/lizenz/ui/tests/HinweisKarte.spec.ts, nicht hier ändern (node ops/lizenz-kopieren.mjs)
//
// Test- und Bewertungskarte der Startansicht (Beschluss Reichweite 19.12., 1.5 und 1.6) und die Testzeile der
// Plus-Hinweise an gesperrten Stellen (1.4). Ob eine Karte kommt, entscheidet der Server (HinweiseTest.php).
import type { HinweisStand } from '../HinweisKarte.vue'

import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import HinweisKarte from '../HinweisKarte.vue'
import PlusTestZeile from '../PlusTestZeile.vue'
import { imTestText, imTestTextFuer } from '../plusTexte.ts'
import { plusZuruecksetzen } from '../usePlus.ts'
import { standFuer } from './plusStand.ts'

const axiosMock = vi.hoisted(() => ({ request: vi.fn(), get: vi.fn(), post: vi.fn() }))
const passwortMock = vi.hoisted(() => ({ confirmPassword: vi.fn() }))
const nutzer = vi.hoisted(() => ({ admin: true }))
const zustand = vi.hoisted(() => ({ lizenz: null as unknown }))

vi.mock('@nextcloud/axios', () => ({
	default: axiosMock,
	isAxiosError: (e: unknown) => typeof e === 'object' && e !== null && 'isAxiosError' in e,
}))
vi.mock('@nextcloud/password-confirmation', () => {
	class PasswordConfirmationCancelledError extends Error {}
	return { confirmPassword: passwortMock.confirmPassword, PasswordConfirmationCancelledError }
})
vi.mock('@nextcloud/router', () => ({
	generateUrl: (p: string, w?: Record<string, string>) => '/index.php' + p.replace(/\{(\w+)\}/g, (_: string, k: string) => w?.[k] ?? ''),
}))
vi.mock('@nextcloud/initial-state', () => ({
	loadState: (_app: string, schluessel: string, vorgabe: unknown) => (schluessel === 'lizenz' ? (zustand.lizenz ? { ...zustand.lizenz, admin: nutzer.admin } : vorgabe) : vorgabe),
}))

function karte(stand: HinweisStand) {
	return mount(HinweisKarte, { props: { anfangsStand: stand }, attachTo: document.body })
}

const finde = (w: ReturnType<typeof karte>, test: string) => w.find(`[data-test="${test}"]`)

beforeEach(() => {
	nutzer.admin = true
	axiosMock.request.mockReset()
	axiosMock.post.mockReset().mockResolvedValue({ data: { fehler: null } })
	passwortMock.confirmPassword.mockReset().mockResolvedValue(undefined)
})
afterEach(() => {
	document.body.innerHTML = ''
	plusZuruecksetzen()
	zustand.lizenz = null
})

describe('Testkarte', () => {
	it('Titel, zwei Sätze, drei gleichwertige Knöpfe, kein Preis, keine Bewertung', () => {
		const w = karte({ karte: 'test', tage: 3, werte: { n: 3, gb: 5 } })
		expect(w.text()).toContain('Try Plus free for 30 days')
		expect(w.text()).toContain('No account, no payment details. The trial ends by itself, no costs.')
		expect(w.text()).toContain(imTestText({ n: 3, gb: 5 }))
		const knoepfe = w.findAll('.nh-hinweis__knoepfe > *')
		expect(knoepfe).toHaveLength(3)
		expect(knoepfe.map((k) => k.text())).toEqual(['Try for 30 days', 'Later', 'Don\'t show again'])
		expect(w.text()).not.toMatch(/€|App Store|rating|star/i)
	})

	it('Später und Nicht mehr zeigen melden an den Server und blenden aus', async () => {
		for (const [knopf, aktion] of [['hinweis-spaeter', 'spaeter'], ['hinweis-nie', 'nie']]) {
			axiosMock.post.mockClear()
			const w = karte({ karte: 'test', tage: 3, werte: {} })
			await finde(w, knopf).trigger('click')
			await flushPromises()
			expect(axiosMock.post).toHaveBeenCalledWith(`/index.php/apps/mailarchiv/hinweis/test/${aktion}`)
			expect(finde(w, 'hinweis-test').exists()).toBe(false)
		}
	})

	it('30 Tage testen: erst Bestätigung, dann dieselbe Aktion wie die Plus-Seite (mit Passwort), dann „geklickt“', async () => {
		axiosMock.request.mockResolvedValue({ data: { fehler: null, abgelehnt: null, stand: standFuer('test') } })
		const w = karte({ karte: 'test', tage: 3, werte: {} })
		await finde(w, 'hinweis-testen').trigger('click')
		await flushPromises()
		expect(document.body.textContent).toContain('Start the free trial now?')
		expect(axiosMock.request).not.toHaveBeenCalled()
		const bestaetigen = [...document.body.querySelectorAll('button')].find((b) => b.textContent?.trim() === 'Try for 30 days' && b.closest('[role="dialog"]')) as HTMLElement
		bestaetigen.click()
		await flushPromises()
		expect(passwortMock.confirmPassword).toHaveBeenCalled()
		expect(axiosMock.request.mock.calls[0][0]).toMatchObject({ method: 'POST', url: '/index.php/apps/mailarchiv/lizenz/test' })
		expect(axiosMock.post).toHaveBeenCalledWith('/index.php/apps/mailarchiv/hinweis/test/geklickt')
		expect(finde(w, 'hinweis-meldung').text()).toContain('Your free trial has started.')
	})
})

describe('Bewertungskarte', () => {
	it('Store-Link mit #comments in neuem Tab, GitHub-Zeile, keine Sterne, kein Test im Text', async () => {
		const w = karte({ karte: 'bewertung', tage: 21, werte: {} })
		expect(w.text()).toContain('part of your setup?')
		expect(w.text()).toContain('for 21 days')
		expect(w.text()).toContain('whether positive or critical')
		expect(w.text()).not.toMatch(/star|trial|Plus|5/i)
		const store = finde(w, 'hinweis-bewerten')
		expect(store.attributes('href')).toBe('https://apps.nextcloud.com/apps/mailarchiv#comments')
		expect(store.attributes('target')).toBe('_blank')
		expect(store.attributes('rel')).toContain('noopener')
		const github = w.find('.nh-hinweis__klein a')
		expect(github.attributes('href')).toBe('https://github.com/nexthostingdotnet/mailarchiv/issues')
		expect(w.findAll('.nh-hinweis__knoepfe > *').map((k) => k.text().replace(/\s+/g, ''))).toEqual([
			'RateintheAppStore↗︎(opensinanewtab)', 'Later', 'Don\'taskagain',
		])
		await store.trigger('click')
		await flushPromises()
		expect(axiosMock.post).toHaveBeenCalledWith('/index.php/apps/mailarchiv/hinweis/bewertung/geklickt')
	})
})

describe('Sichtbarkeit', () => {
	it('keine Karte ohne Entscheidung des Servers', () => {
		expect(karte({ karte: null, tage: 30, werte: {} }).find('.nh-hinweis').exists()).toBe(false)
	})
})

describe('Plus-Hinweis an gesperrter Stelle', () => {
	const zeile = (props: Record<string, unknown> = {}) => mount(PlusTestZeile, { props })

	it('Admin, Test möglich: Test anbieten, Link auf den Testknopf der Plus-Seite', () => {
		zustand.lizenz = { zustand: 'keine', art: null, stufe: null, plaetze: null, funktionen: [], frist_bis: null, test_moeglich: true }
		const w = zeile()
		expect(w.text()).toContain('You can try Plus free for 30 days.')
		expect(w.find('[data-test="plus-test-link"]').attributes('href')).toBe('/index.php/settings/admin/mailarchiv#plus-test')
		expect(w.find('[data-test="plus-test-link"]').text()).toBe('Try now')
	})

	it('Nicht-Admin, Test möglich: Bitte an die Administration, kein Link', () => {
		nutzer.admin = false
		zustand.lizenz = { zustand: 'keine', art: null, stufe: null, plaetze: null, funktionen: [], frist_bis: null, test_moeglich: true }
		const w = zeile()
		expect(w.text()).toBe('Ask your administrator to try Plus free for 30 days.')
		expect(w.find('a').exists()).toBe(false)
	})

	it('Test schon genutzt oder Schlüssel da: wie bisher „Learn more about Plus“', () => {
		zustand.lizenz = { zustand: 'abgelaufen', art: null, stufe: null, plaetze: null, funktionen: [], frist_bis: null, test_moeglich: false }
		const w = zeile()
		expect(w.text()).toBe('Learn more about Plus')
		expect(w.find('a').attributes('href')).toBe('/index.php/settings/admin/mailarchiv')
	})

	it('Nicht-Admin, kein Test möglich: Hinweis auf die Administration', () => {
		nutzer.admin = false
		zustand.lizenz = { zustand: 'abgelaufen', art: null, stufe: null, plaetze: null, funktionen: [], frist_bis: null, test_moeglich: false }
		const w = zeile()
		expect(w.text()).toBe('Your administrator can activate Plus.')
		expect(w.find('a').exists()).toBe(false)
	})

	it('Satz „Im Test …“ der E-Rechnung nennt Prüfungen nur mit Freigabe des Lizenzservers (J1)', () => {
		expect(imTestTextFuer('erechnung', {})).toBe('In the trial: filing, approval, export.')
		expect(imTestTextFuer('erechnung', { pruefungen: 20 })).toBe('In the trial: filing, approval, export, EN 16931 check up to 20 a day.')
	})

	it('Funktion nicht im Test enthalten: kein Testangebot', () => {
		zustand.lizenz = { zustand: 'keine', art: null, stufe: null, plaetze: null, funktionen: [], frist_bis: null, test_moeglich: true }
		const w = zeile({ ohneTest: true })
		expect(w.text()).toContain('It is not included in the trial.')
		expect(w.text()).not.toContain('30 days')
	})
})
