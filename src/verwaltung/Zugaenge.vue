<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - Prüferzugänge (Steuerprüfung ohne Nextcloud-Konto, Plus) und Freigabe von Revisions-Einsichten (Vier Augen).
  - Link und Passwort eines neuen Prüferzugangs werden genau einmal angezeigt.
-->
<template>
	<div class="zugaenge">
		<h3>{{ t('mailarchiv', 'Auditor access') }}</h3>
		<p class="zugaenge__klein">
			{{ t('mailarchiv', 'A tax auditor gets a link and a password, can search and read the mails in the scope, and nothing else. Every access is logged. Access ends automatically.') }}
		</p>
		<ul class="zugaenge__liste">
			<li v-for="p in pruefer" :key="p.id">
				<strong>{{ p.name }}</strong>
				<span>{{ p.aktiv ? t('mailarchiv', 'valid until {datum}', { datum: datum(p.gueltig_bis) }) : (p.gesperrt ? t('mailarchiv', 'blocked') : t('mailarchiv', 'expired')) }}</span>
				<span class="zugaenge__klein" data-test="umfang">{{ umfangText(p.filter) }}</span>
				<span v-if="p.darf_export" class="zugaenge__klein">{{ t('mailarchiv', 'may export') }}</span>
				<span v-if="p.filter?.dateien" class="zugaenge__klein">{{ t('mailarchiv', 'incl. file archive') }}</span>
				<span class="zugaenge__klein">{{ t('mailarchiv', 'last access: {zeit}', { zeit: datumZeit(p.letzter_zugriff) }) }}</span>
				<NcButton v-if="p.aktiv" variant="tertiary" @click="sperren(p.id)">
					{{ t('mailarchiv', 'Block') }}
				</NcButton>
			</li>
		</ul>

		<NcNoteCard v-if="neuerZugang" type="success" :heading="t('mailarchiv', 'Auditor access created')">
			<p>{{ t('mailarchiv', 'Give link and password to the auditor on two different ways. The password is shown only now.') }}</p>
			<p><strong>{{ t('mailarchiv', 'Link') }}:</strong> <code class="zugaenge__geheim">{{ neuerZugang.link }}</code></p>
			<p><strong>{{ t('mailarchiv', 'Password') }}:</strong> <code class="zugaenge__geheim">{{ neuerZugang.passwort }}</code></p>
			<NcButton @click="neuerZugang = null">
				{{ t('mailarchiv', 'Done, hide') }}
			</NcButton>
		</NcNoteCard>

		<details class="zugaenge__aufklapp">
			<summary>{{ t('mailarchiv', 'New auditor access') }}</summary>
			<div class="zugaenge__formular">
				<PlusHinweis v-if="!plus.pruefer" funktion="pruefer" />
				<NcTextField v-model="form.name" :label="t('mailarchiv', 'Name, e.g. tax audit 2027')" />
				<NcTextField v-model="form.tage" type="number" :label="t('mailarchiv', 'Valid for days (up to 90)')" />
				<NcTextField v-model="form.adressen" :label="t('mailarchiv', 'Email addresses in scope (comma separated, optional)')" />
				<label class="zugaenge__feld">
					<span>{{ t('mailarchiv', 'Mails from') }}</span>
					<input v-model="form.von" type="date">
				</label>
				<label class="zugaenge__feld">
					<span>{{ t('mailarchiv', 'Mails until') }}</span>
					<input v-model="form.bis" type="date">
				</label>
				<NcCheckboxRadioSwitch v-model="form.dateien">
					{{ t('mailarchiv', 'Include the file archive (period applies to the archiving date)') }}
				</NcCheckboxRadioSwitch>
				<NcCheckboxRadioSwitch v-model="form.darfExport" :disabled="!plus.pruefexport">
					{{ t('mailarchiv', 'May export (audit export, Plus)') }}
				</NcCheckboxRadioSwitch>
				<NcButton variant="primary" :disabled="!plus.pruefer || !form.name" @click="anlegen">
					{{ t('mailarchiv', 'Create access') }}
				</NcButton>
			</div>
		</details>

		<h3>{{ t('mailarchiv', 'Revision access requests') }}</h3>
		<p class="zugaenge__klein">
			{{ t('mailarchiv', 'Members of the revision group can request time-limited access to mails. A second person decides here.') }}
		</p>
		<p v-if="einsichten.length === 0">
			{{ t('mailarchiv', 'No requests.') }}
		</p>
		<ul class="zugaenge__liste">
			<li v-for="e in einsichten" :key="e.id">
				<strong>#{{ e.id }} {{ e.antragsteller_name || e.antragsteller }}</strong>
				<span>{{ e.grund }}</span>
				<span class="zugaenge__klein">{{ umfangText(e.filter) }}</span>
				<span class="zugaenge__klein">{{ zustandText(e.zustand) }}<template v-if="e.gueltig_bis"> – {{ datum(e.gueltig_bis) }}</template></span>
				<template v-if="e.zustand === 'beantragt'">
					<NcButton :disabled="!plus.revision" @click="entscheiden(e.id, true)">
						{{ t('mailarchiv', 'Approve') }}
					</NcButton>
					<NcButton variant="tertiary" @click="entscheiden(e.id, false)">
						{{ t('mailarchiv', 'Reject') }}
					</NcButton>
				</template>
			</li>
		</ul>
	</div>
</template>

<script setup lang="ts">
import type { Einsicht } from '../api.ts'
import type { PlusSchalter } from './typen.ts'

import { showError } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import { onMounted, reactive, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import PlusHinweis from './PlusHinweis.vue'
import { api, filterFuerApi } from '../api.ts'
import { datum, datumZeit, fehlerText } from '../texte.ts'

defineProps<{ plus: PlusSchalter }>()

/** Umfang eines Zugangs; delegierte Verwalter sehen statt fremder Adressen „verborgen“ */
interface Umfang {
	dateien?: boolean
	adressen?: string[]
	postfaecher?: number[]
	von?: number
	bis?: number
}

interface Pruefer {
	id: number
	name: string
	gueltig_bis: number
	darf_export: boolean
	gesperrt: boolean
	aktiv: boolean
	letzter_zugriff: number | null
	filter?: Umfang
}

const pruefer = ref<Pruefer[]>([])
const einsichten = ref<Einsicht[]>([])
const form = reactive({ name: '', tage: '30', adressen: '', von: '', bis: '', darfExport: false, dateien: false })
const neuerZugang = ref<{ link: string, passwort: string } | null>(null)

/** Worauf der Zugang begrenzt ist. Ohne Grenze steht das ausdrücklich da: wer freigibt, soll es sehen. */
function umfangText(f?: Umfang): string {
	const teile: string[] = []
	if (f?.adressen?.length) {
		teile.push(t('mailarchiv', 'only {adressen}', { adressen: f.adressen.join(', ') }, undefined, { escape: false, sanitize: false }))
	}
	if (f?.postfaecher?.length) {
		teile.push(n('mailarchiv', '%n mailbox', '%n mailboxes', f.postfaecher.length))
	}
	if (f?.von) {
		teile.push(t('mailarchiv', 'mails from {datum}', { datum: datum(f.von) }))
	}
	if (f?.bis) {
		teile.push(t('mailarchiv', 'mails until {datum}', { datum: datum(f.bis) }))
	}
	return teile.length ? teile.join(' · ') : t('mailarchiv', 'all mails of all mailboxes')
}

function zustandText(z: string): string {
	return ({
		beantragt: t('mailarchiv', 'requested'),
		frei: t('mailarchiv', 'approved'),
		abgelehnt: t('mailarchiv', 'rejected'),
		beendet: t('mailarchiv', 'ended'),
		abgelaufen: t('mailarchiv', 'expired'),
	} as Record<string, string>)[z] ?? z
}

async function laden(): Promise<void> {
	try {
		pruefer.value = await api<Pruefer[]>('get', 'verwaltung/pruefer')
		einsichten.value = await api<Einsicht[]>('get', 'verwaltung/einsicht')
	} catch (e) {
		showError(fehlerText(e))
	}
}

async function anlegen(): Promise<void> {
	const filter: Record<string, unknown> = { ...filterFuerApi({ von: form.von, bis: form.bis }) }
	const adressen = form.adressen.split(',').map(a => a.trim()).filter(a => a !== '')
	if (adressen.length) {
		filter.adressen = adressen
	}
	if (form.dateien) {
		filter.dateien = true
	}
	try {
		neuerZugang.value = await api<{ link: string, passwort: string }>('post', 'verwaltung/pruefer', {
			name: form.name, tage: Number(form.tage) || 30, filter, darfExport: form.darfExport,
		}, true)
		Object.assign(form, { name: '', adressen: '', von: '', bis: '', darfExport: false, dateien: false })
		await laden()
	} catch (e) {
		showError(fehlerText(e))
	}
}

async function sperren(id: number): Promise<void> {
	try {
		await api('post', 'verwaltung/pruefer/' + id + '/sperren')
		await laden()
	} catch (e) {
		showError(fehlerText(e))
	}
}

async function entscheiden(id: number, freigeben: boolean): Promise<void> {
	try {
		await api('post', 'verwaltung/einsicht/' + id, { freigeben }, true)
		await laden()
	} catch (e) {
		showError(fehlerText(e))
	}
}

onMounted(laden)
</script>

<style scoped>
.zugaenge h3 {
	margin-top: 24px;
}

.zugaenge__klein {
	color: var(--color-text-maxcontrast);
}

.zugaenge__liste li {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 8px;
	min-height: 44px;
}

.zugaenge__geheim {
	user-select: all;
	overflow-wrap: anywhere;
}

.zugaenge__aufklapp summary {
	cursor: pointer;
	min-height: 44px;
	display: flex;
	align-items: center;
	gap: 8px;
	font-weight: bold;
}

/* display: flex nimmt dem summary sein Dreieck, ohne Pfeil sieht es aus wie einfacher Text */
.zugaenge__aufklapp summary::before {
	content: '▸';
	color: var(--color-text-maxcontrast);
}

.zugaenge__aufklapp[open] summary::before {
	content: '▾';
}

.zugaenge__formular {
	display: flex;
	flex-direction: column;
	gap: 8px;
	max-width: 560px;
}

.zugaenge__feld {
	display: flex;
	flex-direction: column;
	gap: 2px;
}

.zugaenge__feld span {
	color: var(--color-text-maxcontrast);
}
</style>
