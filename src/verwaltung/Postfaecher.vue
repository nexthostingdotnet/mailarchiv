<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - Postfächer anbinden und verwalten, Microsoft-/Google-Zugänge, Journal-Kennungen, Sammelanlage, Import.
  - Passwörter gehen nur beim Speichern an den Server und stehen danach nie wieder im Browser.
-->
<template>
	<div class="postfaecher">
		<div class="postfaecher__kopf">
			<p>
				{{ kontingentText }}
				<span v-if="!plus.postfaecher"> {{ t('mailarchiv', 'Without Plus one mailbox can be archived.') }}</span>
			</p>
			<NcButton variant="primary" @click="neu()">
				<template #icon>
					<IconPlus :size="20" />
				</template>
				{{ t('mailarchiv', 'Connect mailbox') }}
			</NcButton>
		</div>

		<NcNoteCard v-if="oauthMeldung" :type="oauthMeldung.typ">
			{{ oauthMeldung.text }}
		</NcNoteCard>

		<NcNoteCard v-if="ohneZugang.length" type="error">
			{{ n('mailarchiv', 'Access data is missing for %n mailbox. Nothing is archived from it until you enter the password again or sign in with the provider again.', 'Access data is missing for %n mailboxes. Nothing is archived from them until you enter the passwords again or sign in with the provider again.', ohneZugang.length) }}
		</NcNoteCard>

		<table v-if="stand.postfaecher.length" class="postfaecher__tabelle">
			<thead>
				<tr>
					<th scope="col">
						{{ t('mailarchiv', 'Mailbox') }}
					</th>
					<th scope="col">
						{{ t('mailarchiv', 'Type') }}
					</th>
					<th scope="col">
						{{ t('mailarchiv', 'State') }}
					</th>
					<th scope="col" class="zahl">
						{{ t('mailarchiv', 'Mails') }}
					</th>
					<th scope="col">
						<span class="hidden-visually">{{ t('mailarchiv', 'Actions') }}</span>
					</th>
				</tr>
			</thead>
			<tbody>
				<tr v-for="p in stand.postfaecher" :key="p.id">
					<th scope="row">
						{{ p.name }}
						<div class="postfaecher__klein">
							{{ p.adresse }}
						</div>
						<div v-if="p.zugang_fehlt" class="postfaecher__fehler">
							{{ t('mailarchiv', 'Access data missing') }}
						</div>
						<div v-if="p.neu_anmelden && p.zustand !== 'stillgelegt' && !p.zugang_fehlt" class="postfaecher__fehler">
							{{ t('mailarchiv', 'Sign-in expired or revoked.') }}
							<NcButton v-if="!p.plus_pause"
								variant="tertiary"
								size="small"
								@click="anmelden(p.id)">
								{{ t('mailarchiv', 'Sign in again') }}
							</NcButton>
						</div>
						<div v-else-if="p.zustand === 'fehler' && p.fehler_text" class="postfaecher__fehler">
							{{ p.fehler_text }}
						</div>
						<div v-if="p.plus_pause" class="postfaecher__klein">
							{{ t('mailarchiv', 'Paused: sign-in with Google or Microsoft is part of Plus. Nothing was deleted.') }}
						</div>
						<div v-if="p.art !== 'import'" class="postfaecher__klein">
							{{ t('mailarchiv', 'Last retrieved: {zeit}', { zeit: datumZeit(p.letzter_erfolg) }) }}
							· {{ t('mailarchiv', 'Next retrieval: {zeit}', { zeit: naechste(p) }) }}
						</div>
					</th>
					<td>{{ artText(p.art) }}</td>
					<td><ZustandMarke :zustand="p.zustand" /></td>
					<td class="zahl">
						{{ zahl(p.mails) }}<span v-if="p.uebersprungen" class="postfaecher__klein"> ({{ n('mailarchiv', '%n skipped', '%n skipped', p.uebersprungen) }})</span>
					</td>
					<td class="postfaecher__aktionen">
						<NcActions :aria-label="t('mailarchiv', 'Actions for {name}', { name: p.name })">
							<NcActionButton close-after-click @click="bearbeiten(p)">
								{{ t('mailarchiv', 'Edit') }}
							</NcActionButton>
							<NcActionButton v-if="p.art === 'imap' && p.zustand !== 'stillgelegt'" close-after-click @click="abholen(p)">
								{{ t('mailarchiv', 'Retrieve now') }}
							</NcActionButton>
							<NcActionButton v-if="(p.auth_art === 'ms_nutzer' || p.auth_art === 'google_nutzer') && !p.plus_pause" close-after-click @click="anmelden(p.id)">
								{{ t('mailarchiv', 'Sign in with provider') }}
							</NcActionButton>
							<NcActionButton v-if="p.zustand === 'aktiv' || p.zustand === 'fehler'" close-after-click @click="zustand(p, 'pausiert')">
								{{ t('mailarchiv', 'Pause') }}
							</NcActionButton>
							<NcActionButton v-if="p.zustand === 'pausiert' || p.zustand === 'stillgelegt'" close-after-click @click="zustand(p, 'aktiv')">
								{{ t('mailarchiv', 'Resume') }}
							</NcActionButton>
							<NcActionButton v-if="p.zustand !== 'stillgelegt'" close-after-click @click="zustand(p, 'stillgelegt')">
								{{ t('mailarchiv', 'Shut down (frees a place, mails stay)') }}
							</NcActionButton>
						</NcActions>
					</td>
				</tr>
			</tbody>
		</table>

		<!-- Microsoft 365 / Google -->
		<h3>{{ t('mailarchiv', 'Microsoft 365 and Google connections') }}</h3>
		<p v-if="!plus.konto_anmeldung" class="postfaecher__klein">
			<PlusHinweis funktion="konto_anmeldung" />
		</p>
		<Rueckleitung class="postfaecher__rueckleitung" :adresse="stand.oauth_rueckleitung" />
		<ul class="postfaecher__liste">
			<li v-for="v in stand.oauth" :key="v.id">
				<strong>{{ v.name }}</strong> – {{ v.anbieter === 'microsoft' ? 'Microsoft 365' : 'Google' }}
				<span v-if="v.dienstkonto" class="postfaecher__klein">({{ t('mailarchiv', 'service account {mail}', { mail: v.dienstkonto }) }})</span>
				<NcButton variant="tertiary" @click="oauthLoeschen(v.id)">
					{{ t('mailarchiv', 'Remove') }}
				</NcButton>
			</li>
		</ul>
		<details class="postfaecher__aufklapp">
			<summary>{{ t('mailarchiv', 'Add connection') }}</summary>
			<div class="postfaecher__formular">
				<label class="postfaecher__feld">
					<span>{{ t('mailarchiv', 'Provider') }}</span>
					<select v-model="oauthForm.anbieter">
						<option value="microsoft">Microsoft 365</option>
						<option value="google">Google Workspace</option>
					</select>
				</label>
				<NcTextField v-model="oauthForm.name" :label="t('mailarchiv', 'Name')" />
				<NcTextField v-if="oauthForm.anbieter === 'microsoft'" v-model="oauthForm.mandant" :label="t('mailarchiv', 'Tenant ID or domain')" />
				<NcTextField v-model="oauthForm.client_id" :label="t('mailarchiv', 'Client ID')" />
				<NcPasswordField v-model="oauthForm.client_geheimnis" :label="t('mailarchiv', 'Client secret')" autocomplete="new-password" />
				<NcTextArea v-if="oauthForm.anbieter === 'google'"
					v-model="oauthForm.dienstkonto"
					:label="t('mailarchiv', 'Service account key (JSON, Plus, optional)')"
					resize="vertical" />
				<NcButton :disabled="!oauthForm.name || !oauthForm.client_id" @click="oauthSpeichern">
					{{ t('mailarchiv', 'Save connection') }}
				</NcButton>
			</div>
		</details>

		<!-- Journal -->
		<template v-if="plus.journal">
			<h3>{{ t('mailarchiv', 'Journal: addresses per person') }}</h3>
			<p class="postfaecher__klein">
				{{ t('mailarchiv', 'One line per address: Nextcloud user;email address. Journal mails are shown to the person whose address appears in them.') }}
			</p>
			<NcTextArea v-model="kennungenText"
				:label="t('mailarchiv', 'Addresses')"
				:disabled="!admin"
				resize="vertical" />
			<p v-if="!admin" class="postfaecher__klein">
				{{ t('mailarchiv', 'Only administrators decide who may read archived mails.') }}
			</p>
			<NcButton :disabled="!admin" @click="kennungenSpeichern">
				{{ t('mailarchiv', 'Save addresses') }}
			</NcButton>
		</template>

		<!-- Sammelanlage -->
		<template v-if="plus.postfaecher">
			<h3>{{ t('mailarchiv', 'Connect many mailboxes at once') }}</h3>
			<details class="postfaecher__aufklapp">
				<summary>{{ t('mailarchiv', 'Import list') }}</summary>
				<p class="postfaecher__klein">
					{{ t('mailarchiv', 'One line per mailbox: address;Nextcloud user;password (password only for password login). Server and login type come from the fields below.') }}
				</p>
				<div class="postfaecher__formular">
					<NcTextField v-model="sammel.host" :label="t('mailarchiv', 'IMAP server')" />
					<label class="postfaecher__feld">
						<span>{{ t('mailarchiv', 'Login') }}</span>
						<select v-model="sammel.auth_art">
							<option value="passwort">{{ t('mailarchiv', 'Password') }}</option>
							<option v-if="plus.konto_anmeldung" value="ms_app">{{ t('mailarchiv', 'Microsoft 365 app access (no passwords)') }}</option>
							<option v-if="plus.google_dienstkonto" value="google_dienst">{{ t('mailarchiv', 'Google service account (no passwords)') }}</option>
						</select>
					</label>
					<label v-if="sammel.auth_art !== 'passwort'" class="postfaecher__feld">
						<span>{{ t('mailarchiv', 'Connection') }}</span>
						<select v-model="sammel.oauth_id">
							<option v-for="v in stand.oauth" :key="v.id" :value="v.id">{{ v.name }}</option>
						</select>
					</label>
					<NcTextArea v-model="sammel.csv" :label="t('mailarchiv', 'List')" resize="vertical" />
					<NcButton :disabled="!sammel.csv.trim()" @click="sammelAnlegen">
						{{ t('mailarchiv', 'Connect all') }}
					</NcButton>
				</div>
			</details>
		</template>

		<!-- Import -->
		<h3>{{ t('mailarchiv', 'Import old mails') }}</h3>
		<p class="postfaecher__klein">
			{{ t('mailarchiv', 'Import .eml, .mbox or .zip files from your own files into a mailbox of the archive. The import runs in the background and can be resumed.') }}
		</p>
		<div class="postfaecher__formular postfaecher__formular--zeile">
			<label class="postfaecher__feld">
				<span>{{ t('mailarchiv', 'Into mailbox') }}</span>
				<select v-model="import_.postfach">
					<option v-for="p in stand.postfaecher" :key="p.id" :value="p.id">{{ p.name }}</option>
				</select>
			</label>
			<NcTextField v-model="import_.pfad" :label="t('mailarchiv', 'Path in your files, e.g. /Archive/2019.mbox')" />
			<NcButton :disabled="!import_.postfach || !import_.pfad" @click="importStarten">
				{{ t('mailarchiv', 'Start import') }}
			</NcButton>
		</div>
		<ul v-if="auftraege.length" class="postfaecher__liste">
			<li v-for="a in auftraege" :key="a.id">
				{{ a.name || ('#' + a.id) }} – {{ auftragZustand(a.zustand) }}
				<span v-if="auftragInfo(a)" class="postfaecher__auftrag-info" :role="a.zustand === 'laeuft' ? 'status' : undefined">· {{ auftragInfo(a) }}</span>
				<span v-if="a.fehler" class="postfaecher__fehler">{{ fehlerText(new ApiFehler(a.fehler, 200)) }}</span>
				<NcButton v-if="a.zustand === 'wartet' || a.zustand === 'laeuft'" variant="tertiary" @click="auftragAbbrechen(a.id)">
					{{ t('mailarchiv', 'Cancel') }}
				</NcButton>
			</li>
		</ul>

		<PostfachDialog v-if="dialog"
			:postfach="dialog.postfach"
			:stand="stand"
			:plus="plus"
			@close="dialog = null"
			@gespeichert="dialog = null; emit('neu')" />
	</div>
</template>

<script setup lang="ts">
import type { PlusSchalter, Postfach, Stand } from './typen.ts'

import { showError, showSuccess } from '@nextcloud/dialogs'
import { loadState } from '@nextcloud/initial-state'
import { n, t } from '@nextcloud/l10n'
import { computed, onMounted, reactive, ref } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcActions from '@nextcloud/vue/components/NcActions'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcPasswordField from '@nextcloud/vue/components/NcPasswordField'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import IconPlus from 'vue-material-design-icons/Plus.vue'
import PlusHinweis from './PlusHinweis.vue'
import PostfachDialog from './PostfachDialog.vue'
import Rueckleitung from './Rueckleitung.vue'
import ZustandMarke from './ZustandMarke.vue'
import { api, ApiFehler, oauthStart } from '../api.ts'
import { datumZeit, fehlerText, zahl } from '../texte.ts'
import { auftragInfo } from './auftrag.ts'
import type { Auftrag } from './auftrag.ts'

const props = defineProps<{
	stand: Stand
	plus: PlusSchalter
}>()

const emit = defineEmits<{ neu: [] }>()

const dialog = ref<{ postfach: Postfach | null } | null>(null)
const oauthForm = reactive({ anbieter: 'microsoft', name: '', mandant: '', client_id: '', client_geheimnis: '', dienstkonto: '' })
const kennungenText = ref('')
const admin = loadState<{ admin: boolean }>('mailarchiv', 'verwaltung', { admin: false }).admin
const sammel = reactive({ host: 'outlook.office365.com', auth_art: 'passwort', oauth_id: null as number | null, csv: '' })
const import_ = reactive({ postfach: null as number | null, pfad: '' })
const auftraege = ref<Auftrag[]>([])

const oauthMeldung = computed(() => {
	const o = new URLSearchParams(window.location.search).get('oauth')
	if (o === 'ok') {
		return { typ: 'success' as const, text: t('mailarchiv', 'The sign-in with the provider worked. The mailbox will be retrieved shortly.') }
	}
	if (o === 'abgebrochen') {
		return { typ: 'warning' as const, text: t('mailarchiv', 'The sign-in with the provider was cancelled.') }
	}
	if (o === 'plus') {
		return { typ: 'warning' as const, text: t('mailarchiv', 'Sign-in with Google or Microsoft is part of Plus. Nothing was changed.') }
	}
	if (o === 'fehler') {
		return { typ: 'error' as const, text: t('mailarchiv', 'The sign-in with the provider failed. Please try again.') }
	}
	return null
})

// Sicherheit-6 Nr. 126: Zugangsdaten bleiben beim Deaktivieren; fehlen sie (occ mailarchiv:zugangsdaten-entfernen), deutlich zeigen
const ohneZugang = computed(() => props.stand.postfaecher.filter(p => p.zugang_fehlt && p.zustand !== 'stillgelegt'))

const kontingentText = computed(() => {
	const k = props.stand.kontingent
	return k.erlaubt === null
		? t('mailarchiv', '{genutzt} mailboxes archived.', { genutzt: k.genutzt })
		: t('mailarchiv', '{genutzt} of {erlaubt} mailboxes of your plan in use.', { genutzt: k.genutzt, erlaubt: k.erlaubt })
})

/** Nächste Abholung: der Hintergrundjob läuft alle 5 Minuten und nimmt dann alle fälligen Postfächer. */
function naechste(p: Postfach): string {
	if (p.plus_pause || (p.zustand !== 'aktiv' && p.zustand !== 'fehler')) {
		return t('mailarchiv', 'paused')
	}
	if (p.neu_anmelden || p.zugang_fehlt) {
		return t('mailarchiv', 'after signing in again')
	}
	return p.naechster_lauf <= Date.now() / 1000 ? t('mailarchiv', 'within 5 minutes') : datumZeit(p.naechster_lauf)
}

function artText(art: string): string {
	return ({ imap: 'IMAP', journal: t('mailarchiv', 'Journal'), import: t('mailarchiv', 'Import only') } as Record<string, string>)[art] ?? art
}

function auftragZustand(z: string): string {
	return ({
		wartet: t('mailarchiv', 'waiting'),
		laeuft: t('mailarchiv', 'running'),
		fertig: t('mailarchiv', 'done'),
		fehler: t('mailarchiv', 'failed'),
		abgebrochen: t('mailarchiv', 'cancelled'),
	} as Record<string, string>)[z] ?? z
}

function neu(): void {
	dialog.value = { postfach: null }
}

function bearbeiten(p: Postfach): void {
	dialog.value = { postfach: p }
}

/** Anmeldung beim Anbieter: Start per POST mit Requesttoken, dann zur Anmeldeseite des Anbieters (Sicherheit-6 Nr. 153). */
async function anmelden(id: number): Promise<void> {
	try {
		window.location.assign(await oauthStart(id))
	} catch {
		showError(t('mailarchiv', 'The sign-in with the provider failed. Please try again.'))
	}
}

async function abholen(p: Postfach): Promise<void> {
	try {
		const r = await api<{ neu: number, bekannt: number, fertig: boolean, fehler: string | null }>('post', 'verwaltung/postfaecher/' + p.id + '/abholen')
		if (r.fehler) {
			// Die Abholung meldet Fehler des Mailservers mit Status 200, damit der Stand der Zeile mitkommt
			showError(fehlerText(new ApiFehler(r.fehler, 200)))
			emit('neu')
			return
		}
		showSuccess(r.fertig
			? n('mailarchiv', '%n new mail archived.', '%n new mails archived.', r.neu)
			: n('mailarchiv', '%n new mail archived so far, the rest follows in the background.', '%n new mails archived so far, the rest follows in the background.', r.neu))
		emit('neu')
	} catch (e) {
		showError(fehlerText(e))
	}
}

async function zustand(p: Postfach, z: string): Promise<void> {
	try {
		await api('post', 'verwaltung/postfaecher/' + p.id + '/zustand', { zustand: z })
		emit('neu')
	} catch (e) {
		showError(fehlerText(e))
	}
}

async function oauthSpeichern(): Promise<void> {
	try {
		const v: Record<string, string> = { anbieter: oauthForm.anbieter, name: oauthForm.name, client_id: oauthForm.client_id, client_geheimnis: oauthForm.client_geheimnis }
		if (oauthForm.anbieter === 'microsoft') {
			v.mandant = oauthForm.mandant
		}
		if (oauthForm.dienstkonto.trim()) {
			v.dienstkonto = oauthForm.dienstkonto
		}
		await api('post', 'verwaltung/oauth', { verbindung: v }, true)
		Object.assign(oauthForm, { name: '', mandant: '', client_id: '', client_geheimnis: '', dienstkonto: '' })
		showSuccess(t('mailarchiv', 'Connection saved.'))
		emit('neu')
	} catch (e) {
		showError(fehlerText(e))
	}
}

async function oauthLoeschen(id: number): Promise<void> {
	try {
		await api('delete', 'verwaltung/oauth/' + id, undefined, true)
		emit('neu')
	} catch (e) {
		showError(fehlerText(e))
	}
}

async function kennungenLaden(): Promise<void> {
	if (!props.plus.journal) {
		return
	}
	try {
		const k = await api<{ nutzer: string, adresse: string }[]>('get', 'verwaltung/kennungen')
		kennungenText.value = k.map(x => x.nutzer + ';' + x.adresse).join('\n')
	} catch {
		// Anzeige bleibt leer
	}
}

async function kennungenSpeichern(): Promise<void> {
	const kennungen = kennungenText.value.split(/\r?\n/).map(z => z.trim()).filter(z => z !== '').map((z) => {
		const [nutzer, adresse] = z.split(';').map(x => x.trim())
		return { nutzer: nutzer ?? '', adresse: adresse ?? '' }
	})
	try {
		await api('put', 'verwaltung/kennungen', { kennungen })
		showSuccess(t('mailarchiv', 'Addresses saved.'))
	} catch (e) {
		showError(fehlerText(e))
	}
}

async function sammelAnlegen(): Promise<void> {
	const vorlage: Record<string, unknown> = { host: sammel.host, port: 993, sicherheit: 'ssl', auth_art: sammel.auth_art }
	if (sammel.auth_art !== 'passwort') {
		vorlage.oauth_id = sammel.oauth_id
	}
	try {
		const r = await api<{ angelegt: number[], fehler: { zeile: number, fehler: string }[] }>('post', 'verwaltung/postfaecher/mehrere', { csv: sammel.csv, vorlage })
		if (r.fehler.length) {
			showError(t('mailarchiv', '{ok} connected, {fehler} failed (first error in line {zeile}: {code}).', { ok: r.angelegt.length, fehler: r.fehler.length, zeile: r.fehler[0].zeile, code: fehlerText(new ApiFehler(r.fehler[0].fehler, 200)) }))
		} else {
			showSuccess(n('mailarchiv', '%n mailbox connected.', '%n mailboxes connected.', r.angelegt.length))
			sammel.csv = ''
		}
		emit('neu')
	} catch (e) {
		showError(fehlerText(e))
	}
}

async function auftraegeLaden(): Promise<void> {
	try {
		auftraege.value = (await api<Auftrag[]>('get', 'verwaltung/auftraege')).filter(a => a.art === 'import')
	} catch {
		auftraege.value = []
	}
}

async function importStarten(): Promise<void> {
	try {
		await api('post', 'verwaltung/import', { postfach: import_.postfach, pfad: import_.pfad })
		showSuccess(t('mailarchiv', 'The import was queued.'))
		import_.pfad = ''
		await auftraegeLaden()
	} catch (e) {
		showError(fehlerText(e))
	}
}

async function auftragAbbrechen(id: number): Promise<void> {
	try {
		await api('post', 'verwaltung/auftraege/' + id + '/abbrechen')
		await auftraegeLaden()
	} catch (e) {
		showError(fehlerText(e))
	}
}

onMounted(() => {
	kennungenLaden()
	auftraegeLaden()
})
</script>

<style scoped>
.postfaecher code {
	overflow-wrap: anywhere;
}

.postfaecher h3 {
	margin-top: 24px;
}

.postfaecher__kopf {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	justify-content: space-between;
	gap: 8px;
	margin-bottom: 12px;
}

.postfaecher__tabelle {
	width: 100%;
	border-collapse: collapse;
}

.postfaecher__tabelle th,
.postfaecher__tabelle td {
	padding: 6px 8px;
	text-align: start;
	border-bottom: 1px solid var(--color-border);
	vertical-align: top;
}

/* Nextcloud setzt th auf nowrap; Name, Hinweise und Abholzeiten sollen umbrechen statt die Tabelle zu verbreitern */
.postfaecher__tabelle tbody th {
	white-space: normal;
	overflow-wrap: anywhere;
}

.postfaecher__tabelle .zahl {
	text-align: end;
}

.postfaecher__aktionen {
	width: 44px;
}

.postfaecher__klein {
	color: var(--color-text-maxcontrast);
	font-weight: normal;
}

.postfaecher__rueckleitung {
	margin-block: 4px 12px;
}

.postfaecher__fehler {
	color: var(--color-error-text);
	font-weight: normal;
}

.postfaecher__liste li {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 8px;
	min-height: 44px;
}

.postfaecher__aufklapp summary {
	cursor: pointer;
	min-height: 44px;
	display: flex;
	align-items: center;
	gap: 8px;
	font-weight: bold;
}

/* display: flex nimmt dem summary sein Dreieck, ohne Pfeil sieht es aus wie einfacher Text */
.postfaecher__aufklapp summary::before {
	content: '▸';
	color: var(--color-text-maxcontrast);
}

.postfaecher__aufklapp[open] summary::before {
	content: '▾';
}

.postfaecher__formular {
	display: flex;
	flex-direction: column;
	gap: 8px;
	max-width: 560px;
}

.postfaecher__formular--zeile {
	max-width: none;
}

.postfaecher__feld {
	display: flex;
	flex-direction: column;
	gap: 2px;
}

.postfaecher__feld span {
	color: var(--color-text-maxcontrast);
}

@media (max-width: 600px) {
	.postfaecher__tabelle thead {
		display: none;
	}

	.postfaecher__tabelle tr {
		display: grid;
		grid-template-columns: 1fr auto;
		border-bottom: 1px solid var(--color-border);
	}

	.postfaecher__tabelle th,
	.postfaecher__tabelle td {
		border: none;
	}
}
</style>
