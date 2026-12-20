<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="uebersicht">
		<NcNoteCard v-for="(w, i) in stand.warnungen" :key="i" :type="w.art === 'kulanz' || w.art === 'sqlite' ? 'warning' : 'error'">
			{{ warnText(w) }}
		</NcNoteCard>

		<dl class="uebersicht__kacheln">
			<div class="uebersicht__kachel">
				<dt>{{ t('mailarchiv', 'Archived mails') }}</dt>
				<dd>{{ zahl(stand.mails) }}</dd>
			</div>
			<div class="uebersicht__kachel">
				<dt>{{ t('mailarchiv', 'Storage used') }}</dt>
				<dd>{{ groesse(stand.bytes) }}</dd>
			</div>
			<div class="uebersicht__kachel">
				<dt>{{ t('mailarchiv', 'Mailboxes in the plan') }}</dt>
				<dd>{{ kontingentText }}</dd>
			</div>
			<div class="uebersicht__kachel">
				<dt>{{ t('mailarchiv', 'Last retrieval') }}</dt>
				<dd>{{ datumZeit(stand.letzte_abholung) }}</dd>
			</div>
			<div class="uebersicht__kachel">
				<dt>{{ t('mailarchiv', 'Last integrity check') }}</dt>
				<dd>{{ datumZeit(stand.letzte_pruefung) }}<span v-if="stand.letzte_pruefung_ergebnis"> – {{ pruefErgebnis }}</span></dd>
			</div>
			<div class="uebersicht__kachel">
				<dt>{{ t('mailarchiv', 'Last daily seal') }}</dt>
				<dd>{{ tagDatum(stand.letztes_siegel?.tag) }}</dd>
			</div>
			<div v-if="stand.index_fehler > 0" class="uebersicht__kachel uebersicht__kachel--warnung">
				<dt>{{ t('mailarchiv', 'Could not be indexed') }}</dt>
				<dd>{{ zahl(stand.index_fehler) }}</dd>
			</div>
			<div v-if="stand.index_offen > 0" class="uebersicht__kachel">
				<dt>{{ t('mailarchiv', 'Waiting for the search index') }}</dt>
				<dd>{{ zahl(stand.index_offen) }}</dd>
			</div>
		</dl>

		<h3>{{ t('mailarchiv', 'Mailboxes') }}</h3>
		<p v-if="stand.postfaecher.length === 0">
			{{ t('mailarchiv', 'No mailbox is connected yet. Start under “Mailboxes”.') }}
		</p>
		<table v-else class="uebersicht__tabelle">
			<thead>
				<tr>
					<th scope="col">
						{{ t('mailarchiv', 'Mailbox') }}
					</th>
					<th scope="col">
						{{ t('mailarchiv', 'State') }}
					</th>
					<th scope="col" class="zahl">
						{{ t('mailarchiv', 'Mails') }}
					</th>
					<th scope="col" class="zahl">
						{{ t('mailarchiv', 'Today') }}
					</th>
					<th scope="col">
						{{ t('mailarchiv', 'Last run') }}
					</th>
				</tr>
			</thead>
			<tbody>
				<tr v-for="p in stand.postfaecher" :key="p.id">
					<th scope="row">
						{{ p.name }}
					</th>
					<td><ZustandMarke :zustand="p.zustand" /></td>
					<td class="zahl">
						{{ zahl(p.mails) }}
					</td>
					<td class="zahl">
						{{ zahl(p.heute) }} / {{ zahl(stand.einstellungen.tagesgrenze) }}
					</td>
					<td>{{ datumZeit(p.letzter_lauf) }}</td>
				</tr>
			</tbody>
		</table>
	</div>
</template>

<script setup lang="ts">
import type { PlusSchalter, Stand } from './typen.ts'

import { t } from '@nextcloud/l10n'
import { computed } from 'vue'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import ZustandMarke from './ZustandMarke.vue'
import { datumZeit, groesse, tagDatum, zahl } from '../texte.ts'

const props = defineProps<{
	stand: Stand
	plus: PlusSchalter
}>()

defineEmits<{ neu: [] }>()

const kontingentText = computed(() => {
	const k = props.stand.kontingent
	if (k.erlaubt === null) {
		return t('mailarchiv', '{genutzt} (unlimited)', { genutzt: k.genutzt })
	}
	return t('mailarchiv', '{genutzt} of {erlaubt}', { genutzt: k.genutzt, erlaubt: k.erlaubt })
})

const pruefErgebnis = computed(() => (props.stand.letzte_pruefung_ergebnis === 'ok'
	? t('mailarchiv', 'no deviations')
	: t('mailarchiv', 'deviations found')))

function warnText(w: { art: string, postfach?: string, bis?: string | null }): string {
	switch (w.art) {
	case 'fehler_24h':
		return t('mailarchiv', 'The mailbox {name} has not been retrieved for more than 24 hours because of an error.', { name: w.postfach ?? '' })
	case 'pausiert_lizenz':
		return t('mailarchiv', 'The mailbox {name} is paused because it is not covered by the plan. Archived mails stay readable.', { name: w.postfach ?? '' })
	case 'pausiert_konto':
		return t('mailarchiv', 'The mailbox {name} is paused: sign-in with Google or Microsoft is part of Plus. Nothing was deleted; retrieval resumes when Plus is active again.', { name: w.postfach ?? '' })
	case 'neu_anmelden':
		return t('mailarchiv', 'The sign-in for mailbox {name} expired or was revoked. Sign in again on the mailboxes page.', { name: w.postfach ?? '' })
	case 'kein_cron':
		return t('mailarchiv', 'Background jobs do not run via cron. Retrieval is slow and incomplete. Please switch to cron in the basic settings.')
	case 'sqlite':
		return t('mailarchiv', 'The archive is large and Nextcloud uses SQLite. Please switch to MariaDB/MySQL or PostgreSQL.')
	case 'kulanz':
		return t('mailarchiv', 'Our license server is not reachable. Plus keeps running for now.')
	default:
		return w.art
	}
}
</script>

<style scoped>
.uebersicht__kacheln {
	display: grid;
	grid-template-columns: repeat(auto-fill, minmax(180px, 1fr));
	gap: 12px;
	margin: 0 0 24px;
}

.uebersicht__kachel {
	padding: 12px;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
}

.uebersicht__kachel--warnung {
	border-color: var(--color-warning);
}

.uebersicht__kachel dt,
.uebersicht__kachel dd {
	display: block;
	width: auto;
	padding: 0;
	text-align: start;
}

.uebersicht__kachel dt {
	color: var(--color-text-maxcontrast);
}

.uebersicht__kachel dd {
	margin: 4px 0 0;
	font-size: 1.3em;
	font-weight: bold;
}

.uebersicht__tabelle {
	width: 100%;
	border-collapse: collapse;
	display: block;
	overflow-x: auto;
}

.uebersicht__tabelle th,
.uebersicht__tabelle td {
	padding: 6px 8px;
	text-align: start;
	border-bottom: 1px solid var(--color-border);
	white-space: nowrap;
}

.uebersicht__tabelle .zahl {
	text-align: end;
}
</style>
