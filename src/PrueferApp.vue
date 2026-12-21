<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - Prüferzugang ohne Nextcloud-Konto: anmelden mit Passwort, im freigegebenen Umfang suchen und lesen,
  - bei Erlaubnis exportieren. Jeder Zugriff wird im Protokoll des Archivs vermerkt.
-->
<template>
	<main class="pruefer">
		<h1 class="pruefer__titel">
			{{ t('mailarchiv', 'Mail archive – audit access') }}
		</h1>
		<p class="pruefer__klein">
			{{ zugang.name }} · {{ t('mailarchiv', 'valid until {datum}', { datum: datum(zugang.gueltig_bis) }) }}
		</p>

		<form v-if="!angemeldet" class="pruefer__anmeldung" @submit.prevent="anmelden">
			<NcPasswordField v-model="passwort" :label="t('mailarchiv', 'Password')" autocomplete="current-password" />
			<NcButton variant="primary" type="submit" :disabled="!passwort || laedt">
				{{ t('mailarchiv', 'Sign in') }}
			</NcButton>
			<NcNoteCard v-if="fehler" type="error">
				{{ fehler }}
			</NcNoteCard>
		</form>

		<template v-else>
			<div v-if="zugang.dateien"
				class="pruefer__bereiche"
				role="tablist"
				:aria-label="t('mailarchiv', 'Areas')">
				<button v-for="b in BEREICHE"
					:key="b.id"
					type="button"
					role="tab"
					class="pruefer__bereich"
					:class="{ 'pruefer__bereich--aktiv': bereich === b.id }"
					:aria-selected="bereich === b.id ? 'true' : 'false'"
					@click="bereichWaehlen(b.id)">
					{{ b.name() }}
				</button>
			</div>

			<template v-if="bereich === 'dateien'">
				<form class="pruefer__suche" role="search" @submit.prevent="dateienSuchen(0)">
					<NcTextField v-model="dateiFilter.q" :label="t('mailarchiv', 'Search files')" />
					<label class="pruefer__feld">
						<span>{{ t('mailarchiv', 'Type') }}</span>
						<select v-model="dateiFilter.art">
							<option value="">{{ t('mailarchiv', 'All types') }}</option>
							<option v-for="a in ARTEN" :key="a" :value="a">{{ artName(a) }}</option>
						</select>
					</label>
					<label class="pruefer__feld">
						<span>{{ t('mailarchiv', 'Archived from') }}</span>
						<input v-model="dateiFilter.von" type="date">
					</label>
					<label class="pruefer__feld">
						<span>{{ t('mailarchiv', 'Archived until') }}</span>
						<input v-model="dateiFilter.bis" type="date">
					</label>
					<div class="pruefer__zeile">
						<NcButton variant="primary" type="submit">
							{{ t('mailarchiv', 'Search') }}
						</NcButton>
						<NcButton v-if="zugang.darf_export" @click="dateienExportieren">
							{{ t('mailarchiv', 'Export results') }}
						</NcButton>
						<NcButton variant="tertiary" @click="abmelden">
							{{ t('mailarchiv', 'Sign out') }}
						</NcButton>
					</div>
				</form>
				<NcNoteCard v-if="fehler" type="error">
					{{ fehler }}
				</NcNoteCard>
				<div class="pruefer__inhalt" :class="{ 'pruefer__inhalt--offen': datei }">
					<section class="pruefer__liste" :aria-label="t('mailarchiv', 'Archived files')">
						<p v-if="dateiSeite" aria-live="polite">
							{{ n('mailarchiv', '%n file', '%n files', dateiSeite.gesamt) }}
						</p>
						<ul v-if="dateiSeite">
							<li v-for="d in dateiSeite.treffer" :key="d.id">
								<button type="button"
									class="pruefer__treffer"
									:class="{ 'pruefer__treffer--aktiv': datei?.id === d.id }"
									@click="dateiOeffnen(d.id)">
									<strong>{{ d.name }}</strong>
									<span>{{ artName(d.art) }} · {{ groesse(d.groesse) }} · {{ listenDatum(d.archiviert_am) }}</span>
								</button>
							</li>
						</ul>
						<NcButton v-if="dateiSeite && dateiSeite.weiter" wide @click="dateienSuchen(dateiSeite.treffer.length)">
							{{ t('mailarchiv', 'Load more') }}
						</NcButton>
					</section>
					<section v-if="datei" class="pruefer__mail">
						<NcButton variant="tertiary" @click="datei = null">
							{{ t('mailarchiv', 'Close') }}
						</NcButton>
						<DateiDetails :datei="datei" :download-url="url('/dateien/' + datei.id + '/original')" />
					</section>
				</div>
			</template>

			<template v-else>
				<form class="pruefer__suche" role="search" @submit.prevent="suchen(0)">
					<NcTextField v-model="filter.q" :label="t('mailarchiv', 'Search')" />
					<NcTextField v-model="filter.absender" :label="t('mailarchiv', 'Sender address')" />
					<label class="pruefer__feld">
						<span>{{ t('mailarchiv', 'From date') }}</span>
						<input v-model="filter.von" type="date">
					</label>
					<label class="pruefer__feld">
						<span>{{ t('mailarchiv', 'To date') }}</span>
						<input v-model="filter.bis" type="date">
					</label>
					<div class="pruefer__zeile">
						<NcButton variant="primary" type="submit">
							{{ t('mailarchiv', 'Search') }}
						</NcButton>
						<NcButton v-if="zugang.darf_export" @click="exportieren">
							{{ t('mailarchiv', 'Export results') }}
						</NcButton>
						<NcButton variant="tertiary" @click="abmelden">
							{{ t('mailarchiv', 'Sign out') }}
						</NcButton>
					</div>
				</form>
				<NcNoteCard v-if="fehler" type="error">
					{{ fehler }}
				</NcNoteCard>

				<div class="pruefer__inhalt" :class="{ 'pruefer__inhalt--offen': mail }">
					<section class="pruefer__liste" :aria-label="t('mailarchiv', 'Search results')">
						<p v-if="seite" aria-live="polite">
							{{ n('mailarchiv', '%n mail', '%n mails', seite.gesamt) }}
						</p>
						<ul v-if="seite">
							<li v-for="m in seite.treffer" :key="m.id">
								<button type="button"
									class="pruefer__treffer"
									:class="{ 'pruefer__treffer--aktiv': mail?.id === m.id }"
									@click="oeffnen(m.id)">
									<strong>{{ m.betreff || t('mailarchiv', '(no subject)') }}</strong>
									<span>{{ m.absender_name || m.absender }} · {{ listenDatum(m.datum) }}</span>
								</button>
							</li>
						</ul>
						<NcButton v-if="seite && seite.weiter" wide @click="suchen(seite.treffer.length)">
							{{ t('mailarchiv', 'Load more') }}
						</NcButton>
					</section>
					<section v-if="mail" class="pruefer__mail">
						<MailAnsicht :mail="mail" :anhang-url="(nr: number) => url('/mails/' + mail?.id + '/anhang/' + nr)">
							<template #aktionen>
								<NcButton :href="url('/mails/' + mail.id + '/original')">
									{{ t('mailarchiv', 'Original (.eml)') }}
								</NcButton>
								<NcButton variant="tertiary" @click="mail = null">
									{{ t('mailarchiv', 'Close') }}
								</NcButton>
							</template>
						</MailAnsicht>
					</section>
				</div>
			</template>
		</template>
	</main>
</template>

<script setup lang="ts">
import type { Filter, MailVoll, TrefferSeite } from './api.ts'
import type { DateiSeite, DateiVoll } from './dateien/dateiApi.ts'

import axios, { isAxiosError } from '@nextcloud/axios'
import { loadState } from '@nextcloud/initial-state'
import { n, t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { reactive, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcPasswordField from '@nextcloud/vue/components/NcPasswordField'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import MailAnsicht from './components/MailAnsicht.vue'
import DateiDetails from './dateien/DateiDetails.vue'
import { filterFuerApi, formularSenden } from './api.ts'
import { ARTEN, artName } from './dateien/arten.ts'
import { dateiFilterFuerApi, LEERER_FILTER } from './dateien/dateiApi.ts'
import { datum, groesse, listenDatum } from './texte.ts'

interface Zugang {
	token: string
	name: string
	gueltig_bis: number
	darf_export: boolean
	angemeldet: boolean
	dateien?: boolean
}

const BEREICHE = [
	{ id: 'mails', name: () => t('mailarchiv', 'Mails') },
	{ id: 'dateien', name: () => t('mailarchiv', 'Files') },
] as const

const zugang = loadState<Zugang>('mailarchiv', 'pruefer')
const angemeldet = ref(zugang.angemeldet)
const passwort = ref('')
const fehler = ref('')
const laedt = ref(false)
const filter = reactive<Filter>({ q: '', absender: '', von: '', bis: '' })
const seite = ref<TrefferSeite | null>(null)
const mail = ref<MailVoll | null>(null)
const bereich = ref<'mails' | 'dateien'>('mails')
const dateiFilter = reactive({ ...LEERER_FILTER })
const dateiSeite = ref<DateiSeite | null>(null)
const datei = ref<DateiVoll | null>(null)

function bereichWaehlen(b: 'mails' | 'dateien'): void {
	bereich.value = b
	fehler.value = ''
	if (b === 'dateien' && dateiSeite.value === null) {
		dateienSuchen(0)
	}
}

async function dateienSuchen(offset: number): Promise<void> {
	fehler.value = ''
	try {
		const r = await axios.get<DateiSeite>(url('/dateien'), { params: { ...dateiFilterFuerApi(dateiFilter), offset } })
		dateiSeite.value = offset > 0 && dateiSeite.value
			? { treffer: [...dateiSeite.value.treffer, ...r.data.treffer], gesamt: dateiSeite.value.gesamt, weiter: r.data.weiter }
			: r.data
	} catch (e) {
		fehler.value = fehlerAus(e)
	}
}

async function dateiOeffnen(id: number): Promise<void> {
	try {
		datei.value = (await axios.get<DateiVoll>(url('/dateien/' + id))).data
	} catch (e) {
		fehler.value = fehlerAus(e)
	}
}

function dateienExportieren(): void {
	formularSenden('/p/' + encodeURIComponent(zugang.token) + '/dateien/export', { filter: JSON.stringify(dateiFilterFuerApi(dateiFilter)) })
}

function url(pfad: string): string {
	return generateUrl('/apps/mailarchiv/p/{token}', { token: zugang.token }) + pfad
}

function fehlerAus(e: unknown): string {
	const code = isAxiosError(e) ? e.response?.data?.fehler : null
	if (code === 'nicht_angemeldet') {
		angemeldet.value = false
		return t('mailarchiv', 'Please sign in again.')
	}
	if (code === 'gesperrt') {
		return t('mailarchiv', 'This access is blocked after too many wrong passwords.')
	}
	if (code === 'passwort' || code === 'falsch') {
		return t('mailarchiv', 'The password is wrong.')
	}
	if (isAxiosError(e) && e.response?.status === 429) {
		return t('mailarchiv', 'Too many attempts. Please wait a moment.')
	}
	return t('mailarchiv', 'This did not work. The access may have expired.')
}

async function anmelden(): Promise<void> {
	laedt.value = true
	fehler.value = ''
	try {
		await axios.post(url('/anmelden'), { passwort: passwort.value })
		passwort.value = ''
		// Sitzungs-ID wurde gewechselt: Seite neu laden, damit das CSRF-Token zur neuen Sitzung passt
		window.location.reload()
	} catch (e) {
		fehler.value = fehlerAus(e)
	} finally {
		laedt.value = false
	}
}

async function abmelden(): Promise<void> {
	try {
		await axios.post(url('/abmelden'))
	} finally {
		window.location.reload()
	}
}

async function suchen(offset: number): Promise<void> {
	fehler.value = ''
	try {
		const r = await axios.get<TrefferSeite>(url('/mails'), { params: { ...filterFuerApi(filter), offset } })
		seite.value = offset > 0 && seite.value
			? { treffer: [...seite.value.treffer, ...r.data.treffer], gesamt: seite.value.gesamt, weiter: r.data.weiter }
			: r.data
	} catch (e) {
		fehler.value = fehlerAus(e)
	}
}

async function oeffnen(id: number): Promise<void> {
	try {
		mail.value = (await axios.get<MailVoll>(url('/mails/' + id))).data
	} catch (e) {
		fehler.value = fehlerAus(e)
	}
}

function exportieren(): void {
	const pfad = '/p/' + encodeURIComponent(zugang.token) + '/export'
	formularSenden(pfad, { filter: JSON.stringify(filterFuerApi(filter)) })
}

if (angemeldet.value) {
	suchen(0)
}
</script>

<style scoped>
.pruefer {
	max-width: 1200px;
	margin: 0 auto;
	padding: 16px;
	background: var(--color-main-background);
	color: var(--color-main-text);
	border-radius: var(--border-radius-large);
}

.pruefer__titel {
	font-size: 1.6em;
	margin: 0 0 4px;
}

.pruefer__klein {
	color: var(--color-text-maxcontrast);
}

.pruefer__anmeldung,
.pruefer__suche {
	display: flex;
	flex-direction: column;
	gap: 8px;
	max-width: 480px;
	margin: 16px 0;
}

.pruefer__feld {
	display: flex;
	flex-direction: column;
	gap: 2px;
}

.pruefer__zeile {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
}

.pruefer__bereiche {
	display: flex;
	gap: 4px;
	margin-top: 12px;
	border-bottom: 1px solid var(--color-border);
}

.pruefer__bereich {
	margin: 0;
	padding: 8px 12px;
	min-height: var(--default-clickable-area);
	border: none;
	border-bottom: 3px solid transparent;
	border-radius: 0;
	background: none;
	color: var(--color-main-text);
	font-weight: normal;
	cursor: pointer;
}

.pruefer__bereich--aktiv {
	border-bottom-color: var(--color-primary-element);
	font-weight: bold;
}

.pruefer__inhalt {
	display: grid;
	grid-template-columns: minmax(240px, 1fr) 2fr;
	gap: 16px;
}

.pruefer__liste,
.pruefer__mail {
	min-width: 0;
}

/* Lange Liste, Treffer weit unten: die geöffnete Mail bleibt daneben im Bild */
.pruefer__mail {
	position: sticky;
	top: 0;
	align-self: start;
	max-height: calc(100vh - 80px);
	overflow-y: auto;
}

.pruefer__treffer {
	display: flex;
	flex-direction: column;
	align-items: flex-start;
	width: 100%;
	margin: 0;
	padding: 8px;
	min-height: 44px;
	border: none;
	border-radius: var(--border-radius-large);
	background: none;
	color: var(--color-main-text);
	text-align: start;
	font-weight: normal;
	cursor: pointer;
}

.pruefer__treffer:hover,
.pruefer__treffer--aktiv {
	background: var(--color-background-hover);
}

.pruefer__treffer strong,
.pruefer__treffer span {
	max-width: 100%;
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

.pruefer__treffer span {
	color: var(--color-text-maxcontrast);
}

@media (max-width: 800px) {
	.pruefer__inhalt {
		grid-template-columns: minmax(0, 1fr);
	}

	/* Schmal: geöffnete Mail statt der Liste, „Schließen“ führt zurück */
	.pruefer__inhalt--offen .pruefer__liste {
		display: none;
	}

	.pruefer__mail {
		position: static;
		max-height: none;
	}
}
</style>
