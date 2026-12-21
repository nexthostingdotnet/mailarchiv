<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - Postfach anlegen oder ändern: Art, Anmeldung, Server, Verbindungstest mit Ordnerauswahl, Takt, Frist, Zugriffe.
-->
<template>
	<NcDialog :name="postfach ? t('mailarchiv', 'Edit mailbox') : t('mailarchiv', 'Connect mailbox')"
		size="normal"
		:buttons="knoepfe"
		@closing="emit('close')">
		<form class="pdialog" @submit.prevent="speichern">
			<label v-if="!postfach" class="pdialog__feld">
				<span>{{ t('mailarchiv', 'Type') }}</span>
				<select v-model="f.art">
					<option value="imap">{{ t('mailarchiv', 'IMAP mailbox (retrieve regularly)') }}</option>
					<option value="journal" :disabled="!plus.journal">{{ t('mailarchiv', 'Journal mailbox (Plus)') }}</option>
					<option value="import" :disabled="!plus.postfaecher">{{ t('mailarchiv', 'Only for imports (Plus)') }}</option>
				</select>
			</label>

			<NcTextField v-model="f.name" :label="t('mailarchiv', 'Display name')" required />
			<NcTextField v-model="f.adresse" type="email" :label="t('mailarchiv', 'Email address')" />

			<template v-if="f.art !== 'import'">
				<div class="pdialog__anbieter">
					<NcButton :disabled="!darf('google_nutzer')"
						:pressed="f.auth_art === 'google_nutzer'"
						@click="anmeldeartWaehlen('google_nutzer')">
						{{ t('mailarchiv', 'Sign in with Google') }}
					</NcButton>
					<NcButton :disabled="!darf('ms_nutzer')"
						:pressed="f.auth_art === 'ms_nutzer'"
						@click="anmeldeartWaehlen('ms_nutzer')">
						{{ t('mailarchiv', 'Sign in with Microsoft') }}
					</NcButton>
				</div>
				<PlusHinweis v-if="!plus.konto_anmeldung" funktion="konto_anmeldung" />
				<label class="pdialog__feld">
					<span>{{ t('mailarchiv', 'Login') }}</span>
					<select v-model="f.auth_art" @change="anmeldeartGewechselt">
						<option value="passwort">{{ t('mailarchiv', 'Password') }}</option>
						<option value="ms_app" :disabled="!darf('ms_app')">{{ plusText(t('mailarchiv', 'Microsoft 365 app access'), 'ms_app') }}</option>
						<option value="ms_nutzer" :disabled="!darf('ms_nutzer')">{{ plusText(t('mailarchiv', 'Microsoft 365 sign-in per mailbox'), 'ms_nutzer') }}</option>
						<option value="google_dienst" :disabled="!plus.google_dienstkonto">{{ t('mailarchiv', 'Google service account (Plus)') }}</option>
						<option value="google_nutzer" :disabled="!darf('google_nutzer')">{{ plusText(t('mailarchiv', 'Google sign-in per mailbox'), 'google_nutzer') }}</option>
					</select>
				</label>
				<NcNoteCard v-if="postfach?.plus_pause" type="info">
					{{ t('mailarchiv', 'Retrieval of this mailbox is paused: sign-in with Google or Microsoft is part of Plus. Nothing was deleted. It resumes automatically when Plus is active again.') }}
				</NcNoteCard>
				<label v-if="f.auth_art !== 'passwort'" class="pdialog__feld">
					<span>{{ t('mailarchiv', 'Connection') }}</span>
					<select v-model="f.oauth_id">
						<option v-for="v in passendeVerbindungen" :key="v.id" :value="v.id">{{ v.name }}</option>
					</select>
					<small v-if="passendeVerbindungen.length === 0" class="pdialog__hinweis">{{ t('mailarchiv', 'First add a connection for this provider below the list.') }}</small>
				</label>
				<Rueckleitung v-if="f.auth_art !== 'passwort'" :adresse="stand.oauth_rueckleitung" :anbieter="f.auth_art.startsWith('ms_') ? 'microsoft' : 'google'" />

				<div class="pdialog__zeile">
					<NcTextField v-model="f.host" class="pdialog__breit" :label="t('mailarchiv', 'IMAP server')" />
					<label class="pdialog__feld">
						<span>{{ t('mailarchiv', 'Port') }}</span>
						<select v-model.number="f.port">
							<option v-for="port in stand.ports" :key="port" :value="port">{{ port }}</option>
						</select>
					</label>
					<label class="pdialog__feld">
						<span>{{ t('mailarchiv', 'Security') }}</span>
						<select v-model="f.sicherheit">
							<option value="ssl">SSL/TLS</option>
							<option value="starttls">STARTTLS</option>
						</select>
					</label>
				</div>
				<NcTextField v-model="f.benutzer" :label="t('mailarchiv', 'User name')" autocomplete="off" />
				<NcPasswordField v-if="f.auth_art === 'passwort'"
					v-model="f.passwort"
					:label="postfach?.geheimnis_gesetzt ? t('mailarchiv', 'Password (leave empty to keep)') : t('mailarchiv', 'Password')"
					autocomplete="new-password" />

				<div v-if="f.auth_art === 'passwort'" class="pdialog__zeile">
					<NcButton :disabled="testLaeuft || !f.host || !f.benutzer || (!f.passwort && !postfach)" @click="testen">
						<template v-if="testLaeuft" #icon>
							<NcLoadingIcon :size="20" />
						</template>
						{{ t('mailarchiv', 'Test connection') }}
					</NcButton>
				</div>
				<NcNoteCard v-if="testFehler" type="error">
					{{ testFehler }}
				</NcNoteCard>

				<fieldset v-if="ordner.length" class="pdialog__ordner">
					<legend>{{ t('mailarchiv', 'Folders to archive') }}</legend>
					<NcCheckboxRadioSwitch v-for="o in ordner"
						:key="o.pfad"
						:model-value="!aus.includes(o.pfad.toLowerCase())"
						@update:model-value="(an: boolean) => ordnerSchalten(o.pfad, an)">
						{{ o.anzeige }} ({{ zahl(o.mails) }})
					</NcCheckboxRadioSwitch>
				</fieldset>

				<label class="pdialog__feld">
					<span>{{ t('mailarchiv', 'Retrieve every') }}</span>
					<select v-model.number="f.takt_min">
						<option v-for="m in stand.takte" :key="m" :value="m">{{ n('mailarchiv', '%n minute', '%n minutes', m) }}</option>
					</select>
				</label>
				<NcTextField v-if="f.art === 'journal'"
					v-model="f.server_loeschen_tage"
					type="number"
					:label="t('mailarchiv', 'Delete after days')"
					:helper-text="t('mailarchiv', 'Leave empty to never delete. Only mails that are verified in the archive are deleted on the mail server.')" />
			</template>

			<label v-if="plus.fristen" class="pdialog__feld">
				<span>{{ t('mailarchiv', 'Retention class') }}</span>
				<select v-model="f.klasse_id">
					<option :value="null">{{ t('mailarchiv', 'By rules / default') }}</option>
					<option v-for="k in stand.klassen" :key="k.id" :value="k.id">{{ k.name }}</option>
				</select>
			</label>

			<NcTextField v-model="zugriffe"
				:disabled="!admin"
				:label="t('mailarchiv', 'Who may read it')"
				:helper-text="t('mailarchiv', 'Separate entries with commas. Write groups as group:name, for example kim, group:pruefung')" />
			<p v-if="!admin" class="pdialog__hinweis">
				{{ t('mailarchiv', 'Only administrators decide who may read archived mails.') }}
			</p>
			<NcNoteCard v-else-if="niemandLiest" type="warning">
				{{ t('mailarchiv', 'Nobody is listed under “Who may read it”. The mails are archived, but nobody sees them in the archive until you add people or groups here.') }}
			</NcNoteCard>
			<div ref="fehlerFeld" role="alert">
				<NcNoteCard v-if="fehler" type="error">
					{{ fehler }}
				</NcNoteCard>
			</div>
		</form>
	</NcDialog>
</template>

<script setup lang="ts">
import type { PlusSchalter, Postfach, Stand, Zugriff } from './typen.ts'

import { showSuccess, showWarning } from '@nextcloud/dialogs'
import { loadState } from '@nextcloud/initial-state'
import { n, t } from '@nextcloud/l10n'
import { computed, nextTick, reactive, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcPasswordField from '@nextcloud/vue/components/NcPasswordField'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import PlusHinweis from './PlusHinweis.vue'
import Rueckleitung from './Rueckleitung.vue'
import { api, oauthStart } from '../api.ts'
import { fehlerText, zahl } from '../texte.ts'

const props = defineProps<{
	postfach: Postfach | null
	stand: Stand
	plus: PlusSchalter
}>()

const emit = defineEmits<{ close: [], gespeichert: [] }>()

interface Ordner {
	pfad: string
	anzeige: string
	mails: number
	vorgabe_aus: boolean
}

const p = props.postfach
const f = reactive({
	art: p?.art ?? 'imap',
	name: p?.name ?? '',
	adresse: p?.adresse ?? '',
	auth_art: p?.auth_art ?? 'passwort',
	oauth_id: p?.oauth_id ?? null as number | null,
	host: p?.host ?? '',
	port: p?.port ?? 993,
	sicherheit: p?.sicherheit ?? 'ssl',
	benutzer: p?.benutzer ?? '',
	passwort: '',
	takt_min: p?.takt_min ?? 15,
	server_loeschen_tage: p?.server_loeschen_tage === null || p?.server_loeschen_tage === undefined ? '' : String(p.server_loeschen_tage),
	klasse_id: p?.klasse_id ?? null as number | null,
})
const admin = loadState<{ admin: boolean }>('mailarchiv', 'verwaltung', { admin: false }).admin
const zugriffe = ref((p?.zugriffe ?? []).map(z => (z.art === 'gruppe' ? 'group:' + z.wer : z.wer)).join(', '))
/*
 * Leeres „Wer darf lesen“ ist erlaubt, aber selten gewollt: niemand sieht die Mails in der App. Bewusst KEINE Vorbelegung
 * mit der eigenen Kennung: Wer ein Postfach anbindet (oft die IT), ist nicht automatisch berechtigt, die Mails zu lesen.
 * Leserechte bleiben eine ausdrückliche Entscheidung. Journal-Postfächer brauchen den Eintrag nicht, dort sieht jede
 * Person ihre eigenen Mails über die Adresszuordnung.
 */
const niemandLiest = computed(() => (props.postfach?.art ?? f.art) !== 'journal' && zugriffe.value.trim() === '')
const aus = ref<string[]>(p ? [...p.ordner_aus] : [])
const ordnerGewaehlt = ref(p !== null && p.ordner_aus.length > 0)
const ordner = ref<Ordner[]>([])
const testLaeuft = ref(false)
const testFehler = ref('')
const fehler = ref('')
const speichertGerade = ref(false)
const fehlerFeld = ref<HTMLElement | null>(null)
// Der Dialog ist länger als der Bildschirm: Ein Fehler beim Speichern steht am Ende und muss ins Bild rücken
watch(fehler, async (text) => {
	if (text) {
		await nextTick()
		fehlerFeld.value?.scrollIntoView?.({ block: 'nearest' })
	}
})

const passendeVerbindungen = computed(() => props.stand.oauth.filter(v => (f.auth_art.startsWith('ms_') ? v.anbieter === 'microsoft' : v.anbieter === 'google')))

/** Anmeldearten mit Google oder Microsoft brauchen Plus; ein Postfach mit Bestandsschutz behält seine eigene. */
const KONTO_ANMELDUNG = ['ms_app', 'ms_nutzer', 'google_nutzer']

function darf(auth: string): boolean {
	return !KONTO_ANMELDUNG.includes(auth) || props.plus.konto_anmeldung === true || (p !== null && p.auth_art === auth && (p.oauth_bestand || p.plus_pause === null))
}

function plusText(text: string, auth: string): string {
	return props.plus.konto_anmeldung || darf(auth) ? text : t('mailarchiv', '{art} (Plus)', { art: text })
}

function anmeldeartWaehlen(auth: string): void {
	if (!darf(auth)) {
		return
	}
	f.auth_art = auth
	f.host = ''
	anmeldeartGewechselt()
}

/** Nach dem Speichern gleich zur Anmeldung beim Anbieter, wenn das Postfach (noch) keine gültige Anmeldung hat. */
const anmeldenNachSpeichern = computed(() => (f.auth_art === 'ms_nutzer' || f.auth_art === 'google_nutzer') && darf(f.auth_art)
	&& (p === null || p.auth_art !== f.auth_art || p.neu_anmelden || f.oauth_id !== p.oauth_id))

function anmeldeartGewechselt(): void {
	if (f.auth_art.startsWith('ms_') && !f.host) {
		f.host = 'outlook.office365.com'
	}
	if (f.auth_art.startsWith('google_') && !f.host) {
		f.host = 'imap.gmail.com'
	}
	// bei Google und Microsoft ist der Benutzername die E-Mail-Adresse des Postfachs
	if (f.auth_art !== 'passwort' && !f.benutzer) {
		f.benutzer = f.adresse
	}
	f.oauth_id = passendeVerbindungen.value[0]?.id ?? null
}

async function testen(): Promise<void> {
	testLaeuft.value = true
	testFehler.value = ''
	try {
		const daten: Record<string, unknown> = { host: f.host, port: f.port, sicherheit: f.sicherheit, benutzer: f.benutzer, passwort: f.passwort }
		if (props.postfach && !f.passwort) {
			daten.id = props.postfach.id
		}
		const r = await api<{ ordner: Ordner[] }>('post', 'verwaltung/postfaecher/test', daten)
		ordner.value = r.ordner
		if (!ordnerGewaehlt.value) {
			aus.value = r.ordner.filter(o => o.vorgabe_aus).map(o => o.pfad.toLowerCase())
		}
	} catch (e) {
		testFehler.value = fehlerText(e)
	} finally {
		testLaeuft.value = false
	}
}

function ordnerSchalten(pfad: string, an: boolean): void {
	ordnerGewaehlt.value = true
	const k = pfad.toLowerCase()
	aus.value = an ? aus.value.filter(x => x !== k) : [...aus.value, k]
}

function zugriffListe(): Zugriff[] {
	return zugriffe.value.split(',').map(x => x.trim()).filter(x => x !== '').map(x => (x.startsWith('group:')
		? { art: 'gruppe' as const, wer: x.slice(6).trim() }
		: { art: 'nutzer' as const, wer: x }))
}

async function speichern(): Promise<void> {
	if (speichertGerade.value) {
		return
	}
	speichertGerade.value = true
	fehler.value = ''
	const d: Record<string, unknown> = {
		name: f.name,
		adresse: f.adresse,
		auth_art: f.auth_art,
		host: f.host,
		port: f.port,
		sicherheit: f.sicherheit,
		benutzer: f.benutzer || (f.auth_art !== 'passwort' ? f.adresse : ''),
		takt_min: f.takt_min,
		server_loeschen_tage: f.server_loeschen_tage === '' ? null : Number(f.server_loeschen_tage),
	}
	if (f.auth_art !== 'passwort') {
		d.oauth_id = f.oauth_id
	}
	if (f.passwort) {
		d.passwort = f.passwort
	}
	if (ordnerGewaehlt.value || ordner.value.length) {
		d.ordner_aus = aus.value
	}
	if (props.plus.fristen) {
		d.klasse_id = f.klasse_id
	}
	try {
		let id: number
		if (props.postfach) {
			id = props.postfach.id
			await api('put', 'verwaltung/postfaecher/' + id, { postfach: d })
			if (admin) {
				await api('put', 'verwaltung/postfaecher/' + id + '/zugriffe', { zugriffe: zugriffListe() })
			}
		} else {
			d.art = f.art
			id = (await api<{ id: number }>('post', 'verwaltung/postfaecher', { postfach: d, zugriffe: admin ? zugriffListe() : [] })).id
		}
		f.passwort = ''
		const niemand = admin && niemandLiest.value
		if (anmeldenNachSpeichern.value) {
			// Gespeichert ist es schon; scheitert der Start, kann man sich später über „Neu anmelden“ anmelden
			try {
				window.location.assign(await oauthStart(id))
				return
			} catch (e) {
				fehler.value = fehlerText(e)
				emit('gespeichert')
				return
			}
		}
		if (niemand) {
			showWarning(t('mailarchiv', 'Mailbox saved. Nobody may read its mails yet: add people or groups under “Who may read it”.'))
		} else {
			showSuccess(t('mailarchiv', 'Mailbox saved.'))
		}
		emit('gespeichert')
	} catch (e) {
		fehler.value = fehlerText(e)
	} finally {
		speichertGerade.value = false
	}
}

const knoepfe = computed(() => [
	{ label: t('mailarchiv', 'Cancel'), callback: (): undefined => undefined },
	{
		label: anmeldenNachSpeichern.value ? t('mailarchiv', 'Save and sign in') : t('mailarchiv', 'Save'),
		variant: 'primary' as const,
		disabled: f.name.trim() === '' || speichertGerade.value,
		// Dialog offen lassen, bis gespeichert ist (Fehler sollen sichtbar bleiben)
		callback: (): false => {
			speichern()
			return false
		},
	},
])
</script>

<style scoped>
.pdialog__hinweis {
	margin: 0;
	color: var(--color-text-maxcontrast);
}

.pdialog {
	display: flex;
	flex-direction: column;
	gap: 10px;
	padding-bottom: 8px;
}

.pdialog__feld {
	display: flex;
	flex-direction: column;
	gap: 2px;
}

.pdialog__feld span,
.pdialog__hinweis {
	color: var(--color-text-maxcontrast);
}

.pdialog__zeile {
	display: flex;
	flex-wrap: wrap;
	align-items: flex-end;
	gap: 8px;
}

.pdialog__breit {
	flex: 1 1 200px;
}

.pdialog__anbieter {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
}

.pdialog__ordner {
	max-height: 240px;
	overflow-y: auto;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
	padding: 4px 8px;
}
</style>
