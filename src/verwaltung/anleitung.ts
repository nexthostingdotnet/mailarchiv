// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Anleitungen zur Anmeldung mit Google bzw. Microsoft (Ratgeber im Blog von nexthosting.net). Deutsch unter /blog/,
// alle anderen Sprachen bekommen die englische Fassung unter /en/blog/. Reine Links, die App ruft dort nichts ab.

import { getLanguage } from '@nextcloud/l10n'

const SLUGS = {
	google: 'gmail-google-workspace-mailarchiv-verbinden',
	microsoft: 'microsoft-365-outlook-mailarchiv-verbinden',
} as const

export function anleitung(anbieter: 'google' | 'microsoft', sprache: string = getLanguage()): string {
	const deutsch = sprache === 'de' || sprache.startsWith('de_') || sprache.startsWith('de-')
	return 'https://nexthosting.net/' + (deutsch ? '' : 'en/') + 'blog/' + SLUGS[anbieter]
}
