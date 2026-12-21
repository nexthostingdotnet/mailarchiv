<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - Aufbewahrungsklassen und Regeln (Plus), Löschliste fälliger Mails (immer), Löschanträge, Legal Hold.
  - Laufende Fristen und Sperren bleiben auch ohne Plus wirksam; ohne Plus lässt sich nur nichts Neues anlegen.
-->
<template>
	<div class="aufbewahrung">
		<NcLoadingIcon v-if="!daten" :size="32" />
		<template v-else>
			<h3>{{ t('mailarchiv', 'Retention classes') }}</h3>
			<p class="aufbewahrung__klein">
				{{ t('mailarchiv', 'Without a class, mails are kept without a deletion date. The periods follow German commercial and tax law (10, 8 or 6 years from the end of the calendar year). This is no legal advice.') }}
			</p>
			<table v-if="daten.klassen.length" class="aufbewahrung__tabelle">
				<thead>
					<tr>
						<th scope="col">
							{{ t('mailarchiv', 'Class') }}
						</th>
						<th scope="col">
							{{ t('mailarchiv', 'Period') }}
						</th>
						<th scope="col">
							{{ t('mailarchiv', 'Starts at') }}
						</th>
						<th scope="col" class="zahl">
							{{ t('mailarchiv', 'Mails') }}
						</th>
					</tr>
				</thead>
				<tbody>
					<tr v-for="k in daten.klassen" :key="k.id">
						<th scope="row">
							{{ k.name }}
						</th>
						<td>{{ frist(k.monate) }}</td>
						<td>{{ k.beginn === 'jahresende' ? t('mailarchiv', 'end of the calendar year') : t('mailarchiv', 'date of the mail') }}</td>
						<td class="zahl">
							{{ zahl(k.mails) }}
						</td>
					</tr>
				</tbody>
			</table>
			<div class="aufbewahrung__zeile">
				<label v-if="saetze.length > 1" class="aufbewahrung__feld">
					<span>{{ t('mailarchiv', 'Suggested classes for') }}</span>
					<select v-model="satzLand" :disabled="!plus.fristen">
						<option v-for="s in saetze" :key="s.land" :value="s.land">{{ s.name }}</option>
					</select>
				</label>
				<NcButton :disabled="!plus.fristen" @click="vorschlag">
					{{ saetze.length > 1 ? t('mailarchiv', 'Add suggested classes') : t('mailarchiv', 'Add the German default classes') }}
				</NcButton>
				<PlusHinweis v-if="!plus.fristen" funktion="fristen" />
			</div>
			<div v-if="plus.fristen && gewaehlterSatz" class="aufbewahrung__satz">
				<ul>
					<li v-for="k in gewaehlterSatz.klassen" :key="k.system">
						{{ k.name }} – {{ frist(k.monate) }} <span class="aufbewahrung__grundlage">({{ k.grundlage }})</span>
					</li>
				</ul>
				<p v-if="daten.saetze.hinweis" class="aufbewahrung__grundlage">
					{{ daten.saetze.hinweis }}
				</p>
			</div>
			<details v-if="plus.fristen" class="aufbewahrung__aufklapp">
				<summary>{{ t('mailarchiv', 'Own class') }}</summary>
				<div class="aufbewahrung__formular">
					<NcTextField v-model="klasse.name" :label="t('mailarchiv', 'Name')" />
					<NcTextField v-model="klasse.monate" type="number" :label="t('mailarchiv', 'Months')" />
					<label class="aufbewahrung__feld">
						<span>{{ t('mailarchiv', 'Starts at') }}</span>
						<select v-model="klasse.beginn">
							<option value="jahresende">{{ t('mailarchiv', 'end of the calendar year') }}</option>
							<option value="datum">{{ t('mailarchiv', 'date of the mail') }}</option>
						</select>
					</label>
					<NcButton :disabled="!klasse.name || !Number(klasse.monate)" @click="klasseSpeichern">
						{{ t('mailarchiv', 'Save class') }}
					</NcButton>
				</div>
			</details>

			<h3>{{ t('mailarchiv', 'Rules') }}</h3>
			<p class="aufbewahrung__klein">
				{{ t('mailarchiv', 'The first matching rule decides. New mails are classified when archived.') }}
			</p>
			<ol class="aufbewahrung__regeln">
				<li v-for="(r, i) in regeln" :key="i" class="aufbewahrung__zeile">
					<select v-model="r.feld" :aria-label="t('mailarchiv', 'Field')" :disabled="!plus.fristen">
						<option value="absender">
							{{ t('mailarchiv', 'Sender') }}
						</option>
						<option value="absender_domain">
							{{ t('mailarchiv', 'Sender domain') }}
						</option>
						<option value="empfaenger">
							{{ t('mailarchiv', 'Recipient') }}
						</option>
						<option value="betreff">
							{{ t('mailarchiv', 'Subject contains') }}
						</option>
						<option value="postfach">
							{{ t('mailarchiv', 'Mailbox ID') }}
						</option>
						<option value="ordner">
							{{ t('mailarchiv', 'Folder') }}
						</option>
					</select>
					<input v-model="r.wert"
						type="text"
						:aria-label="t('mailarchiv', 'Value')"
						:disabled="!plus.fristen">
					<select v-model="r.ziel" :aria-label="t('mailarchiv', 'Then')" :disabled="!plus.fristen">
						<option value="ausschliessen">
							{{ t('mailarchiv', 'do not archive') }}
						</option>
						<option v-for="k in daten.klassen" :key="k.id" :value="String(k.id)">
							{{ k.name }}
						</option>
					</select>
					<NcButton variant="tertiary"
						:aria-label="t('mailarchiv', 'Remove rule')"
						:disabled="!plus.fristen"
						@click="regeln.splice(i, 1)">
						×
					</NcButton>
				</li>
			</ol>
			<div v-if="plus.fristen" class="aufbewahrung__zeile">
				<NcButton @click="regeln.push({ feld: 'absender_domain', wert: '', ziel: String(daten.klassen[0]?.id ?? 'ausschliessen') })">
					{{ t('mailarchiv', 'Add rule') }}
				</NcButton>
				<NcButton variant="primary" @click="regelnSpeichern">
					{{ t('mailarchiv', 'Save rules') }}
				</NcButton>
			</div>

			<h3>{{ t('mailarchiv', 'Deletion list') }}</h3>
			<p>
				{{ daten.loeschliste.gesamt === 0
					? t('mailarchiv', 'No mails have reached the end of their retention period.')
					: n('mailarchiv', '%n mail has reached the end of its retention period.', '%n mails have reached the end of their retention period.', daten.loeschliste.gesamt) }}
				<span v-if="daten.auto_loeschen">{{ t('mailarchiv', 'Automatic deletion is on.') }}</span>
			</p>
			<div v-if="daten.loeschliste.gesamt > 0" class="aufbewahrung__formular">
				<NcTextField v-model="geprueftVon" :label="t('mailarchiv', 'Checked by (name)')" />
				<NcButton variant="error" :disabled="!geprueftVon.trim()" @click="loeschen">
					{{ t('mailarchiv', 'Delete due mails now') }}
				</NcButton>
				<p class="aufbewahrung__klein">
					{{ t('mailarchiv', 'Mails under a legal hold are kept. A record without content stays in the log.') }}
				</p>
			</div>

			<template v-if="offeneAntraege.length">
				<h3>{{ t('mailarchiv', 'Deletion requests') }}</h3>
				<ul class="aufbewahrung__liste">
					<li v-for="a in offeneAntraege" :key="a.id">
						<span>{{ t('mailarchiv', 'Mail #{mail} by {von}: {grund}', { mail: a.mail, von: a.von, grund: a.grund }) }}</span>
						<NcButton @click="antrag(a.id, true)">
							{{ t('mailarchiv', 'Delete') }}
						</NcButton>
						<NcButton variant="tertiary" @click="antrag(a.id, false)">
							{{ t('mailarchiv', 'Reject') }}
						</NcButton>
					</li>
				</ul>
			</template>

			<h3>{{ t('mailarchiv', 'Legal hold') }}</h3>
			<p class="aufbewahrung__klein">
				{{ t('mailarchiv', 'Mails under a legal hold are not deleted, even after their retention period, until the hold is lifted.') }}
			</p>
			<ul class="aufbewahrung__liste">
				<li v-for="h in halte" :key="h.id">
					<strong>{{ h.name }}</strong>
					<span>{{ n('mailarchiv', '%n mail', '%n mails', h.mails) }}</span>
					<span v-if="h.aufgehoben_am" class="aufbewahrung__klein">{{ t('mailarchiv', 'lifted on {datum}', { datum: datum(h.aufgehoben_am) }) }}</span>
					<template v-else-if="h.aufhebung">
						<span class="aufbewahrung__klein">{{ t('mailarchiv', '{person} requested lifting: {grund}', { person: h.aufhebung.von, grund: h.aufhebung.grund }) }}</span>
						<NcButton variant="tertiary" @click="aufhebung(h.id, true)">
							{{ t('mailarchiv', 'Confirm lifting') }}
						</NcButton>
						<NcButton variant="tertiary" @click="aufhebung(h.id, false)">
							{{ t('mailarchiv', 'Reject') }}
						</NcButton>
					</template>
					<NcButton v-else variant="tertiary" @click="aufheben(h.id)">
						{{ t('mailarchiv', 'Lift') }}
					</NcButton>
				</li>
			</ul>
			<details class="aufbewahrung__aufklapp">
				<summary>{{ t('mailarchiv', 'New legal hold') }}</summary>
				<div class="aufbewahrung__formular">
					<PlusHinweis v-if="!plus.halt" funktion="halt" />
					<NcTextField v-model="halt.name" :label="t('mailarchiv', 'Name, e.g. case number')" />
					<NcTextArea v-model="halt.grund" :label="t('mailarchiv', 'Reason')" />
					<NcTextField v-model="halt.adressen" :label="t('mailarchiv', 'Email addresses (comma separated)')" />
					<NcTextField v-model="halt.suche" :label="t('mailarchiv', 'Search words (optional)')" />
					<label class="aufbewahrung__feld">
						<span>{{ t('mailarchiv', 'From date') }}</span>
						<input v-model="halt.von" type="date">
					</label>
					<label class="aufbewahrung__feld">
						<span>{{ t('mailarchiv', 'To date') }}</span>
						<input v-model="halt.bis" type="date">
					</label>
					<div class="aufbewahrung__zeile">
						<NcButton @click="haltVorschau">
							{{ t('mailarchiv', 'Count affected mails') }}
						</NcButton>
						<span v-if="vorschau !== null" aria-live="polite">{{ n('mailarchiv', '%n mail', '%n mails', vorschau) }}</span>
						<NcButton variant="primary" :disabled="!plus.halt || !halt.name || !halt.grund" @click="haltAnlegen">
							{{ t('mailarchiv', 'Set legal hold') }}
						</NcButton>
					</div>
				</div>
			</details>
		</template>
	</div>
</template>

<script setup lang="ts">
import type { Klasse, PlusSchalter, Stand } from './typen.ts'

import { showError, showSuccess } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import { computed, onMounted, reactive, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import PlusHinweis from './PlusHinweis.vue'
import { api, filterFuerApi } from '../api.ts'
import { datum, fehlerText, zahl } from '../texte.ts'

defineProps<{
	stand: Stand
	plus: PlusSchalter
}>()

const emit = defineEmits<{ neu: [] }>()

interface Satz {
	land: string
	name: string
	klassen: { system: string, monate: number, beginn: string, grundlage: string, name: string }[]
}

interface Fristen {
	klassen: Klasse[]
	saetze: { saetze: Satz[], hinweis: string | null, quelle: string }
	regeln: { id: number, feld: string, wert: string, aktion: string, klasse_id: number | null }[]
	loeschliste: { gesamt: number, bytes: number }
	antraege: { id: number, mail: number, grund: string, zustand: string, von: string }[]
	auto_loeschen: boolean
}

interface Halt {
	id: number
	name: string
	mails: number
	aufgehoben_am: number | null
	aufhebung: { antrag: number, von: string, grund: string, am: number } | null
}

const daten = ref<Fristen | null>(null)
const regeln = ref<{ feld: string, wert: string, ziel: string }[]>([])
const klasse = reactive({ name: '', monate: '120', beginn: 'jahresende' })
const geprueftVon = ref('')
const halte = ref<Halt[]>([])
const halt = reactive({ name: '', grund: '', adressen: '', suche: '', von: '', bis: '' })
const vorschau = ref<number | null>(null)

const satzLand = ref('de')
const saetze = computed(() => daten.value?.saetze?.saetze ?? [])
const gewaehlterSatz = computed(() => saetze.value.find(s => s.land === satzLand.value) ?? null)
const offeneAntraege = computed(() => (daten.value?.antraege ?? []).filter(a => a.zustand === 'beantragt'))

function frist(monate: number): string {
	return monate % 12 === 0 ? n('mailarchiv', '%n year', '%n years', monate / 12) : n('mailarchiv', '%n month', '%n months', monate)
}

async function laden(): Promise<void> {
	try {
		daten.value = await api<Fristen>('get', 'verwaltung/fristen')
		regeln.value = daten.value.regeln.map(r => ({ feld: r.feld, wert: r.wert, ziel: r.aktion === 'ausschliessen' ? 'ausschliessen' : String(r.klasse_id) }))
		halte.value = await api<Halt[]>('get', 'verwaltung/halt')
	} catch (e) {
		showError(fehlerText(e))
	}
}

async function vorschlag(): Promise<void> {
	try {
		const r = await api<{ angelegt: number }>('post', 'verwaltung/klassen/vorschlag', { land: satzLand.value })
		showSuccess(n('mailarchiv', '%n class added.', '%n classes added.', r.angelegt))
		await laden()
		emit('neu')
	} catch (e) {
		showError(fehlerText(e))
	}
}

async function klasseSpeichern(): Promise<void> {
	try {
		await api('post', 'verwaltung/klassen', { name: klasse.name, monate: Number(klasse.monate), beginn: klasse.beginn })
		klasse.name = ''
		await laden()
		emit('neu')
	} catch (e) {
		showError(fehlerText(e))
	}
}

async function regelnSpeichern(): Promise<void> {
	const liste = regeln.value.filter(r => r.wert.trim() !== '').map(r => (r.ziel === 'ausschliessen'
		? { feld: r.feld, wert: r.wert.trim(), aktion: 'ausschliessen' }
		: { feld: r.feld, wert: r.wert.trim(), aktion: 'klasse', klasse_id: Number(r.ziel) }))
	try {
		await api('put', 'verwaltung/regeln', { regeln: liste })
		showSuccess(t('mailarchiv', 'Rules saved.'))
		await laden()
	} catch (e) {
		showError(fehlerText(e))
	}
}

async function loeschen(): Promise<void> {
	try {
		const r = await api<{ geloescht: number, fertig: boolean }>('post', 'verwaltung/loeschen', { geprueftVon: geprueftVon.value }, true)
		showSuccess(r.fertig
			? n('mailarchiv', '%n mail deleted.', '%n mails deleted.', r.geloescht)
			: n('mailarchiv', '%n mail deleted so far. Start again for the rest.', '%n mails deleted so far. Start again for the rest.', r.geloescht))
		await laden()
		emit('neu')
	} catch (e) {
		showError(fehlerText(e))
	}
}

async function antrag(id: number, freigeben: boolean): Promise<void> {
	try {
		await api('post', 'verwaltung/loeschantraege/' + id, { freigeben }, true)
		await laden()
	} catch (e) {
		showError(fehlerText(e))
	}
}

function haltFilter(): Record<string, unknown> {
	const f: Record<string, unknown> = { ...filterFuerApi({ von: halt.von, bis: halt.bis }) }
	const adressen = halt.adressen.split(',').map(a => a.trim()).filter(a => a !== '')
	if (adressen.length) {
		f.adressen = adressen
	}
	if (halt.suche.trim()) {
		f.suche = halt.suche.trim()
	}
	return f
}

async function haltVorschau(): Promise<void> {
	try {
		vorschau.value = (await api<{ mails: number }>('post', 'verwaltung/halt/vorschau', { filter: haltFilter() })).mails
	} catch (e) {
		showError(fehlerText(e))
	}
}

async function haltAnlegen(): Promise<void> {
	try {
		const r = await api<{ mails: number }>('post', 'verwaltung/halt', { name: halt.name, grund: halt.grund, filter: haltFilter() })
		showSuccess(n('mailarchiv', 'Legal hold set on %n mail.', 'Legal hold set on %n mails.', r.mails))
		Object.assign(halt, { name: '', grund: '', adressen: '', suche: '', von: '', bis: '' })
		vorschau.value = null
		await laden()
	} catch (e) {
		showError(fehlerText(e))
	}
}

async function aufheben(id: number): Promise<void> {
	const grund = window.prompt(t('mailarchiv', 'Reason for lifting the legal hold'))
	if (!grund) {
		return
	}
	try {
		await api('post', 'verwaltung/halt/' + id + '/aufheben', { grund }, true)
		showSuccess(t('mailarchiv', 'Lifting requested. A second person has to confirm it.'))
		await laden()
	} catch (e) {
		showError(fehlerText(e))
	}
}

async function aufhebung(id: number, freigeben: boolean): Promise<void> {
	try {
		await api('post', 'verwaltung/halt/' + id + '/aufhebung', { freigeben }, true)
		await laden()
	} catch (e) {
		showError(fehlerText(e))
	}
}

onMounted(laden)
</script>

<style scoped>
.aufbewahrung h3 {
	margin-top: 24px;
}

.aufbewahrung__klein {
	color: var(--color-text-maxcontrast);
}

.aufbewahrung__tabelle {
	width: 100%;
	border-collapse: collapse;
}

.aufbewahrung__tabelle th,
.aufbewahrung__tabelle td {
	padding: 6px 8px;
	text-align: start;
	border-bottom: 1px solid var(--color-border);
}

.aufbewahrung__tabelle .zahl {
	text-align: end;
}

.aufbewahrung__satz ul {
	margin: 4px 0 4px 20px;
	list-style: disc;
}

.aufbewahrung__grundlage {
	color: var(--color-text-maxcontrast);
}

.aufbewahrung__zeile {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 8px;
	margin: 8px 0;
}

.aufbewahrung__regeln input {
	flex: 1 1 160px;
	margin: 0;
}

.aufbewahrung__formular {
	display: flex;
	flex-direction: column;
	gap: 8px;
	max-width: 560px;
}

.aufbewahrung__feld {
	display: flex;
	flex-direction: column;
	gap: 2px;
}

.aufbewahrung__feld span {
	color: var(--color-text-maxcontrast);
}

.aufbewahrung__aufklapp summary {
	cursor: pointer;
	min-height: 44px;
	display: flex;
	align-items: center;
	gap: 8px;
	font-weight: bold;
}

/* display: flex nimmt dem summary sein Dreieck, ohne Pfeil sieht es aus wie einfacher Text */
.aufbewahrung__aufklapp summary::before {
	content: '▸';
	color: var(--color-text-maxcontrast);
}

.aufbewahrung__aufklapp[open] summary::before {
	content: '▾';
}

.aufbewahrung__liste li {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 8px;
	min-height: 44px;
}
</style>
