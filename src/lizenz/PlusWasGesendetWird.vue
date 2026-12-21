<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
  - Lizenzpaket 1.5.1 – erzeugt aus pakete/lizenz/ui/PlusWasGesendetWird.vue, nicht hier ändern (node ops/lizenz-kopieren.mjs)
  -
  - Kasten „Was gesendet wird“ (PLAN-0 6.3): immer sichtbar, ohne Lizenz aufgeklappt, zeigt die ECHTEN Werte dieser
  - Nextcloud (LizenzDienst::gesendeteWerte), also genau das, was bei der nächsten Anfrage übertragen würde.
-->
<template>
	<details class="plus-gesendet" :open="offen" @toggle="umschalten">
		<summary class="plus-gesendet__titel">
			{{ t('mailarchiv', 'What this app sends to us') }}
		</summary>
		<p>{{ t('mailarchiv', 'Without a key and without a trial this app sends nothing to us.') }}</p>
		<p>{{ t('mailarchiv', 'With a key or a trial it asks {server} (servers in Germany) once a day and sends only:', { server: 'lizenz.nexthosting.net' }) }}</p>
		<table class="plus-gesendet__tabelle">
			<caption class="hidden-visually">
				{{ t('mailarchiv', 'Values this Nextcloud would send') }}
			</caption>
			<thead>
				<tr>
					<th scope="col">
						{{ t('mailarchiv', 'What') }}
					</th>
					<th scope="col">
						{{ t('mailarchiv', 'Value of this Nextcloud') }}
					</th>
				</tr>
			</thead>
			<tbody>
				<tr>
					<th scope="row">
						{{ t('mailarchiv', 'The license key') }}
					</th>
					<td>{{ schluessel ?? t('mailarchiv', '(none stored)') }}</td>
				</tr>
				<tr>
					<th scope="row">
						{{ t('mailarchiv', 'The address of this Nextcloud') }}
						<span class="plus-gesendet__erklaerung">{{ t('mailarchiv', 'In plain text. A key works on one Nextcloud; the address shows you in the customer area where your key is used.') }}</span>
					</th>
					<td><code>{{ gesendet.adresse }}</code></td>
				</tr>
				<tr>
					<th scope="row">
						{{ t('mailarchiv', 'An ID of this installation') }}
						<span class="plus-gesendet__erklaerung">{{ t('mailarchiv', 'A hash of the internal instance number. We cannot read the number from it.') }}</span>
					</th>
					<td><code>{{ gesendet.kennung }}</code></td>
				</tr>
				<tr>
					<th scope="row">
						{{ t('mailarchiv', 'An ID of this Nextcloud') }}
						<span class="plus-gesendet__erklaerung">{{ t('mailarchiv', 'A hash of the internal instance number and the address. We can read neither the address nor the number from it.') }}</span>
					</th>
					<td><code>{{ gesendet.instanz }}</code></td>
				</tr>
				<tr>
					<th scope="row">
						{{ t('mailarchiv', 'App and version') }}
					</th>
					<td><code>{{ gesendet.app }} {{ gesendet.app_version }}</code></td>
				</tr>
				<tr>
					<th scope="row">
						{{ t('mailarchiv', 'Nextcloud version') }}
					</th>
					<td><code>{{ gesendet.nc_version }}</code></td>
				</tr>
				<tr>
					<th scope="row">
						{{ t('mailarchiv', 'A random number') }}
						<span class="plus-gesendet__erklaerung">{{ t('mailarchiv', 'So that the answer belongs to this request. The random number of the previous answer is sent along, so that we notice if two installations share one key.') }}</span>
					</th>
					<td>{{ t('mailarchiv', 'new for every request') }}</td>
				</tr>
				<tr v-if="inhalte">
					<th scope="row">
						{{ t('mailarchiv', 'With Plus, for maintained content: the name and version of each content package') }}
						<span class="plus-gesendet__erklaerung">{{ t('mailarchiv', 'Together with the values above, once a day, so that only newer signed packages are sent back.') }}</span>
					</th>
					<td>{{ t('mailarchiv', 'only with Plus') }}</td>
				</tr>
				<tr v-if="anker">
					<th scope="row">
						{{ t('mailarchiv', 'With Plus, for timestamps: the day, a running number and a hash value of the log chain') }}
						<span class="plus-gesendet__erklaerung">{{ t('mailarchiv', 'Never content, names or addresses. Can be switched off in the settings of the app.') }}</span>
					</th>
					<td>{{ t('mailarchiv', 'only with Plus') }}</td>
				</tr>
				<tr v-if="gesendet.ort_senden">
					<th scope="row">
						{{ t('mailarchiv', 'Only when starting the trial: a hash of the address only') }}
						<span class="plus-gesendet__erklaerung">{{ t('mailarchiv', 'So that the trial runs once per address. We do not see the address itself, but we could check whether an address known to us matches.') }}</span>
					</th>
					<td><code>{{ gesendet.ort }}</code></td>
				</tr>
			</tbody>
		</table>
		<p>{{ t('mailarchiv', 'Like every request on the internet, our server sees the IP address. The web server log keeps it shortened for at most 7 days. The license database never stores the IP address, only a checksum of the shortened network (for at most 30 days, for trials 12 months), so that we notice a key used from changing places.') }}</p>
		<p>{{ t('mailarchiv', 'Never sent: contents, files, user names, email addresses, numbers of users.') }}</p>
		<p>{{ t('mailarchiv', 'If our server cannot be reached, Plus keeps running for 14 days. If Plus ends, all data stays readable and exportable.') }}</p>
		<p v-if="gesendet.ziel !== 'lizenz.nexthosting.net'" class="plus-gesendet__ziel">
			{{ t('mailarchiv', 'Requests currently go to: {ziel}', { ziel: gesendet.ziel }) }}
		</p>
	</details>
</template>

<script setup lang="ts">
import type { Gesendet } from './lizenzApi.ts'

import { t } from '@nextcloud/l10n'
import { ref, watch } from 'vue'

const props = defineProps<{
	gesendet: Gesendet
	/** Verdeckter Schlüssel (nie der Klartext) oder null. */
	schluessel: string | null
	/** Vor dem ersten Klick aufgeklappt: ohne Lizenz offen, sonst zu (bleibt aber sichtbar). */
	anfangsOffen: boolean
	/** App holt gepflegte Inhaltspakete (SCHNITTSTELLE 3.15) */
	inhalte?: boolean
	/** App holt Zeitstempel-Anker (SCHNITTSTELLE 3.13) */
	anker?: boolean
}>()

const offen = ref(props.anfangsOffen)
const vomNutzer = ref(false)
watch(() => props.anfangsOffen, (neu) => {
	if (!vomNutzer.value) {
		offen.value = neu
	}
})

function umschalten(e: Event): void {
	const neu = (e.target as HTMLDetailsElement).open
	if (neu !== offen.value) {
		vomNutzer.value = true
		offen.value = neu
	}
}
</script>

<style scoped>
.plus-gesendet {
	margin-block: calc(var(--default-grid-baseline) * 4);
	padding: calc(var(--default-grid-baseline) * 3) calc(var(--default-grid-baseline) * 4);
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
	max-width: 900px;
}

.plus-gesendet__titel {
	font-weight: bold;
	cursor: pointer;
	min-height: var(--default-clickable-area);
	display: flex;
	align-items: center;
}

/* display: flex nimmt summary den Pfeil des Browsers; ohne ihn sieht man nicht, dass sich der Bereich aufklappen lässt */
.plus-gesendet__titel::before {
	content: '▸' / '';
	margin-inline-end: calc(var(--default-grid-baseline) * 2);
}

.plus-gesendet[open] > .plus-gesendet__titel::before {
	content: '▾' / '';
}

.plus-gesendet__titel:focus-visible {
	outline: 2px solid var(--color-main-text);
	outline-offset: 2px;
}

.plus-gesendet p {
	margin-block: calc(var(--default-grid-baseline) * 2);
}

.plus-gesendet__tabelle {
	width: 100%;
	border-collapse: collapse;
	/* feste Spaltenbreiten, damit lange Kennungen umbrechen statt die Seite zu verbreitern */
	table-layout: fixed;
}

.plus-gesendet__tabelle th,
.plus-gesendet__tabelle td {
	text-align: start;
	vertical-align: top;
	white-space: normal;
	padding: var(--default-grid-baseline) calc(var(--default-grid-baseline) * 2);
	border-bottom: 1px solid var(--color-border);
}

.plus-gesendet__tabelle tbody th {
	font-weight: normal;
}

.plus-gesendet__tabelle thead th:first-child {
	width: 50%;
}

.plus-gesendet__tabelle td,
.plus-gesendet__tabelle code {
	overflow-wrap: anywhere;
}

.plus-gesendet__erklaerung {
	display: block;
	color: var(--color-text-maxcontrast);
}

.plus-gesendet__ziel {
	color: var(--color-error-text);
	font-weight: bold;
}
</style>
