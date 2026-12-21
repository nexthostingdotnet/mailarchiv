// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.5.1 – erzeugt aus pakete/lizenz/ui/tests/plusWechsel.spec.ts, nicht hier ändern (node ops/lizenz-kopieren.mjs)
import { afterEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import { beiPlusWechsel } from '../plusWechsel.ts'
import { plusAktualisieren, plusZuruecksetzen } from '../usePlus.ts'
import { standFuer } from './plusStand.ts'

vi.mock('@nextcloud/initial-state', () => ({
	loadState: (_app: string, _key: string, vorgabe: unknown) => vorgabe,
}))

afterEach(() => {
	plusZuruecksetzen()
})

describe('beiPlusWechsel: die Verwaltung lädt nach einem Planwechsel neu', () => {
	it('Test starten löst genau ein Neuladen aus', async () => {
		const neu = vi.fn()
		beiPlusWechsel(neu)
		plusAktualisieren(standFuer('test'))
		await nextTick()
		expect(neu).toHaveBeenCalledTimes(1)
	})

	it('anderer Plan (mehr Plätze) lädt neu, derselbe Stand nicht', async () => {
		const neu = vi.fn()
		plusAktualisieren(standFuer('aktiv'))
		beiPlusWechsel(neu)
		plusAktualisieren(standFuer('aktiv'))
		await nextTick()
		expect(neu).not.toHaveBeenCalled()
		plusAktualisieren(standFuer('aktiv', { plaetze: 25 }))
		await nextTick()
		expect(neu).toHaveBeenCalledTimes(1)
	})
})
