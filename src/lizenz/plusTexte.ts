// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.3.0 – erzeugt aus pakete/lizenz/ui/plusTexte.ts, nicht hier ändern (node ops/lizenz-kopieren.mjs)
//
// Ein Satz je Fehler- bzw. Ablehnungsgrund (Quelltexte Englisch, übersetzt über l10n-quelle). Gründe siehe
// docs/SCHNITTSTELLE.md (grund) und LizenzFehler im PHP-Teil.
import { getCanonicalLocale, t } from '@nextcloud/l10n'

/** Technischer oder lokaler Fehler einer Aktion bzw. letzter Fehler der Hintergrundprüfung. */
export function fehlerText(grund: string): string {
	switch (grund) {
	case 'format':
		return t('mailarchiv', 'This does not look like a license key. Please copy it again from your customer area.')
	case 'pruefzeichen':
		return t('mailarchiv', 'This key contains a typo. Please check it character by character or copy it again.')
	case 'falsche_app':
		return t('mailarchiv', 'This key belongs to a different app.')
	case 'kein_schluessel':
		return t('mailarchiv', 'No license key is stored.')
	case 'schluessel_vorhanden':
		return t('mailarchiv', 'A license key is already stored. A trial is only possible without a key.')
	case 'gedrosselt':
	case 'server_429':
		return t('mailarchiv', 'Too many attempts right now. Please try again later.')
	case 'sodium_fehlt':
		return t('mailarchiv', 'The PHP extension sodium is missing on this server, so license answers cannot be verified.')
	case 'netz':
		return t('mailarchiv', 'Our license server could not be reached.')
	case 'server_5xx':
		return t('mailarchiv', 'Our license server reported an internal error.')
	case 'server_antwort':
	case 'antwort_ungueltig':
	case 'veraltet':
		return t('mailarchiv', 'The answer of the license server could not be verified. Nothing was changed.')
	case 'test_ohne_schluessel':
		return t('mailarchiv', 'The license server did not send a trial key. Nothing was changed.')
	default:
		return t('mailarchiv', 'The action failed. Nothing was changed.')
	}
}

/** Signierte Ablehnung des Lizenzservers (gueltig=false). */
export function ablehnungText(grund: string): string {
	switch (grund) {
	case 'unbekannt':
		return t('mailarchiv', 'Our license server does not know this key.')
	case 'abgelaufen':
		return t('mailarchiv', 'This license has ended.')
	case 'gesperrt':
		return t('mailarchiv', 'This license is blocked, usually because of an unpaid invoice.')
	case 'instanz_belegt':
		return t('mailarchiv', 'This key is already in use on another Nextcloud. One key works on one Nextcloud.')
	case 'umzug_limit':
		return t('mailarchiv', 'This key has been moved too often within one year. Please contact our support.')
	case 'falsche_app':
		return t('mailarchiv', 'This key belongs to a different app.')
	case 'test_verbraucht':
		return t('mailarchiv', 'The free trial has already been used for this Nextcloud.')
	case 'test_fortsetzen_max':
		// Lizenzserver: test_verbraucht mit Hinweis fortsetzen_max (nur für die eigene Nextcloud)
		return t('mailarchiv', 'The free trial was paused and continued 5 times already, so it cannot be continued again. You can buy Plus in our shop.')
	default:
		return t('mailarchiv', 'Our license server did not accept this key.')
	}
}

/** Hinweis aus Lizenz::hinweis(). */
export function hinweisText(hinweis: string): string {
	switch (hinweis) {
	case 'systemzeit':
		return t('mailarchiv', 'The clock of this server is behind the time of the last license answer. Please check the system time.')
	case 'speicher_ungueltig':
		return t('mailarchiv', 'The stored license answer could not be verified. Please check the license again.')
	case 'wird_geprueft':
		return t('mailarchiv', 'The license is being checked. Plus starts again as soon as our license server has answered.')
	case 'instanz_geaendert':
		return t('mailarchiv', 'The address or installation of this Nextcloud has changed. Plus is paused until the next license check.')
	case 'umzug_laeuft':
		return t('mailarchiv', 'This license is moving to another Nextcloud. Plus stays on here only until the end of the transition period.')
	case 'instanz_wechselt':
		return t('mailarchiv', 'This key switches back and forth between Nextcloud servers. We informed the buyer of the license.')
	case 'instanz_doppelt':
		return t('mailarchiv', 'Two installations seem to share this key (for example a copy or a restored backup). We informed the buyer of the license.')
	case 'zahlung_offen':
		return t('mailarchiv', 'An invoice for this license is open. Please pay it so that Plus is not paused.')
	case 'update_empfohlen':
		return t('mailarchiv', 'Please update this app soon.')
	default:
		return ''
	}
}

/** Anzeigename eines Inhaltspakets; unbekannte Pakete mit ihrem Namen */
export function inhaltName(paket: string): string {
	switch (paket) {
	case 'laenderprofile': return t('mailarchiv', 'Country profiles')
	case 'codelisten': return t('mailarchiv', 'Code lists')
	case 'aufbewahrung': return t('mailarchiv', 'Retention suggestions')
	case 'cra_fristen': return t('mailarchiv', 'CRA reporting deadlines')
	default: return paket
	}
}

/** Zustand eines Inhaltspakets in einem Satz */
export function inhaltZustand(i: { zustand: string, version: number | null, stand: string | null }): string {
	const werte = { version: String(i.version ?? ''), stand: datum(i.stand) }
	switch (i.zustand) {
	case 'aktuell': return t('mailarchiv', 'up to date (version {version} of {stand})', werte)
	case 'veraltet': return t('mailarchiv', 'in use (version {version} of {stand}), a newer check is due', werte)
	case 'abgelaufen': return t('mailarchiv', 'not renewed for too long, the built-in content is used')
	case 'ohne_plus': return t('mailarchiv', 'not included, the built-in content is used')
	case 'ungueltig': return t('mailarchiv', 'stored copy failed the check, it will be fetched again')
	default: return t('mailarchiv', 'not fetched yet, the built-in content is used')
	}
}

export function datum(iso: string | null): string {
	if (iso === null) {
		return ''
	}
	return new Date(iso).toLocaleDateString(getCanonicalLocale(), { day: 'numeric', month: 'long', year: 'numeric' })
}

export function datumZeit(iso: string | null): string {
	if (iso === null) {
		return ''
	}
	return new Date(iso).toLocaleString(getCanonicalLocale(), { day: 'numeric', month: 'long', year: 'numeric', hour: '2-digit', minute: '2-digit' })
}

/** Ganze Tage von jetzt bis iso, aufgerundet (Test läuft „noch 1 Tag“ bis zur letzten Sekunde). */
export function tageBis(iso: string | null, jetzt: string): number {
	if (iso === null) {
		return 0
	}
	return Math.max(0, Math.ceil((Date.parse(iso) - Date.parse(jetzt)) / 86400000))
}
