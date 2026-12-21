<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - Integrität: Protokollkette, Tagessiegel mit RFC-3161-Zeitstempel, Prüfung jetzt starten; Protokoll ansehen und als CSV laden.
-->
<template>
	<div class="integritaet">
		<template v-if="daten">
			<dl class="integritaet__daten">
				<dt>{{ t('mailarchiv', 'Log entries') }}</dt>
				<dd>{{ zahl(daten.seq) }}</dd>
				<dt>{{ t('mailarchiv', 'Current chain head') }}</dt>
				<dd class="integritaet__mono">
					{{ daten.kopf }}
				</dd>
				<dt>{{ t('mailarchiv', 'Last check') }}</dt>
				<dd>{{ datumZeit(daten.letzte_pruefung) }}<span v-if="daten.letzte_pruefung_ergebnis"> – {{ daten.letzte_pruefung_ergebnis === 'ok' ? t('mailarchiv', 'no deviations') : t('mailarchiv', 'deviations found') }}</span></dd>
			</dl>
			<div class="integritaet__zeile">
				<NcButton :disabled="laeuft" @click="pruefen(false)">
					{{ t('mailarchiv', 'Check now') }}
				</NcButton>
				<NcButton :disabled="laeuft" @click="pruefen(true)">
					{{ t('mailarchiv', 'Check everything') }}
				</NcButton>
				<NcButton :disabled="laeuft" @click="siegeln">
					{{ t('mailarchiv', 'Seal now') }}
				</NcButton>
				<NcLoadingIcon v-if="laeuft" :size="20" />
			</div>
			<NcNoteCard v-if="ergebnis" :type="ergebnis.ok ? 'success' : 'error'">
				{{ ergebnis.text }}
			</NcNoteCard>

			<h3>{{ t('mailarchiv', 'Daily seals') }}</h3>
			<p class="integritaet__klein">
				{{ t('mailarchiv', 'Every day the chain head is sealed and, if set, sent by email. With Plus it can also be anchored with a signed timestamp.') }}
			</p>
			<div v-if="daten.siegel.length" class="integritaet__rollen">
				<table class="integritaet__tabelle">
					<thead>
						<tr>
							<th scope="col">
								{{ t('mailarchiv', 'Day') }}
							</th>
							<th scope="col" class="zahl">
								{{ t('mailarchiv', 'Entries') }}
							</th>
							<th scope="col" class="zahl">
								{{ t('mailarchiv', 'Mails') }}
							</th>
							<th scope="col">
								{{ t('mailarchiv', 'Anchor') }}
							</th>
							<th scope="col">
								{{ t('mailarchiv', 'Timestamp (RFC 3161)') }}
							</th>
							<th scope="col">
								{{ t('mailarchiv', 'Hash') }}
							</th>
						</tr>
					</thead>
					<tbody>
						<tr v-for="s in daten.siegel" :key="s.tag">
							<th scope="row">
								{{ tagDatum(s.tag) }}
							</th>
							<td class="zahl">
								{{ zahl(s.seq_bis) }}
							</td>
							<td class="zahl">
								{{ zahl(s.mails) }}
							</td>
							<td>{{ s.anker ? t('mailarchiv', 'yes') : '–' }}</td>
							<td :data-test="s.zeitstempel ? 'zeitstempel-ok' : undefined">
								<template v-if="s.zeitstempel">
									<span>{{ t('mailarchiv', 'Timestamp from {stelle}, checked ✓', { stelle: s.zeitstempel.stelle }) }}</span>
									<br>
									<span class="integritaet__klein">{{ datumZeit(s.zeitstempel.zeit) }} · {{ t('mailarchiv', 'Serial number {nummer}', { nummer: s.zeitstempel.serien }) }}</span>
								</template>
								<template v-else>
									–
								</template>
							</td>
							<td class="integritaet__mono">
								{{ s.kopf_hash.slice(0, 16) }}…
							</td>
						</tr>
					</tbody>
				</table>
			</div>
			<p v-if="daten.anker_plus && daten.anker_fehler" data-test="anker-fehler">
				{{ t('mailarchiv', 'The last anchor receipt could not be fetched from Nexthosting. The seal itself is complete; the app tries again for up to seven days.') }}
			</p>
			<ZeitstempelEinstellung v-if="daten.zeitstempel" :info="daten.zeitstempel" @neu="laden" />
		</template>

		<h3>{{ t('mailarchiv', 'Log') }}</h3>
		<form class="integritaet__zeile" @submit.prevent="protokollLaden(0)">
			<NcTextField v-model="filter.art" :label="t('mailarchiv', 'Kind, e.g. export')" />
			<NcTextField v-model="filter.akteur" :label="t('mailarchiv', 'User')" />
			<NcButton type="submit">
				{{ t('mailarchiv', 'Filter') }}
			</NcButton>
			<NcButton @click="csv">
				{{ t('mailarchiv', 'Download as CSV') }}
			</NcButton>
		</form>
		<div class="integritaet__rollen">
			<table class="integritaet__tabelle">
				<thead>
					<tr>
						<th scope="col">
							#
						</th>
						<th scope="col">
							{{ t('mailarchiv', 'Time') }}
						</th>
						<th scope="col">
							{{ t('mailarchiv', 'Kind') }}
						</th>
						<th scope="col">
							{{ t('mailarchiv', 'User') }}
						</th>
						<th scope="col">
							{{ t('mailarchiv', 'Details') }}
						</th>
					</tr>
				</thead>
				<tbody>
					<tr v-for="e in eintraege" :key="e.seq">
						<td>{{ e.seq }}</td>
						<td>{{ datumZeit(e.zeit) }}</td>
						<td>{{ e.art }}</td>
						<td>{{ e.akteur }}</td>
						<td class="integritaet__mono integritaet__daten-zelle">
							{{ JSON.stringify(e.daten) }}
						</td>
					</tr>
				</tbody>
			</table>
		</div>
		<div class="integritaet__zeile">
			<NcButton v-if="offset > 0" @click="protokollLaden(Math.max(0, offset - 100))">
				{{ t('mailarchiv', 'Newer') }}
			</NcButton>
			<NcButton v-if="eintraege.length === 100" @click="protokollLaden(offset + 100)">
				{{ t('mailarchiv', 'Older') }}
			</NcButton>
		</div>
	</div>
</template>

<script setup lang="ts">
import type { Siegel, Stand, ZeitstempelInfo } from './typen.ts'

import { showError } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import { onMounted, reactive, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import ZeitstempelEinstellung from './ZeitstempelEinstellung.vue'
import { api, formularSenden } from '../api.ts'
import { beiPlusWechsel } from '../lizenz/plusWechsel.ts'
import { datumZeit, fehlerText, tagDatum, zahl } from '../texte.ts'

defineProps<{ stand: Stand }>()
const emit = defineEmits<{ neu: [] }>()

interface Daten {
	seq: number
	kopf: string
	siegel: Siegel[]
	letzte_pruefung: number | null
	letzte_pruefung_ergebnis: string
	anker_plus: boolean
	anker_fehler?: boolean
	zeitstempel?: ZeitstempelInfo
}

interface Eintrag {
	seq: number
	zeit: number
	art: string
	akteur: string
	daten: unknown
}

const daten = ref<Daten | null>(null)
const laeuft = ref(false)
const ergebnis = ref<{ ok: boolean, text: string } | null>(null)
const filter = reactive({ art: '', akteur: '' })
const eintraege = ref<Eintrag[]>([])
const offset = ref(0)

async function laden(): Promise<void> {
	try {
		daten.value = await api<Daten>('get', 'verwaltung/integritaet')
	} catch (e) {
		showError(fehlerText(e))
	}
}

async function pruefen(voll: boolean): Promise<void> {
	laeuft.value = true
	try {
		const r = await api<{ dateien: number, abweichungen: number, kette_ok: boolean, kette_geprueft: number, siegel_abweichungen: string[], fertig: boolean }>('post', 'verwaltung/integritaet/pruefen', { voll })
		const ok = r.abweichungen === 0 && r.kette_ok && r.siegel_abweichungen.length === 0
		ergebnis.value = {
			ok,
			text: (ok ? t('mailarchiv', 'No deviations.') : t('mailarchiv', 'Deviations found! Details are in the log.'))
				+ ' ' + n('mailarchiv', '%n file checked', '%n files checked', r.dateien)
				+ ', ' + n('mailarchiv', '%n log entry checked', '%n log entries checked', r.kette_geprueft)
				+ (r.fertig ? '.' : ' ' + t('mailarchiv', '(continues in the background)'))
				+ (r.siegel_abweichungen.length ? ' ' + t('mailarchiv', 'Seals affected: {liste}.', { liste: siegelListe(r.siegel_abweichungen) }) : ''),
		}
		await laden()
		emit('neu')
	} catch (e) {
		showError(fehlerText(e))
	} finally {
		laeuft.value = false
	}
}

/** Tage der abweichenden Siegel; Kennungen der Kettenprüfung (z. B. kette_gekuerzt) bleiben, wie sie im Protokoll stehen */
function siegelListe(liste: string[]): string {
	return liste.slice(0, 10).map(tagDatum).join(', ') + (liste.length > 10 ? ', …' : '')
}

async function siegeln(): Promise<void> {
	laeuft.value = true
	try {
		await api('post', 'verwaltung/integritaet/siegel')
		await laden()
	} catch (e) {
		showError(fehlerText(e))
	} finally {
		laeuft.value = false
	}
}

async function protokollLaden(ab: number): Promise<void> {
	try {
		const p: Record<string, string | number> = { offset: ab }
		if (filter.art.trim()) {
			p.art = filter.art.trim()
		}
		if (filter.akteur.trim()) {
			p.akteur = filter.akteur.trim()
		}
		eintraege.value = await api<Eintrag[]>('get', 'verwaltung/protokoll', p)
		offset.value = ab
	} catch (e) {
		showError(fehlerText(e))
	}
}

function csv(): void {
	formularSenden('/verwaltung/protokoll.csv', { art: filter.art.trim(), akteur: filter.akteur.trim() })
}

// Test gestartet oder Plan gewechselt: sonst bliebe „Braucht Plus“ bis zum Neuladen stehen
beiPlusWechsel(() => { laden() })

onMounted(() => {
	laden()
	protokollLaden(0)
})
</script>

<style scoped>
.integritaet h3 {
	margin-top: 24px;
}

.integritaet__klein {
	color: var(--color-text-maxcontrast);
}

.integritaet__daten {
	display: grid;
	grid-template-columns: max-content 1fr;
	gap: 4px 12px;
}

.integritaet__daten dt {
	width: auto;
	padding: 0;
	color: var(--color-text-maxcontrast);
	text-align: start;
}

.integritaet__daten dd {
	margin: 0;
	padding: 0;
	overflow-wrap: anywhere;
}

.integritaet__mono {
	font-family: monospace;
}

.integritaet__zeile {
	display: flex;
	flex-wrap: wrap;
	align-items: flex-end;
	gap: 8px;
	margin: 8px 0;
}

.integritaet__rollen {
	overflow-x: auto;
}

.integritaet__tabelle {
	width: 100%;
	border-collapse: collapse;
}

.integritaet__tabelle th,
.integritaet__tabelle td {
	padding: 4px 8px;
	text-align: start;
	border-bottom: 1px solid var(--color-border);
	vertical-align: top;
	white-space: normal;
}

.integritaet__tabelle td .integritaet__klein {
	overflow-wrap: anywhere;
}

.integritaet__tabelle .zahl {
	text-align: end;
}

.integritaet__daten-zelle {
	max-width: 420px;
	overflow-wrap: anywhere;
	font-size: 0.85em;
}
</style>
