// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Arten und Quellen des Dateiarchivs mit Anzeigenamen (ohne Netz-Abhängigkeiten, auch für src/workflow.ts).
// Muss zu lib/Datei/DateiArt.php passen.
import { t } from '@nextcloud/l10n'

export const ARTEN = ['beleg', 'erechnung', 'vertrag', 'brief', 'abschluss', 'sonstiges'] as const
export type Art = typeof ARTEN[number]

export function artName(art: string): string {
	const namen: Record<string, () => string> = {
		auto: () => t('mailarchiv', 'Detect automatically'),
		beleg: () => t('mailarchiv', 'Receipt'),
		erechnung: () => t('mailarchiv', 'E-invoice'),
		vertrag: () => t('mailarchiv', 'Contract'),
		brief: () => t('mailarchiv', 'Business letter'),
		abschluss: () => t('mailarchiv', 'Annual accounts'),
		sonstiges: () => t('mailarchiv', 'Other document'),
	}
	return namen[art] ? namen[art]() : art
}

export function quelleName(quelle: string): string {
	const namen: Record<string, () => string> = {
		hochladen: () => t('mailarchiv', 'Upload'),
		ordner: () => t('mailarchiv', 'Input folder'),
		regel: () => t('mailarchiv', 'Flow rule'),
		occ: () => t('mailarchiv', 'Command line'),
	}
	return namen[quelle] ? namen[quelle]() : quelle
}
