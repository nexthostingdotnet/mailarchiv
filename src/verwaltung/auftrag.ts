// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Anzeige eines Import-Auftrags. `fortschritt` zählt verarbeitete Nachrichten; `gesamt` ist die Zahl der Nachrichten
// und null, solange sie nicht bekannt ist (die Dateigröße steht getrennt unter `bytes`). Ein Prozentwert erscheint
// nur, wenn beide Zahlen dieselbe Einheit haben (Prüfbericht 20.12., W10: „erledigt (0 %)“).
import { n, t } from '@nextcloud/l10n'

export interface Auftrag {
	id: number
	art: string
	zustand: string
	name: string
	postfach: number
	fortschritt: number
	/** Zahl der Nachrichten insgesamt, null wenn unbekannt */
	gesamt: number | null
	/** Größe der Quelldatei in Byte (nicht mit `fortschritt` vergleichbar) */
	bytes?: number
	ergebnis?: { neu?: number, bekannt?: number, uebersprungen?: number }
	fehler: string | null
}

/** Prozent nur bei gleicher Einheit (Nachrichten von Nachrichten), sonst null. */
export function auftragProzent(a: Pick<Auftrag, 'fortschritt' | 'gesamt'>): number | null {
	if (a.gesamt === null || a.gesamt === undefined || a.gesamt <= 0 || a.fortschritt < 0) {
		return null
	}
	return Math.min(100, Math.round(100 * a.fortschritt / a.gesamt))
}

/** Kurzer Text hinter dem Zustand: Prozent, bisher verarbeitete Nachrichten oder die Abschlusszeile. */
export function auftragInfo(a: Auftrag): string {
	if (a.zustand === 'fertig') {
		const e = a.ergebnis ?? {}
		const neu = e.neu ?? 0
		const bekannt = e.bekannt ?? 0
		const uebersprungen = e.uebersprungen ?? 0
		if (neu + bekannt + uebersprungen === 0) {
			return a.fortschritt > 0
				? n('mailarchiv', '%n message processed', '%n messages processed', a.fortschritt)
				: t('mailarchiv', 'No messages found in the file')
		}
		return t('mailarchiv', '{neu} added, {bekannt} already archived, {uebersprungen} skipped', { neu, bekannt, uebersprungen })
	}
	const prozent = auftragProzent(a)
	if (prozent !== null) {
		return t('mailarchiv', '{prozent} %', { prozent })
	}
	if (a.fortschritt > 0) {
		return n('mailarchiv', '%n message processed', '%n messages processed', a.fortschritt)
	}
	return ''
}
