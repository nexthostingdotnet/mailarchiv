// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Import-Aufträge: Fortschritt und Gesamtwert müssen in derselben Einheit stehen (Prüfbericht 20.12., W10).
import { describe, expect, it } from 'vitest'
import { auftragInfo, auftragProzent } from '../auftrag.ts'
import type { Auftrag } from '../auftrag.ts'

function auftrag(teil: Partial<Auftrag>): Auftrag {
	return { id: 1, art: 'import', zustand: 'laeuft', name: 'Muster.eml', postfach: 1, fortschritt: 0, gesamt: null, fehler: null, ...teil }
}

describe('auftragProzent', () => {
	it('rechnet nie mit der Dateigröße: unbekannte Nachrichtenzahl gibt keinen Prozentwert', () => {
		// Fortschritt 1 Nachricht, Datei 338 Byte: früher „0 %“
		expect(auftragProzent(auftrag({ fortschritt: 1, gesamt: null, bytes: 338 }))).toBeNull()
	})

	it('rechnet bei gleicher Einheit und deckelt bei 100', () => {
		expect(auftragProzent(auftrag({ fortschritt: 1, gesamt: 4 }))).toBe(25)
		expect(auftragProzent(auftrag({ fortschritt: 9, gesamt: 4 }))).toBe(100)
		expect(auftragProzent(auftrag({ fortschritt: 1, gesamt: 0 }))).toBeNull()
	})
})

describe('auftragInfo', () => {
	it('zeigt bei laufendem Import ohne bekannte Gesamtzahl die verarbeitete Anzahl', () => {
		expect(auftragInfo(auftrag({ fortschritt: 1, gesamt: null, bytes: 338 }))).toBe('1 message processed')
		expect(auftragInfo(auftrag({ fortschritt: 12, gesamt: null }))).toBe('12 messages processed')
		expect(auftragInfo(auftrag({ fortschritt: 0 }))).toBe('')
	})

	it('zeigt bei Erfolg die Abschlusszeile statt 0 %', () => {
		const a = auftrag({ zustand: 'fertig', fortschritt: 1, gesamt: null, bytes: 338, ergebnis: { neu: 1, bekannt: 0, uebersprungen: 0 } })
		expect(auftragInfo(a)).toBe('1 added, 0 already archived, 0 skipped')
		expect(auftragInfo(a)).not.toContain('%')
	})

	it('nennt übersprungene und bereits vorhandene Nachrichten getrennt', () => {
		const a = auftrag({ zustand: 'fertig', fortschritt: 5, ergebnis: { neu: 3, bekannt: 2, uebersprungen: 4 } })
		expect(auftragInfo(a)).toBe('3 added, 2 already archived, 4 skipped')
	})

	it('kommt mit alten Aufträgen ohne Ergebnis zurecht', () => {
		expect(auftragInfo(auftrag({ zustand: 'fertig', fortschritt: 2 }))).toBe('2 messages processed')
		expect(auftragInfo(auftrag({ zustand: 'fertig', fortschritt: 0 }))).toBe('No messages found in the file')
	})
})
