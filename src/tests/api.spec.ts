// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// API-Helfer: Fehlercodes aus OCS-Antworten, Filter für die Suche, Formular-Downloads mit CSRF-Token.
import { beforeEach, describe, expect, it, vi } from 'vitest'

const axiosMock = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() }))
const passwortMock = vi.hoisted(() => vi.fn())

vi.mock('@nextcloud/axios', () => ({
	default: axiosMock,
	isAxiosError: (e: unknown) => typeof e === 'object' && e !== null && 'isAxiosError' in e,
}))
vi.mock('@nextcloud/password-confirmation', () => ({ confirmPassword: passwortMock }))
vi.mock('@nextcloud/router', () => ({
	generateOcsUrl: (p: string) => '/ocs/v2.php' + p,
	generateUrl: (p: string) => '/index.php' + p,
}))

const { api, ApiFehler, appUrl, filterAusSuche, filterFuerApi, filterZumSpeichern, formularSenden, oauthStart } = await import('../api.ts')
const { fehlerText } = await import('../texte.ts')

function axiosFehler(status: number, data: unknown) {
	return { isAxiosError: true, response: { status, data } }
}

describe('api', () => {
	beforeEach(() => {
		vi.clearAllMocks()
	})

	it('liefert ocs.data', async () => {
		axiosMock.get.mockResolvedValue({ data: { ocs: { data: { treffer: [], gesamt: 0 } } } })
		await expect(api('get', 'mails', { q: 'x' })).resolves.toEqual({ treffer: [], gesamt: 0 })
		expect(axiosMock.get.mock.calls[0][0]).toContain('/apps/mailarchiv/api/v1/mails')
		expect(axiosMock.get.mock.calls[0][1]).toEqual({ params: { q: 'x' } })
	})

	it('wandelt 403 plus_noetig in ApiFehler mit Funktion', async () => {
		axiosMock.post.mockRejectedValue(axiosFehler(403, { ocs: { data: { fehler: 'plus_noetig', funktion: 'halt' } } }))
		const e = await api('post', 'verwaltung/halt', {}).catch((x: unknown) => x)
		expect(e).toBeInstanceOf(ApiFehler)
		expect(e).toMatchObject({ code: 'plus_noetig', status: 403, funktion: 'halt' })
		expect(fehlerText(e)).toContain('Plus')
	})

	it('meldet Paket voll mit eigenem Text', async () => {
		axiosMock.post.mockRejectedValue(axiosFehler(403, { ocs: { data: { fehler: 'paket_voll', funktion: 'postfaecher' } } }))
		const e = await api('post', 'verwaltung/postfaecher', {}).catch((x: unknown) => x)
		expect(e).toMatchObject({ code: 'paket_voll' })
		expect(fehlerText(e)).toContain('All mailboxes of your plan are in use')
	})

	it('404 ohne Code wird nicht_gefunden, Netzfehler wird netz', async () => {
		axiosMock.get.mockRejectedValueOnce(axiosFehler(404, ''))
		await expect(api('get', 'mails/9')).rejects.toMatchObject({ code: 'nicht_gefunden', status: 404 })
		axiosMock.get.mockRejectedValueOnce(new Error('offline'))
		await expect(api('get', 'mails/9')).rejects.toMatchObject({ code: 'netz', status: 0 })
	})

	it('fragt vor geschützten Aktionen das Passwort ab', async () => {
		axiosMock.post.mockResolvedValue({ data: { ocs: { data: { ok: true } } } })
		await api('post', 'verwaltung/pruefer', { name: 'x' }, true)
		expect(passwortMock).toHaveBeenCalledOnce()
		await api('post', 'verwaltung/halt/vorschau', {})
		expect(passwortMock).toHaveBeenCalledOnce()
	})

	it('bricht ab, wenn die Passwortbestätigung abgebrochen wird', async () => {
		const abbruch = new Error('abgebrochen')
		abbruch.name = 'PasswordConfirmationCancelledError'
		passwortMock.mockRejectedValueOnce(abbruch)
		const e = await api('post', 'verwaltung/pruefer', {}, true).catch((x: unknown) => x)
		expect(axiosMock.post).not.toHaveBeenCalled()
		expect(fehlerText(e)).toBe('Password confirmation was cancelled.')
	})
})

// Sicherheit-6 Nr. 153: Der OAuth-Start ist ein POST über @nextcloud/axios (das schickt das Requesttoken mit), kein Link
describe('oauthStart', () => {
	beforeEach(() => {
		vi.clearAllMocks()
	})

	it('startet per POST und liefert die Anmeldeadresse', async () => {
		axiosMock.post.mockResolvedValue({ status: 200, data: { adresse: 'https://login.microsoftonline.com/x/oauth2/v2.0/authorize?state=s' } })
		await expect(oauthStart(7)).resolves.toBe('https://login.microsoftonline.com/x/oauth2/v2.0/authorize?state=s')
		expect(axiosMock.post).toHaveBeenCalledOnce()
		expect(axiosMock.post.mock.calls[0][0]).toBe('/index.php/apps/mailarchiv/oauth/7/start')
		expect(axiosMock.get).not.toHaveBeenCalled()
	})

	it('nimmt nur https-Adressen an', async () => {
		axiosMock.post.mockResolvedValue({ status: 200, data: { adresse: 'javascript:alert(1)' } })
		await expect(oauthStart(7)).rejects.toMatchObject({ code: 'oauth_start' })
	})

	it('reicht den Fehlercode des Servers weiter', async () => {
		axiosMock.post.mockRejectedValue(axiosFehler(400, { fehler: 'verbindung_fehlt' }))
		await expect(oauthStart(7)).rejects.toMatchObject({ code: 'verbindung_fehlt', status: 400 })
	})
})

describe('filterFuerApi', () => {
	it('lässt leere Werte weg und wandelt Datum in Unix-Sekunden (ganzer Tag)', () => {
		const f = filterFuerApi({ q: 'rechnung', absender: '', von: '2026-01-01', bis: '2026-01-01', anhang: true, richtung: '' })
		expect(f.q).toBe('rechnung')
		expect(f.anhang).toBe(1)
		expect('absender' in f).toBe(false)
		expect('richtung' in f).toBe(false)
		expect(Number(f.bis) - Number(f.von)).toBe(86399)
	})

	it('ignoriert ungültige Daten', () => {
		expect(filterFuerApi({ von: 'kein-datum' })).toEqual({})
	})
})

describe('Gespeicherte Suche', () => {
	it('behält den Zeitraum (speichern, laden, anwenden)', () => {
		const maske = { q: 'rechnung', absender: '', von: '2026-01-01', bis: '2026-01-31', anhang: true }
		const gespeichert = filterZumSpeichern(maske)
		expect(gespeichert).toEqual({ q: 'rechnung', von: '2026-01-01', bis: '2026-01-31', anhang: true })
		expect(filterFuerApi(filterAusSuche(gespeichert))).toEqual(filterFuerApi(maske))
	})

	it('liest Suchen aus älteren Versionen (Zeitraum als Unix-Sekunden)', () => {
		const alt = filterFuerApi({ q: 'x', von: '2026-01-01', bis: '2026-01-31', anhang: true })
		expect(filterAusSuche(alt)).toMatchObject({ q: 'x', von: '2026-01-01', bis: '2026-01-31', anhang: true })
	})
})

describe('Downloads', () => {
	it('appUrl kodiert Parameter und lässt leere weg', () => {
		expect(appUrl('/mails/5/original', { einsicht: 3, leer: '', nichts: null })).toBe('/index.php/apps/mailarchiv/mails/5/original?einsicht=3')
	})

	it('formularSenden schickt das requesttoken mit', () => {
		(window as unknown as { OC: { requestToken: string } }).OC = { requestToken: 'token-123' }
		const submit = vi.spyOn(HTMLFormElement.prototype, 'submit').mockImplementation(() => undefined)
		formularSenden('/export', { filter: '{}' })
		expect(submit).toHaveBeenCalledOnce()
		const form = submit.mock.contexts[0] as HTMLFormElement
		expect(form.method.toLowerCase()).toBe('post')
		expect(form.action).toContain('/index.php/apps/mailarchiv/export')
		const werte = Object.fromEntries([...form.querySelectorAll('input')].map((i) => [i.name, i.value]))
		expect(werte).toEqual({ filter: '{}', requesttoken: 'token-123' })
		expect(document.body.contains(form)).toBe(false)
	})
})
