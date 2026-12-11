// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.1.0 – erzeugt aus pakete/lizenz/ui/tests/DiagnoseSeite.spec.ts, nicht hier ändern (node ops/lizenz-kopieren.mjs)
//
// Diagnose und Statistik: Bericht nur auf Klick, Schalter Standard aus, Einschalten mit Passwort, Beispiel zeigt die Daten.
import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import DiagnoseSeite from '../DiagnoseSeite.vue'
import PlusSeite from '../PlusSeite.vue'
import { standFuer } from './plusStand.ts'

const axiosMock = vi.hoisted(() => ({ request: vi.fn(), get: vi.fn(), post: vi.fn() }))
const passwortMock = vi.hoisted(() => ({ confirmPassword: vi.fn() }))

vi.mock('@nextcloud/axios', () => ({
	default: axiosMock,
	isAxiosError: (e: unknown) => typeof e === 'object' && e !== null && 'isAxiosError' in e,
}))
vi.mock('@nextcloud/password-confirmation', () => {
	class PasswordConfirmationCancelledError extends Error {}
	return { confirmPassword: passwortMock.confirmPassword, PasswordConfirmationCancelledError }
})
vi.mock('@nextcloud/router', () => ({ generateUrl: (p: string) => '/index.php' + p }))

const AUS = { an: false, ziel: 'lizenz.nexthosting.net', gesendet: null, fehler: null }
const AN = { an: true, ziel: 'lizenz.nexthosting.net', gesendet: null, fehler: null }
const BEISPIEL = {
	v: 1,
	kennung: 'Ab12Cd34Ef56Gh78Ij90Kl12Mn34Op56Qr78St90Uv1',
	app: 'mailarchiv',
	app_version: '1.0.0',
	nc: 35,
	php: '8.3',
	db: 'mysql',
	sprache: 'de',
	plus: false,
	nutzer: '11-50',
	werte: { kanaele: '1-10' },
	funktionen: { e2e: true },
}

function get(stand: object = AUS) {
	axiosMock.get.mockImplementation((url: string) => {
		if (url.endsWith('/diagnose/statistik')) {
			return Promise.resolve({ data: stand })
		}
		if (url.endsWith('/diagnose/statistik/beispiel')) {
			return Promise.resolve({ data: { daten: BEISPIEL } })
		}
		if (url.endsWith('/diagnose/bericht')) {
			return Promise.resolve({ data: { bericht: 'Diagnostic report: mailarchiv\n[App]\nversion: 1.0.0\n' } })
		}
		return Promise.reject(new Error('unerwartet ' + url))
	})
}

async function seite() {
	const w = mount(DiagnoseSeite, { attachTo: document.body })
	await flushPromises()
	return w
}

const knopf = (w: Awaited<ReturnType<typeof seite>>, test: string) => w.find(`[data-test="${test}"]`)
// NcCheckboxRadioSwitch legt die Attribute je nach Version auf das input selbst oder auf die Hülle
const schalterIn = (w: Awaited<ReturnType<typeof seite>>) => {
	const s = w.get('[data-test="statistik-schalter"]')
	return s.element.tagName === 'INPUT' ? s : s.get('input')
}

beforeEach(() => {
	axiosMock.get.mockReset()
	axiosMock.post.mockReset()
	axiosMock.request.mockReset()
	passwortMock.confirmPassword.mockReset().mockResolvedValue(undefined)
})
afterEach(() => {
	document.body.innerHTML = ''
})

describe('Diagnosebericht', () => {
	it('wird erst auf Klick geholt und nur angezeigt', async () => {
		get()
		const w = await seite()
		expect(axiosMock.get).toHaveBeenCalledTimes(1)
		expect(knopf(w, 'bericht-text').exists()).toBe(false)
		await knopf(w, 'bericht').trigger('click')
		await flushPromises()
		expect(axiosMock.get).toHaveBeenCalledWith('/index.php/apps/mailarchiv/diagnose/bericht')
		const feld = knopf(w, 'bericht-text').element as HTMLTextAreaElement
		expect(feld.value).toContain('Diagnostic report: mailarchiv')
		expect(feld.readOnly).toBe(true)
		expect(knopf(w, 'kopieren').exists()).toBe(true)
		expect(knopf(w, 'herunterladen').exists()).toBe(true)
		expect(axiosMock.post).not.toHaveBeenCalled()
	})

	it('Fehler beim Erstellen wird gezeigt', async () => {
		get()
		axiosMock.get.mockImplementation((url: string) => url.endsWith('/bericht')
			? Promise.reject(new Error('x'))
			: Promise.resolve({ data: AUS }))
		const w = await seite()
		await knopf(w, 'bericht').trigger('click')
		await flushPromises()
		expect(w.text()).toContain('The report could not be created')
	})
})

describe('Nutzungsstatistik', () => {
	it('Standard aus, Text sagt, was gesendet wird', async () => {
		get()
		const w = await seite()
		const schalter = schalterIn(w)
		expect((schalter.element as HTMLInputElement).checked).toBe(false)
		const text = knopf(w, 'statistik-text').text()
		expect(text).toContain('lizenz.nexthosting.net')
		expect(text).toContain('random identifier')
		expect(text).toContain('Never sent')
		expect(knopf(w, 'kennung').exists()).toBe(false)
	})

	it('Einschalten fragt nach dem Passwort und ruft /an', async () => {
		get()
		axiosMock.post.mockResolvedValue({ data: AN })
		const w = await seite()
		await schalterIn(w).setValue(true)
		await flushPromises()
		expect(passwortMock.confirmPassword).toHaveBeenCalledTimes(1)
		expect(axiosMock.post).toHaveBeenCalledWith('/index.php/apps/mailarchiv/diagnose/statistik/an')
		expect(knopf(w, 'statistik-stand').text()).toContain('Not sent yet')
		expect(knopf(w, 'kennung').exists()).toBe(true)
	})

	it('Abbruch der Passwortabfrage: nichts eingeschaltet, kein Fehler', async () => {
		get()
		const { PasswordConfirmationCancelledError } = await import('@nextcloud/password-confirmation')
		passwortMock.confirmPassword.mockRejectedValue(new PasswordConfirmationCancelledError())
		const w = await seite()
		await schalterIn(w).setValue(true)
		await flushPromises()
		expect(axiosMock.post).not.toHaveBeenCalled()
		expect(w.text()).not.toContain('could not be loaded or saved')
	})

	it('Ausschalten ohne Passwort über /aus', async () => {
		get(AN)
		axiosMock.post.mockResolvedValue({ data: AUS })
		const w = await seite()
		await schalterIn(w).setValue(false)
		await flushPromises()
		expect(passwortMock.confirmPassword).not.toHaveBeenCalled()
		expect(axiosMock.post).toHaveBeenCalledWith('/index.php/apps/mailarchiv/diagnose/statistik/aus')
		expect(knopf(w, 'kennung').exists()).toBe(false)
	})

	it('Beispiel zeigt genau die Daten vom Server', async () => {
		get()
		const w = await seite()
		await knopf(w, 'beispiel').trigger('click')
		await flushPromises()
		const pre = knopf(w, 'beispiel-daten').text()
		expect(JSON.parse(pre)).toEqual(BEISPIEL)
	})
})

describe('Einbettung in die Plus-Seite', () => {
	it('nur für echte Admins', async () => {
		get()
		const ohne = mount(PlusSeite, { props: { anfangsStand: standFuer('keine') } })
		expect(ohne.findComponent(DiagnoseSeite).exists()).toBe(false)
		const mit = mount(PlusSeite, { props: { anfangsStand: { ...standFuer('keine'), echter_admin: true } } })
		await flushPromises()
		expect(mit.findComponent(DiagnoseSeite).exists()).toBe(true)
	})
})
