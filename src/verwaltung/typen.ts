// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Typen der Verwaltungs-API (lib/Controller/VerwaltungController.php).

export type PlusSchalter = Record<string, boolean>

export interface Verwaltung {
	admin: boolean
	plus: PlusSchalter
	app_url: string
}

export interface Zugriff {
	art: 'nutzer' | 'gruppe'
	wer: string
}

export interface Postfach {
	id: number
	name: string
	adresse: string
	art: 'imap' | 'journal' | 'import'
	host: string
	port: number | null
	sicherheit: string
	benutzer: string
	auth_art: string
	geheimnis_gesetzt: boolean
	/** Passwort, Anmeldung oder Geheimnis der Verbindung fehlt (z. B. nach occ mailarchiv:zugangsdaten-entfernen) */
	zugang_fehlt: boolean
	oauth_id: number | null
	zustand: 'aktiv' | 'pausiert' | 'pausiert_lizenz' | 'stillgelegt' | 'fehler'
	fehler_text: string | null
	fehler_seit: number | null
	takt_min: number
	letzter_lauf: number | null
	/** letzte erfolgreiche Abholung */
	letzter_erfolg: number | null
	naechster_lauf: number
	/** vor 0.8.0 mit Google- oder Microsoft-Anmeldung angelegt: läuft ohne Plus weiter */
	oauth_bestand: boolean
	/** ohne Plus pausiert, weil die Anmeldeart Plus braucht */
	plus_pause: string | null
	/** Einzelanmeldung abgelaufen oder widerrufen */
	neu_anmelden: boolean
	ordner_aus: string[]
	klasse_id: number | null
	server_loeschen_tage: number | null
	mails: number
	bytes: number
	uebersprungen: number
	heute: number
	zugriffe: Zugriff[]
}

export interface Kontingent {
	genutzt: number
	erlaubt: number | null
	plus: boolean
}

export interface OAuthVerbindung {
	id: number
	anbieter: 'microsoft' | 'google'
	name: string
	mandant: string
	client_id: string
	geheimnis_gesetzt: boolean
	/** E-Mail des Google-Dienstkontos, wenn hinterlegt */
	dienstkonto: string | null
}

export interface Klasse {
	id: number
	name: string
	monate: number
	beginn: 'jahresende' | 'datum'
	system: string | null
	aktiv: boolean
	mails: number
}

export interface Siegel {
	tag: string
	seq_bis: number
	kopf_hash: string
	mails: number
	bytes: number
	anker: string | null
	gemailt_an: number
	zeitstempel?: { zeit: number, serien: string, stelle: string, aussteller: string } | null
}

export interface ZeitstempelInfo {
	plus: boolean
	an: boolean
	eigen: boolean
	url: string
	wurzel_name: string | null
	standard: string
	standard_bereit: boolean
	stelle: string
	fehler: string | null
}

export interface Stand {
	postfaecher: Postfach[]
	kontingent: Kontingent
	mails: number
	bytes: number
	index_offen: number
	index_fehler: number
	letzte_abholung: number | null
	letzte_pruefung: number | null
	letzte_pruefung_ergebnis: string
	letztes_siegel: Siegel | null
	warnungen: { art: string, postfach?: string, bis?: string | null }[]
	einstellungen: {
		tagesgrenze: number
		revisor_gruppe: string
		auto_loeschen: boolean
		siegel_empfaenger: string
		anker_an: boolean
		lokale_server: boolean
		max_groesse_mb: number
		pruef_gb_tag: number
	}
	tagesgrenzen: number[]
	takte: number[]
	ports: number[]
	oauth_rueckleitung: string
	/** Plus-Merkmale, bei jeder Übersicht frisch (nach Teststart ohne Neuladen) */
	plus?: PlusSchalter
	oauth: OAuthVerbindung[]
	klassen: Klasse[]
}
