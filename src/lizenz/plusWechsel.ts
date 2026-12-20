// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.5.0 – erzeugt aus pakete/lizenz/ui/plusWechsel.ts, nicht hier ändern (node ops/lizenz-kopieren.mjs)

import { watch } from 'vue'
import { usePlus } from './usePlus.ts'

/**
 * Ruft `fn` auf, sobald sich der Plus-Stand in derselben Seite ändert (Test gestartet, Schlüssel eingegeben, Plan
 * gewechselt). Die Plus-Seite meldet das über plusAktualisieren(); die Verwaltung der App lädt dann ihren fachlichen
 * Stand neu, damit Plätze, gesperrte Knöpfe und Auswahlen ohne Neuladen der Seite stimmen (Prüfbericht 20.12., W06:
 * nach dem Teststart blieben „Neuer Eingang“ gesperrt und „0 von 1“ stehen).
 */
export function beiPlusWechsel(fn: () => void): void {
	const { stand } = usePlus()
	watch(() => [stand.value.zustand, stand.value.stufe, stand.value.plaetze, stand.value.funktionen.join(',')].join('|'), () => fn())
}
