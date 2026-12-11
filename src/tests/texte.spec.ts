// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Daten in der Sprache des Nutzers (Nextcloud-Gebietsschema), nie fest eingebaut.
import { afterEach, describe, expect, it } from 'vitest'
import { datum, groesseDezimal, tagDatum } from '../texte.ts'

function sprache(locale: string, lang: string): void {
	// @nextcloud/l10n liest Sprache und Gebietsschema aus diesen globalen Werten (im Browser setzt Nextcloud sie)
	const g = globalThis as unknown as { _nc_l10n_locale: string, _nc_l10n_language: string }
	g._nc_l10n_locale = locale
	g._nc_l10n_language = lang
}

describe('tagDatum', () => {
	afterEach(() => sprache('en', 'en'))

	it('zeigt den Tag eines Siegels in der Sprache des Nutzers', () => {
		sprache('de_DE', 'de')
		expect(tagDatum('2026-12-09')).toBe('09.12.2026')
		sprache('en_US', 'en')
		expect(tagDatum('2026-12-09')).toBe('Dec 9, 2026')
	})

	it('lässt Unlesbares stehen und zeigt Leeres als Strich', () => {
		expect(tagDatum('gestern')).toBe('gestern')
		expect(tagDatum('2026-02-31')).toBe('2026-02-31')
		expect(tagDatum(null)).toBe('–')
		expect(tagDatum(undefined)).toBe('–')
	})

	it('Unix-Sekunden: gleiche Sprache wie der Tag', () => {
		sprache('de_DE', 'de')
		expect(datum(1796774400)).toMatch(/^\d{2}\.\d{2}\.\d{4}$/)
	})
})

describe('groesseDezimal', () => {
	afterEach(() => sprache('en', 'en'))
	it('zeigt Kontingente so, wie sie verkauft werden (1 GB = 10⁹ Bytes)', () => {
		sprache('en', 'en')
		expect(groesseDezimal(250_000_000_000)).toBe('250 GB')
		expect(groesseDezimal(1_000_000_000_000)).toBe('1 TB')
		expect(groesseDezimal(9_804)).toBe('9.8 KB')
		expect(groesseDezimal(512)).toBe('512 B')
	})
})
