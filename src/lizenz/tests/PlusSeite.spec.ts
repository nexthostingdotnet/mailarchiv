// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.5.1 – erzeugt aus pakete/lizenz/ui/tests/PlusSeite.spec.ts, nicht hier ändern (node ops/lizenz-kopieren.mjs)
//
// Plus-Seite: jeder Zustand aus PLAN-0 6.3 einmal, dazu die Aktionen (Passwortabfrage, Fehler, Ablehnung).
import type { PlusStand } from '../lizenzApi.ts'

import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import PlusSeite from '../PlusSeite.vue'
import { INSTANZ, ORT, plus, standFuer } from './plusStand.ts'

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

function seite(stand: PlusStand) {
	return mount(PlusSeite, { props: { anfangsStand: stand }, attachTo: document.body })
}

const knopf = (w: ReturnType<typeof seite>, test: string) => w.find(`[data-test="${test}"]`)

beforeEach(() => {
	axiosMock.request.mockReset()
	axiosMock.get.mockReset()
	axiosMock.post.mockReset()
	passwortMock.confirmPassword.mockReset().mockResolvedValue(undefined)
})
afterEach(() => {
	document.body.innerHTML = ''
})

describe('Zustände', () => {
	it('keine: Funktionen, Test-Knopf, Schlüsselfeld, Kasten offen mit echten Werten', () => {
		const w = seite(standFuer('keine'))
		expect(w.find('[data-zustand]').attributes('data-zustand')).toBe('keine')
		expect(w.text()).toContain('Plus is not active')
		expect(w.findAll('[data-test="funktionen"] li')).toHaveLength(2)
		expect(w.text()).toContain('(not active)')
		expect(knopf(w, 'test').exists()).toBe(true)
		expect(knopf(w, 'formular').exists()).toBe(true)
		expect(knopf(w, 'pruefen').exists()).toBe(false)
		expect(w.text()).toContain('Prices and plans')
		const kasten = w.find('details.plus-gesendet')
		expect(kasten.attributes('open')).toBeDefined()
		expect(kasten.text()).toContain(INSTANZ)
		expect(kasten.text()).toContain(ORT)
		expect(kasten.text()).toContain('mailarchiv 0.1.0')
		expect(kasten.text()).toContain('35.0.3.1')
		expect(kasten.text()).toContain('(none stored)')
	})

	it('test: verbleibende Tage, Kaufen-Link, Feld für gekauften Schlüssel, Kasten zu', () => {
		const w = seite(standFuer('test'))
		expect(w.text()).toContain('The trial runs for 30 more days')
		expect(w.text()).toContain('Buy Plus')
		expect(w.text()).toContain('Purchased license key')
		expect(w.text()).toContain('Free trial')
		expect(knopf(w, 'test').exists()).toBe(false)
		expect(w.find('details.plus-gesendet').attributes('open')).toBeUndefined()
	})

	it('test: letzter Tag im Singular', () => {
		const w = seite(standFuer('test', { gueltig_bis: plus(0.5) }))
		expect(w.text()).toContain('The trial runs for 1 more day (until')
	})

	it('aktiv: Stufe, Plätze, bezahlt bis, Schlüssel verdeckt, Prüfen und Entfernen, kein Feld', () => {
		const w = seite(standFuer('aktiv'))
		expect(w.text()).toContain('Plus is active.')
		expect(w.text()).toContain('s2')
		expect(w.text()).toContain('active things')
		expect(w.text()).toContain('Paid until')
		expect(w.text()).toContain('NHX1-•••••')
		expect(knopf(w, 'pruefen').exists()).toBe(true)
		expect(knopf(w, 'entfernen').exists()).toBe(true)
		expect(knopf(w, 'formular').exists()).toBe(false)
		expect(w.text()).toContain('Customer area')
		expect(w.text()).toContain('(active)')
	})

	it('aktiv: „3 von 5“ mit Nutzung, „unbegrenzt“ bei 0, „endet am“ bei Kündigung', () => {
		expect(seite(standFuer('aktiv', { plaetze: 5, plaetze_genutzt: 3 })).text()).toContain('3 of 5')
		expect(seite(standFuer('aktiv', { plaetze: 0 })).text()).toContain('unlimited')
		const w = seite(standFuer('aktiv', { endet_am: plus(10) }))
		expect(w.text()).toContain('Ends on')
		expect(w.text()).not.toContain('Paid until')
	})

	it('kulanz: gelbes Band mit Zeit und Frist und letztem Fehler', () => {
		const w = seite(standFuer('kulanz', { letzter_erfolg: plus(-3), letzter_versuch: plus(-0.1), letzter_fehler: 'netz' }))
		expect(w.text()).toContain('Our license server has not been reachable since')
		expect(w.text()).toContain('Plus keeps running unchanged until')
		expect(w.text()).toContain('Our license server could not be reached.')
		expect(w.find('.notecard--warning, [class*="warning"]').exists()).toBe(true)
	})

	it('abgelaufen: Grund in einem Satz, Daten bleiben, Weg zurück', () => {
		const frist = seite(standFuer('abgelaufen'))
		expect(frist.text()).toContain('could not be reached for 14 days')
		expect(frist.text()).toContain('All data stays readable and exportable')
		expect(frist.text()).toContain('Invoices in the customer area')
		expect(knopf(frist, 'formular').exists()).toBe(true)
		expect(seite(standFuer('abgelaufen', { art: 'test', gueltig_bis: plus(-1) })).text()).toContain('The free trial has ended.')
		expect(seite(standFuer('abgelaufen', { endet_am: plus(-2) })).text()).toContain('The subscription ended on')
		expect(seite(standFuer('abgelaufen', { grund: 'abgelaufen' })).text()).toContain('This license has ended.')
		expect(seite(standFuer('abgelaufen', { hinweis: 'systemzeit' })).text()).toContain('clock of this server')
	})

	it('nach dem Update (wird_geprueft): „wird geprüft“ statt „abgelaufen“, kein doppelter Hinweis', () => {
		const w = seite(standFuer('abgelaufen', { hinweis: 'wird_geprueft' }))
		expect(knopf(w, 'wird-geprueft').exists()).toBe(true)
		expect(w.text()).toContain('The license is being checked.')
		expect(w.text()).not.toContain('could not be reached for 14 days')
		expect(w.text().split('The license is being checked.')).toHaveLength(2)
	})

	it('gesperrt: Grund und Rechnungen', () => {
		const w = seite(standFuer('gesperrt', { grund: 'gesperrt' }))
		expect(w.text()).toContain('This license is blocked')
		expect(w.text()).toContain('Invoices in the customer area')
	})

	it('belegt: Umzug-Knopf und Hinweis auf den Kundenbereich; bei umzug_limit kein Knopf', () => {
		const w = seite(standFuer('belegt', { grund: 'instanz_belegt' }))
		expect(w.text()).toContain('already in use on another Nextcloud')
		expect(w.text()).toContain('start the move in the customer area')
		expect(knopf(w, 'umzug').exists()).toBe(true)
		const limit = seite(standFuer('belegt', { grund: 'umzug_limit' }))
		expect(limit.text()).toContain('moved too often')
		expect(knopf(limit, 'umzug').exists()).toBe(false)
	})

	it('sodium fehlt: ein Satz mit Doku-Link, Knöpfe gesperrt', () => {
		const w = seite(standFuer('keine', { sodium: false }))
		expect(w.text()).toContain('PHP extension sodium is missing')
		expect(w.find('a[href*="docs.nextcloud.com"]').exists()).toBe(true)
		expect(knopf(w, 'test').attributes('disabled')).toBeDefined()
	})

	it('Testserver aktiv: rotes Band mit Ziel', () => {
		const w = seite(standFuer('aktiv', { testmodus: true, gesendet: { ...standFuer('aktiv').gesendet, ziel: '127.0.0.1' } }))
		expect(w.text()).toContain('Test server active')
		expect(w.text()).toContain('127.0.0.1')
		expect(w.text()).toContain('Requests currently go to: 127.0.0.1')
	})

	it('nie ein Klartext-Schlüssel im Stand der Seite', () => {
		const w = seite(standFuer('aktiv'))
		expect(w.html()).not.toMatch(/NH[MEANUTX]1-[0-9A-Z]{5}-[0-9A-Z]{5}/)
	})
})

describe('Aktionen', () => {
	it('Speichern: Passwortabfrage, POST mit Schlüssel, Feld danach leer, Erfolgsmeldung', async () => {
		axiosMock.request.mockResolvedValue({ data: { fehler: null, abgelehnt: null, stand: standFuer('aktiv') } })
		const w = seite(standFuer('keine'))
		await w.find('input').setValue('NHX1-AAAAA-BBBBB-CCCCC-DDDDD-EEEEE-FFFF')
		await w.find('form').trigger('submit')
		await flushPromises()
		expect(passwortMock.confirmPassword).toHaveBeenCalledOnce()
		expect(axiosMock.request).toHaveBeenCalledWith({
			method: 'POST',
			url: '/index.php/apps/mailarchiv/lizenz/schluessel',
			data: { schluessel: 'NHX1-AAAAA-BBBBB-CCCCC-DDDDD-EEEEE-FFFF' },
		})
		// aktiv: kein Schlüsselfeld mehr, also auch kein Klartext mehr im DOM
		expect(w.find('input').exists()).toBe(false)
		expect(w.html()).not.toContain('AAAAA-BBBBB')
		expect(w.text()).toContain('The key was saved.')
		expect(w.find('[data-zustand]').attributes('data-zustand')).toBe('aktiv')
		expect(document.activeElement).toBe(w.find('[data-test="meldung"]').element)
	})

	it('Speichern im Test (Feld bleibt sichtbar): Feld danach leer', async () => {
		axiosMock.request.mockResolvedValue({ data: { fehler: null, abgelehnt: null, stand: standFuer('test') } })
		const w = seite(standFuer('test'))
		await w.find('input').setValue('NHX1-AAAAA-BBBBB-CCCCC-DDDDD-EEEEE-FFFF')
		await w.find('form').trigger('submit')
		await flushPromises()
		expect((w.find('input').element as HTMLInputElement).value).toBe('')
	})

	it('Speichern mit Fehler: Meldung, Feld bleibt gefüllt', async () => {
		axiosMock.request.mockRejectedValue({ isAxiosError: true, response: { status: 400, data: { fehler: 'pruefzeichen', stand: standFuer('keine') } } })
		const w = seite(standFuer('keine'))
		await w.find('input').setValue('NHX1-falsch')
		await w.find('form').trigger('submit')
		await flushPromises()
		expect(w.text()).toContain('This key contains a typo')
		expect((w.find('input').element as HTMLInputElement).value).toBe('NHX1-falsch')
		expect(w.find('[role="alert"]').exists()).toBe(true)
	})

	it('Test starten, Server lehnt ab: Ablehnung als Warnung', async () => {
		axiosMock.request.mockResolvedValue({ data: { fehler: null, abgelehnt: 'test_verbraucht', stand: standFuer('keine') } })
		const w = seite(standFuer('keine'))
		await knopf(w, 'test').trigger('click')
		await flushPromises()
		expect(axiosMock.request.mock.calls[0][0]).toMatchObject({ method: 'POST', url: '/index.php/apps/mailarchiv/lizenz/test' })
		expect(w.text()).toContain('The free trial has already been used')
	})

	it('Test verbraucht (Stand meldet test_genutzt): statt des Test-Knopfs „Plus kaufen“ mit Shop-Link', async () => {
		axiosMock.request.mockResolvedValue({ data: { fehler: null, abgelehnt: 'test_verbraucht', stand: standFuer('keine', { test_genutzt: true }) } })
		const w = seite(standFuer('keine'))
		await knopf(w, 'test').trigger('click')
		await flushPromises()
		expect(knopf(w, 'test').exists()).toBe(false)
		expect(knopf(w, 'kaufen').exists()).toBe(true)
		expect(knopf(w, 'kaufen').attributes('href')).toBe('https://nexthosting.net/nextcloud-apps/mailarchiv')
		expect(knopf(w, 'lead').text()).toContain('The free trial has already been used on this Nextcloud')
		expect(knopf(w, 'formular').exists()).toBe(true)
	})

	it('Test pausiert: „Test fortsetzen“ mit Datum, danach eigene Erfolgsmeldung', async () => {
		axiosMock.request.mockResolvedValue({ data: { fehler: null, abgelehnt: null, stand: standFuer('test') } })
		const w = seite(standFuer('keine', { test_fortsetzen_bis: plus(20), test_genutzt: true }))
		expect(knopf(w, 'lead').text()).toContain('Your free trial is paused')
		expect(knopf(w, 'test').text()).toBe('Continue free trial')
		expect(knopf(w, 'kaufen').exists()).toBe(false)
		await knopf(w, 'test').trigger('click')
		await flushPromises()
		expect(w.text()).toContain('Your free trial is running again.')
	})

	it('Fortsetzen abgelaufen: wieder normaler Test-Knopf', () => {
		const w = seite(standFuer('keine', { test_fortsetzen_bis: plus(-1) }))
		expect(knopf(w, 'test').text()).toBe('Test for 30 days for free')
		expect(knopf(w, 'lead').text()).toContain('You can test it for 30 days')
	})

	it('Entfernen im Test: Rückfrage sagt, dass der Test sich fortsetzen lässt', async () => {
		const w = seite(standFuer('test', { schluessel_art: 'T', gueltig_bis: plus(20) }))
		await knopf(w, 'entfernen').trigger('click')
		await flushPromises()
		expect(document.body.textContent).toContain('You can continue your free trial here until')
		expect(document.body.textContent).toContain('A trial can be paused at most 5 times.')
		expect(document.body.textContent).not.toContain('can be used on another Nextcloud')
	})

	it('Fortsetzen-Grenze erreicht: eigene Meldung statt „schon genutzt“', async () => {
		axiosMock.request.mockResolvedValue({ data: { fehler: null, abgelehnt: 'test_fortsetzen_max', stand: standFuer('keine', { test_genutzt: true }) } })
		const w = seite(standFuer('keine', { test_fortsetzen_bis: plus(20), test_genutzt: true }))
		await knopf(w, 'test').trigger('click')
		await flushPromises()
		expect(knopf(w, 'meldung').text()).toContain('paused and continued 5 times already')
		expect(knopf(w, 'kaufen').exists()).toBe(true)
	})

	it('Meldung steht direkt unter dem Zustand, vor den Plus-Funktionen', async () => {
		axiosMock.request.mockResolvedValue({ data: { fehler: null, abgelehnt: 'test_verbraucht', stand: standFuer('keine') } })
		const w = seite(standFuer('keine'))
		await knopf(w, 'test').trigger('click')
		await flushPromises()
		const html = w.html()
		expect(html.indexOf('data-test="meldung"')).toBeLessThan(html.indexOf('data-test="funktionen"'))
		expect(html.indexOf('data-test="zustand"')).toBeLessThan(html.indexOf('data-test="meldung"'))
	})

	it('Passwortabfrage abgebrochen: keine Anfrage, keine Meldung', async () => {
		const { PasswordConfirmationCancelledError } = await import('@nextcloud/password-confirmation')
		passwortMock.confirmPassword.mockRejectedValue(new PasswordConfirmationCancelledError())
		const w = seite(standFuer('keine'))
		await knopf(w, 'test').trigger('click')
		await flushPromises()
		expect(axiosMock.request).not.toHaveBeenCalled()
		expect(w.find('[data-test="meldung"]').text()).toBe('')
	})

	it('Jetzt prüfen: ohne Passwortabfrage; Drossel von Nextcloud (429 ohne Stand)', async () => {
		axiosMock.request.mockRejectedValue({ isAxiosError: true, response: { status: 429, data: {} } })
		axiosMock.get.mockResolvedValue({ data: standFuer('aktiv') })
		const w = seite(standFuer('aktiv'))
		await knopf(w, 'pruefen').trigger('click')
		await flushPromises()
		expect(passwortMock.confirmPassword).not.toHaveBeenCalled()
		expect(w.text()).toContain('Too many attempts right now')
	})

	it('Umziehen bei belegt', async () => {
		axiosMock.request.mockResolvedValue({ data: { fehler: null, abgelehnt: null, stand: standFuer('aktiv') } })
		const w = seite(standFuer('belegt', { grund: 'instanz_belegt' }))
		await knopf(w, 'umzug').trigger('click')
		await flushPromises()
		expect(axiosMock.request.mock.calls[0][0]).toMatchObject({ method: 'POST', url: '/index.php/apps/mailarchiv/lizenz/umzug' })
		expect(w.text()).toContain('The license now belongs to this Nextcloud.')
	})

	it('Entfernen nur nach Rückfrage im Dialog', async () => {
		axiosMock.request.mockResolvedValue({ data: { fehler: null, abgelehnt: null, stand: standFuer('keine') } })
		const w = seite(standFuer('aktiv'))
		await knopf(w, 'entfernen').trigger('click')
		await flushPromises()
		expect(axiosMock.request).not.toHaveBeenCalled()
		expect(document.body.textContent).toContain('Remove license key?')
		const bestaetigen = [...document.body.querySelectorAll('button')].find((b) => b.textContent?.trim() === 'Remove key' && b.closest('[role="dialog"]'))
		expect(bestaetigen).toBeDefined()
		bestaetigen!.click()
		await flushPromises()
		expect(axiosMock.request.mock.calls[0][0]).toMatchObject({ method: 'DELETE', url: '/index.php/apps/mailarchiv/lizenz/schluessel' })
		expect(w.text()).toContain('The key was removed.')
	})
})

describe('Ohne Initial State (z. B. delegierte Admins)', () => {
	it('lädt den Stand über GET /lizenz und zeigt ihn dann', async () => {
		axiosMock.get.mockResolvedValue({ data: standFuer('aktiv') })
		const w = mount(PlusSeite, { attachTo: document.body })
		expect(w.find('[data-test="laden"]').exists()).toBe(true)
		await flushPromises()
		expect(axiosMock.get).toHaveBeenCalledWith('/index.php/apps/mailarchiv/lizenz')
		expect(w.find('[data-test="laden"]').exists()).toBe(false)
		expect(w.find('[data-test="zustand"]').attributes('data-zustand')).toBe('aktiv')
	})

	it('zeigt einen Fehler, wenn der Stand nicht geladen werden kann', async () => {
		axiosMock.get.mockRejectedValue(Object.assign(new Error('403'), { isAxiosError: true, response: { status: 403 } }))
		const w = mount(PlusSeite, { attachTo: document.body })
		await flushPromises()
		expect(w.find('[data-test="ladefehler"]').text()).toContain('could not be loaded')
		expect(w.find('[data-test="zustand"]').exists()).toBe(false)
	})
})

describe('Gepflegte Inhalte', () => {
	const inhalt = (zustand: string) => ({ paket: 'codelisten', funktion: 'f1', zustand, version: 3, stand: '2026-12-11', pruefen_bis: null, nutzbar_bis: null, letzter_abruf: null, letzter_fehler: null })

	it('ohne Pakete kein Abschnitt', () => {
		const w = seite(standFuer('aktiv'))
		expect(knopf(w, 'inhalte').exists()).toBe(false)
	})

	it('Zustand je Paket, Knopf nur mit Plus, ohne Passwortabfrage', async () => {
		axiosMock.request.mockResolvedValue({ data: { fehler: null, abgelehnt: null, stand: standFuer('aktiv', { inhalte: [inhalt('aktuell')] }) } })
		const w = seite(standFuer('aktiv', { inhalte: [inhalt('aktuell')] }))
		expect(knopf(w, 'inhalte').text()).toContain('Code lists')
		expect(knopf(w, 'inhalte').text()).toContain('version 3')
		await knopf(w, 'inhalte-holen').trigger('click')
		await flushPromises()
		expect(passwortMock.confirmPassword).not.toHaveBeenCalled()
		expect(axiosMock.request.mock.calls[0][0]).toMatchObject({ method: 'POST', url: '/index.php/apps/mailarchiv/lizenz/inhalte' })
		expect(w.text()).toContain('The maintained content was updated.')

		const ohne = seite(standFuer('keine', { inhalte: [{ ...inhalt('ohne_plus'), paket: 'laenderprofile' }] }))
		expect(knopf(ohne, 'inhalte').text()).toContain('built-in content')
		expect(knopf(ohne, 'inhalte-holen').exists()).toBe(false)
	})

	it('Pakete ohne mitgelieferten Stand: nicht von mitgelieferten Inhalten sprechen', () => {
		for (const paket of ['codelisten', 'warnungen', 'phishing']) {
			for (const [zustand, text] of [['ohne_plus', 'not included'], ['fehlt', 'not fetched yet'], ['abgelaufen', 'not renewed for too long']] as const) {
				const w = seite(standFuer('keine', { inhalte: [{ ...inhalt(zustand), paket }] }))
				expect(knopf(w, 'inhalte').text()).toContain(text)
				expect(knopf(w, 'inhalte').text()).not.toContain('built-in')
			}
		}
	})

	it('Nach dem Teststart führt ein Link zurück in die App', () => {
		const w = seite(standFuer('test'))
		expect(knopf(w, 'zur-app').attributes('href')).toContain('/apps/mailarchiv/')
	})

	it('CRA-Paket der Meldestelle mit lesbarem Namen, nie roh', () => {
		const w = seite(standFuer('aktiv', { inhalte: [{ ...inhalt('aktuell'), paket: 'cra_fristen' }] }))
		expect(knopf(w, 'inhalte').text()).toContain('CRA reporting deadlines')
		expect(knopf(w, 'inhalte').text()).not.toContain('cra_fristen')
	})
})

describe('Test und Hinweise (Beschluss Reichweite 1.7)', () => {
	afterEach(() => {
		window.location.hash = ''
	})

	it('ohne Schlüssel: Was steckt im Test über dem Testknopf, Anker #plus-test', () => {
		const w = seite(standFuer('keine', { im_test: { n: 3, gb: 5 } }))
		expect(knopf(w, 'im-test').text()).toContain('No account, no payment details. The trial ends by itself, no costs.')
		expect(knopf(w, 'im-test').text()).toContain('In the trial:')
		expect(knopf(w, 'im-test').text()).not.toMatch(/\{n\}|\{gb\}/)
		expect(w.find('#plus-test').exists()).toBe(true)
		expect(w.find('#plus-test [data-test="test"]').exists()).toBe(true)
	})

	it('Test schon genutzt oder Schlüssel da: keine Zeile „Im Test“', () => {
		expect(knopf(seite(standFuer('keine', { test_genutzt: true })), 'im-test').exists()).toBe(false)
		expect(knopf(seite(standFuer('aktiv')), 'im-test').exists()).toBe(false)
	})

	it('Link aus einem Plus-Hinweis (#plus-test) setzt den Fokus auf den Testknopf', async () => {
		window.location.hash = '#plus-test'
		const w = seite(standFuer('keine'))
		await flushPromises()
		expect(document.activeElement).toBe(knopf(w, 'test').element)
	})

	it('Schalter „Hinweise in dieser App“ ganz unten, schreibt appconfig über POST /lizenz/hinweise', async () => {
		axiosMock.post.mockResolvedValue({ data: { fehler: null, an: false } })
		const w = seite(standFuer('aktiv', { hinweise_an: true }))
		const schalter = w.findComponent(NcCheckboxRadioSwitch)
		expect(schalter.text()).toContain('Hints in this app (trial, rating)')
		schalter.vm.$emit('update:modelValue', false)
		await flushPromises()
		expect(axiosMock.post).toHaveBeenCalledWith('/index.php/apps/mailarchiv/lizenz/hinweise', { an: false })
		expect(w.findComponent(NcCheckboxRadioSwitch).props('modelValue')).toBe(false)
		expect(passwortMock.confirmPassword).not.toHaveBeenCalled()
	})

	it('ohne Stand des Schalters (alter Server-Stand) kein Schalter', () => {
		expect(knopf(seite(standFuer('aktiv')), 'hinweise-schalter').exists()).toBe(false)
	})

	it('gepflegte Inhalte: Link auf die öffentliche Änderungsliste', () => {
		const w = seite(standFuer('aktiv', { inhalte: [{ paket: 'codelisten', funktion: 'f1', zustand: 'aktuell', version: 1, stand: '2026-12-11', pruefen_bis: null, nutzbar_bis: null, letzter_abruf: null, letzter_fehler: null }] }))
		const link = knopf(w, 'inhalte-aenderungen')
		expect(link.text()).toContain('What has changed?')
		expect(link.attributes('href')).toBe('https://github.com/nexthostingdotnet/mailarchiv/blob/HEAD/CHANGELOG-INHALTE.md')
		expect(link.attributes('rel')).toBe('noreferrer noopener')
	})
})

describe('Funktionsliste mit drei Zuständen (W07) und Sprungziel #plus (K01)', () => {
	afterEach(() => {
		window.location.hash = ''
	})

	it('eingeschränkte Funktion: kein Haken, kein „(active)“, sichtbare Erklärung', () => {
		const w = seite(standFuer('test', {
			funktionen: [
				{ name: 'f1', titel: 'First function', an: true, eingeschraenkt: null },
				{ name: 'f2', titel: 'Second function', an: true, eingeschraenkt: 'In the free trial: quick check only' },
				{ name: 'f3', titel: 'Third function', an: false },
			],
		}))
		const zeile = (name: string) => w.find(`[data-test="funktionen"] li[data-funktion="${name}"]`)
		expect(zeile('f1').text()).toContain('✓')
		expect(zeile('f1').text()).toContain('(active)')
		expect(zeile('f2').text()).not.toContain('✓')
		expect(zeile('f2').text()).not.toContain('(active)')
		expect(zeile('f2').text()).toContain('(limited)')
		expect(zeile('f2').find('[data-test="eingeschraenkt"]').text()).toBe('In the free trial: quick check only')
		expect(zeile('f2').classes()).toContain('plus-seite__funktion--eingeschraenkt')
		expect(zeile('f3').text()).toContain('(not active)')
		expect(zeile('f3').find('[data-test="eingeschraenkt"]').exists()).toBe(false)
	})

	it('Abschnitt trägt id="plus" und ist per Skript fokussierbar', () => {
		const w = seite(standFuer('keine'))
		const abschnitt = w.find('#plus')
		expect(abschnitt.exists()).toBe(true)
		expect(abschnitt.attributes('tabindex')).toBe('-1')
	})

	it('Aufruf mit #plus setzt den Fokus auf den Abschnitt', async () => {
		window.location.hash = '#plus'
		const w = seite(standFuer('aktiv'))
		await flushPromises()
		expect(document.activeElement).toBe(w.find('#plus').element)
	})
})
