// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.5.1 – erzeugt aus pakete/lizenz/ui/usePlus.ts, nicht hier ändern (node ops/lizenz-kopieren.mjs)
//
// Plus-Stand für den Rest der App (Plus-Markierungen, ausgegraute Knöpfe). Liest den Kurzstand „lizenz“, den jeder
// Seiten-Controller der App mit Uebersicht::bereitstellen() mitgibt. NUR Anzeige: Ob eine Plus-Aktion erlaubt ist,
// entscheidet immer der Server ($lizenz->hat('<funktion>')).
import { loadState } from '@nextcloud/initial-state'
import { computed, readonly, ref } from 'vue'
import type { PlusStand, Zustand } from './lizenzApi.ts'

export interface PlusKurz {
	zustand: Zustand
	art: string | null
	stufe: string | null
	plaetze: number | null
	funktionen: string[]
	frist_bis: string | null
	/** Ende der Laufzeit (Test oder bezahlt), nur solange Plus läuft; für den Kurzstatus */
	gueltig_bis?: string | null
	/** kein Schlüssel und hier nie ein Test gelaufen: Plus-Hinweise bieten den kostenlosen Test an */
	test_moeglich?: boolean
	/** Nextcloud-Admin (nur Anzeige) */
	admin?: boolean
	/** Entwicklung: Testserver statt Lizenzserver (nur für Admins gesetzt) */
	testserver?: boolean
}

const LEER: PlusKurz = { zustand: 'keine', art: null, stufe: null, plaetze: null, funktionen: [], frist_bis: null }

const stand = ref<PlusKurz | null>(null)

function laden(): PlusKurz {
	if (stand.value === null) {
		stand.value = loadState<PlusKurz>('mailarchiv', 'lizenz', LEER)
	}
	return stand.value
}

/** Nach einer Aktion auf der Plus-Seite: Markierungen in derselben Seite sofort angleichen. */
export function plusAktualisieren(neu: PlusStand): void {
	stand.value = {
		zustand: neu.zustand,
		art: neu.plus_an ? neu.art : null,
		stufe: neu.stufe,
		plaetze: neu.plaetze,
		funktionen: neu.funktionen.filter((f) => f.an).map((f) => f.name),
		frist_bis: neu.plus_an ? neu.frist_bis : null,
		gueltig_bis: neu.plus_an ? neu.gueltig_bis : null,
		test_moeglich: neu.schluessel_verdeckt === null && neu.test_genutzt !== true && !neu.test_fortsetzen_bis,
		admin: neu.echter_admin ?? stand.value?.admin,
		testserver: neu.testmodus === true && (neu.echter_admin ?? stand.value?.admin) === true,
	}
}

export function usePlus() {
	laden()
	const aktuell = computed(() => stand.value ?? LEER)
	return {
		stand: readonly(aktuell),
		/** Plus läuft (test, aktiv, kulanz). */
		plusAn: computed(() => ['test', 'aktiv', 'kulanz'].includes(aktuell.value.zustand)),
		/** Funktion freigeschaltet? Nur für die Anzeige. */
		hat: (funktion: string): boolean => aktuell.value.funktionen.includes(funktion),
		/** Kostenloser Test möglich (Plus-Hinweise an gesperrten Stellen). */
		testMoeglich: computed(() => aktuell.value.test_moeglich === true),
		/** Nextcloud-Admin, nur für die Anzeige */
		admin: computed(() => aktuell.value.admin === true),
		/** Plätze laut Lizenz: null = keine Lizenz, 0 = unbegrenzt. */
		plaetze: computed(() => aktuell.value.plaetze),
	}
}

/** Nur für Tests. */
export function plusZuruecksetzen(): void {
	stand.value = null
}
