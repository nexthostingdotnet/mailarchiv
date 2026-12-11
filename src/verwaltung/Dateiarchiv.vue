<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - Verwaltung des Dateiarchivs: Zusatzbaustein und Speicher, Zufuhr (Eingangsordner, Flow-Regel), Aufbewahrung je Art,
  - Zeitanker und Prüfung. Gruppe, Eingangsordner und Anker ändern nur volle Admins (der Server prüft das selbst).
-->
<template>
	<div class="dateiarchiv">
		<div v-if="!daten" class="dateiarchiv__laden">
			<NcLoadingIcon :size="32" :name="t('mailarchiv', 'Loading')" />
		</div>
		<template v-else>
			<section class="dateiarchiv__kacheln" :aria-label="t('mailarchiv', 'State')">
				<div class="dateiarchiv__kachel">
					<span class="dateiarchiv__kachel-name">{{ t('mailarchiv', 'Add-on') }}</span>
					<strong>{{ daten.plus ? t('mailarchiv', 'active') : t('mailarchiv', 'not active') }}</strong>
					<span v-if="daten.kontingent">{{ t('mailarchiv', '{gesamt} storage', { gesamt: groesseDezimal(daten.kontingent) }) }}</span>
				</div>
				<div class="dateiarchiv__kachel">
					<span class="dateiarchiv__kachel-name">{{ t('mailarchiv', 'Archived files') }}</span>
					<strong>{{ zahl(daten.dateien) }}</strong>
					<span>{{ groesseDezimal(daten.bytes) }}</span>
				</div>
				<div class="dateiarchiv__kachel">
					<span class="dateiarchiv__kachel-name">{{ t('mailarchiv', 'Waiting') }}</span>
					<strong>{{ zahl(daten.wartend) }}</strong>
					<span>{{ t('mailarchiv', 'from input folders and rules') }}</span>
				</div>
				<div class="dateiarchiv__kachel">
					<span class="dateiarchiv__kachel-name">{{ t('mailarchiv', 'Last anchor') }}</span>
					<strong>{{ daten.anker.length ? datumZeit(daten.anker[0].zeit) : '–' }}</strong>
					<span v-if="daten.anker.length">{{ t('mailarchiv', 'up to entry #{seq}', { seq: daten.anker[0].seq }) }}</span>
				</div>
			</section>
			<NcProgressBar v-if="daten.kontingent"
				:value="belegtProzent"
				:error="belegtProzent >= 95"
				:aria-label="t('mailarchiv', 'Storage used')" />
			<NcNoteCard v-if="!daten.plus" type="info">
				{{ t('mailarchiv', 'The file archive is an add-on to Plus with its own storage (50, 250 or 1,000 GB). Without it, files already archived stay readable, checkable and exportable; new files are not accepted.') }}
			</NcNoteCard>
			<NcNoteCard v-if="daten.anker_hinweis" type="warning">
				{{ ankerHinweisText(daten.anker_hinweis.grund) }}
			</NcNoteCard>

			<template v-if="daten.loeschantraege.length">
				<h3>{{ t('mailarchiv', 'Deletion requests') }}</h3>
				<p class="dateiarchiv__klein">
					{{ t('mailarchiv', 'A second person decides. Approving deletes the file and its row; the log keeps checksum, size, type and who requested and approved it.') }}
				</p>
				<ul class="dateiarchiv__antraege">
					<li v-for="a in daten.loeschantraege" :key="a.antrag" class="dateiarchiv__antrag">
						<div>
							<strong>{{ a.name }}</strong>
							<span class="dateiarchiv__klein">{{ artName(a.art) }} · {{ groesse(a.groesse) }} · {{ t('mailarchiv', 'requested by {von} on {datum}', { von: a.von, datum: datumZeit(a.zeit) }) }}</span>
							<span v-if="a.vor_fristende" class="dateiarchiv__ungueltig">{{ t('mailarchiv', 'The retention period of this file has not ended yet.') }}</span>
							<q>{{ a.grund }}</q>
						</div>
						<div class="dateiarchiv__knoepfe">
							<span v-if="a.von === daten.ich" class="dateiarchiv__klein">{{ t('mailarchiv', 'A second person has to decide this.') }}</span>
							<template v-else>
								<NcButton variant="error" :disabled="laeuft" @click="entscheiden(a.antrag, true)">
									{{ t('mailarchiv', 'Approve and delete') }}
								</NcButton>
								<NcButton :disabled="laeuft" @click="entscheiden(a.antrag, false)">
									{{ t('mailarchiv', 'Reject') }}
								</NcButton>
							</template>
						</div>
					</li>
				</ul>
			</template>

			<template v-if="daten.abgelehnt.length">
				<h3>{{ t('mailarchiv', 'Not archived') }}</h3>
				<NcNoteCard type="warning">
					{{ n('mailarchiv', '%n file from input folders or rules could not be archived in the last 30 days. It stays where it is, but it is not in the archive.', '%n files from input folders or rules could not be archived in the last 30 days. They stay where they are, but they are not in the archive.', daten.abgelehnt.length) }}
				</NcNoteCard>
				<table class="dateiarchiv__tabelle">
					<thead>
						<tr>
							<th scope="col">
								{{ t('mailarchiv', 'Time') }}
							</th>
							<th scope="col">
								{{ t('mailarchiv', 'File') }}
							</th>
							<th scope="col">
								{{ t('mailarchiv', 'Reason') }}
							</th>
						</tr>
					</thead>
					<tbody>
						<tr v-for="(a, i) in daten.abgelehnt" :key="i">
							<td>{{ datumZeit(a.zeit) }}</td>
							<td>{{ a.herkunft || a.name }}</td>
							<td>{{ abgelehntText(a.grund) }}</td>
						</tr>
					</tbody>
				</table>
				<NcButton :disabled="laeuft" @click="abgelehntLeeren">
					{{ t('mailarchiv', 'Clear list') }}
				</NcButton>
			</template>

			<h3>{{ t('mailarchiv', 'Timestamp anchor and check') }}</h3>
			<p class="dateiarchiv__klein">
				{{ t('mailarchiv', 'New entries are sent to the timestamp service as a hash of the log chain head together with the number and total size of the files (no names, no contents), at most once an hour. The signed answer shows that the files existed unchanged at that time.') }}
			</p>
			<div class="dateiarchiv__zeile">
				<NcButton :disabled="laeuft || !daten.plus" @click="verankern">
					{{ t('mailarchiv', 'Anchor now') }}
				</NcButton>
				<NcButton :disabled="laeuft" @click="pruefen">
					{{ t('mailarchiv', 'Check all files now') }}
				</NcButton>
				<NcLoadingIcon v-if="laeuft" :size="20" />
			</div>
			<NcNoteCard v-if="daten.pruefung" :type="daten.pruefung.ok ? 'success' : 'error'">
				<template v-if="daten.pruefung.ok">
					{{ t('mailarchiv', 'Last check {datum}: no deviations.', { datum: datumZeit(daten.pruefung.zeit) }) }}
				</template>
				<template v-else>
					{{ t('mailarchiv', 'Last check {datum}: deviations found.', { datum: datumZeit(daten.pruefung.zeit) }) }}
					<ul class="dateiarchiv__fehler">
						<li v-for="(f, i) in [...daten.pruefung.fehler, ...daten.pruefung.anker_fehler].slice(0, 10)" :key="i">
							{{ pruefFehlerText(f) }}
						</li>
					</ul>
				</template>
				<p v-if="daten.pruefung.runde_tage" class="dateiarchiv__runde">
					{{ t('mailarchiv', 'This check recalculated {geprueft} of {bestand}. All files are recalculated at least every {tage} days.', { geprueft: groesseDezimal(daten.pruefung.bytes ?? 0), bestand: groesseDezimal(daten.pruefung.bestand_bytes ?? 0), tage: daten.pruefung.runde_tage }) }}
				</p>
			</NcNoteCard>
			<table v-if="daten.anker.length" class="dateiarchiv__tabelle">
				<thead>
					<tr>
						<th scope="col">
							{{ t('mailarchiv', 'Time') }}
						</th>
						<th scope="col" class="zahl">
							{{ t('mailarchiv', 'Entry') }}
						</th>
						<th scope="col" class="zahl">
							{{ t('mailarchiv', 'Files') }}
						</th>
						<th scope="col" class="zahl">
							{{ t('mailarchiv', 'Size') }}
						</th>
						<th scope="col">
							{{ t('mailarchiv', 'Hash') }}
						</th>
					</tr>
				</thead>
				<tbody>
					<tr v-for="a in daten.anker" :key="a.id">
						<th scope="row">
							<template v-if="a.gueltig">
								{{ datumZeit(a.zeit) }}
							</template>
							<span v-else class="dateiarchiv__ungueltig">{{ t('mailarchiv', 'Timestamp could not be verified') }}</span>
						</th>
						<td class="zahl">
							{{ a.seq }}
						</td>
						<td class="zahl">
							{{ zahl(a.dateien) }}
						</td>
						<td class="zahl">
							{{ groesse(a.bytes) }}
						</td>
						<td class="dateiarchiv__mono">
							{{ a.kopf_hash.slice(0, 16) }}…
						</td>
					</tr>
				</tbody>
			</table>

			<h3>{{ t('mailarchiv', 'Who sees the file archive') }}</h3>
			<p class="dateiarchiv__klein">
				{{ t('mailarchiv', 'Archive administrators always see it. Members of this group can search, open and export files, and upload new ones with the add-on.') }}
			</p>
			<NcTextField v-model="form.gruppe" :label="t('mailarchiv', 'Group (ID)')" :disabled="!daten.darf_alles" />

			<h3>{{ t('mailarchiv', 'Input folders') }}</h3>
			<p class="dateiarchiv__klein">
				{{ t('mailarchiv', 'New or changed files in these folders are archived automatically within a few minutes. A changed file is archived as a new version; the old one stays.') }}
			</p>
			<table v-if="form.ordner.length" class="dateiarchiv__tabelle">
				<thead>
					<tr>
						<th scope="col">
							{{ t('mailarchiv', 'User') }}
						</th>
						<th scope="col">
							{{ t('mailarchiv', 'Folder') }}
						</th>
						<th scope="col">
							{{ t('mailarchiv', 'Type') }}
						</th>
						<th scope="col">
							<span class="hidden-visually">{{ t('mailarchiv', 'Actions') }}</span>
						</th>
					</tr>
				</thead>
				<tbody>
					<tr v-for="(o, i) in form.ordner" :key="i">
						<td>
							<input v-model="o.nutzer"
								type="text"
								:aria-label="t('mailarchiv', 'User')"
								:disabled="!daten.darf_alles">
						</td>
						<td>
							<input v-model="o.pfad"
								type="text"
								:placeholder="t('mailarchiv', 'e.g. Accounting/Inbox')"
								:aria-label="t('mailarchiv', 'Folder')"
								:disabled="!daten.darf_alles">
						</td>
						<td>
							<select v-model="o.art" :aria-label="t('mailarchiv', 'Type')" :disabled="!daten.darf_alles">
								<option value="auto">
									{{ artName('auto') }}
								</option>
								<option v-for="a in ARTEN" :key="a" :value="a">
									{{ artName(a) }}
								</option>
							</select>
						</td>
						<td class="dateiarchiv__aktionen">
							<NcButton v-if="gespeichert(i)"
								variant="tertiary"
								:disabled="!daten.plus"
								@click="einlesen(i)">
								{{ t('mailarchiv', 'Read in now') }}
							</NcButton>
							<NcButton variant="tertiary"
								:aria-label="t('mailarchiv', 'Remove folder')"
								:disabled="!daten.darf_alles"
								@click="form.ordner.splice(i, 1)">
								<template #icon>
									<IconDelete :size="20" />
								</template>
							</NcButton>
						</td>
					</tr>
				</tbody>
			</table>
			<NcButton :disabled="!daten.darf_alles || form.ordner.length >= 20" @click="form.ordner.push({ nutzer: '', pfad: '', art: 'auto' })">
				<template #icon>
					<IconPlus :size="20" />
				</template>
				{{ t('mailarchiv', 'Add folder') }}
			</NcButton>

			<h3>{{ t('mailarchiv', 'Rule in Flow') }}</h3>
			<p class="dateiarchiv__klein">
				{{ t('mailarchiv', 'With the Flow app you can archive files by tag, file type or folder: add the action “Store in file archive” under Administration settings → Flow and choose the type.') }}
				<a :href="flowUrl">{{ t('mailarchiv', 'Open Flow') }}</a>
			</p>

			<h3>{{ t('mailarchiv', 'Retention per type') }}</h3>
			<p class="dateiarchiv__klein">
				{{ t('mailarchiv', 'Years after the end of the calendar year of archiving. Shown with each file as “keep until”; files are not deleted automatically. 0 means no period.') }}
			</p>
			<div class="dateiarchiv__jahre">
				<label v-for="a in ARTEN" :key="a" class="dateiarchiv__feld">
					<span>{{ artName(a) }}</span>
					<input v-model.number="form.jahre[a]"
						type="number"
						min="0"
						max="30">
				</label>
			</div>

			<h3>{{ t('mailarchiv', 'More settings') }}</h3>
			<div class="dateiarchiv__jahre">
				<label class="dateiarchiv__feld">
					<span>{{ t('mailarchiv', 'Largest file (MB)') }}</span>
					<input v-model.number="form.max_mb"
						type="number"
						min="1"
						max="4096">
				</label>
			</div>
			<NcCheckboxRadioSwitch v-model="form.anker_an" type="switch" :disabled="!daten.darf_alles">
				{{ t('mailarchiv', 'Anchor the file archive with a signed timestamp') }}
			</NcCheckboxRadioSwitch>
			<p v-if="!daten.darf_alles" class="dateiarchiv__klein">
				{{ t('mailarchiv', 'Group, input folders and timestamp anchor can only be changed by administrators.') }}
			</p>

			<div class="dateiarchiv__zeile">
				<NcButton variant="primary" :disabled="speichert" @click="speichern">
					{{ t('mailarchiv', 'Save') }}
				</NcButton>
				<NcLoadingIcon v-if="speichert" :size="20" />
			</div>
		</template>
	</div>
</template>

<script setup lang="ts">
import type { Art } from '../dateien/dateiApi.ts'

import { showError, showSuccess } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { computed, onMounted, reactive, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcProgressBar from '@nextcloud/vue/components/NcProgressBar'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import IconDelete from 'vue-material-design-icons/Delete.vue'
import IconPlus from 'vue-material-design-icons/Plus.vue'
import { api } from '../api.ts'
import { ankerHinweisText, ARTEN, artName } from '../dateien/dateiApi.ts'
import { datumZeit, fehlerText, groesse, groesseDezimal, zahl } from '../texte.ts'

interface Ordner {
	nutzer: string
	pfad: string
	art: Art | 'auto'
}

interface Einstellungen {
	gruppe: string
	anker_an: boolean
	max_mb: number
	jahre: Record<string, number>
	ordner: Ordner[]
}

interface Status {
	plus: boolean
	kontingent: number | null
	dateien: number
	bytes: number
	wartend: number
	einstellungen: Einstellungen
	anker: { id: number, tag: string, seq: number, kopf_hash: string, dateien: number, bytes: number, zeit: number | null, gueltig: boolean }[]
	anker_hinweis: { grund: string, tag: string, seq: number, zeit: number } | null
	verankert_bis: number
	pruefung: { zeit: number, ok: boolean, dateien: number, abweichungen: number, fehler: { art: string, id: number }[], anker_fehler: { art: string, seq: number }[], bytes?: number, bestand_bytes?: number, runde_tage?: number } | null
	darf_alles: boolean
	abgelehnt: { zeit: number, name: string, herkunft: string, grund: string }[]
	loeschantraege: { antrag: number, zeit: number, von: string, grund: string, vor_fristende: boolean, datei: number, name: string, art: Art, frist_bis: number | null, groesse: number }[]
	ich: string
}

const daten = ref<Status | null>(null)
const form = reactive<Einstellungen>({ gruppe: '', anker_an: true, max_mb: 512, jahre: {}, ordner: [] })
const laeuft = ref(false)
const speichert = ref(false)
const flowUrl = generateUrl('/settings/admin/workflow')

const belegtProzent = computed(() => {
	const k = daten.value?.kontingent ?? 0
	return k > 0 ? Math.min(100, Math.round(((daten.value?.bytes ?? 0) / k) * 100)) : 0
})

function formFuellen(e: Einstellungen): void {
	form.gruppe = e.gruppe
	form.anker_an = e.anker_an
	form.max_mb = e.max_mb
	form.jahre = { ...e.jahre }
	form.ordner = e.ordner.map(o => ({ ...o, art: o.art ?? 'auto' }))
}

/** Nur gespeicherte Ordner lassen sich einlesen (der Server liest per Index aus den gespeicherten Einstellungen). */
function gespeichert(i: number): boolean {
	const o = daten.value?.einstellungen.ordner[i]
	const f = form.ordner[i]
	return !!o && !!f && o.nutzer === f.nutzer && o.pfad === f.pfad
}

async function laden(): Promise<void> {
	try {
		daten.value = await api<Status>('get', 'verwaltung/dateien')
		formFuellen(daten.value.einstellungen)
	} catch (e) {
		showError(fehlerText(e))
	}
}

async function speichern(): Promise<void> {
	speichert.value = true
	try {
		const einstellungen: Record<string, unknown> = {
			gruppe: form.gruppe.trim(),
			anker_an: form.anker_an,
			max_mb: Number(form.max_mb),
			jahre: Object.fromEntries(ARTEN.map(a => [a, Number(form.jahre[a] ?? 0)])),
			ordner: form.ordner.filter(o => o.nutzer.trim() !== '' || o.pfad.trim() !== '')
				.map(o => ({ nutzer: o.nutzer.trim(), pfad: o.pfad.trim().replace(/^\/+|\/+$/g, ''), art: o.art })),
		}
		await api('put', 'verwaltung/dateien', { einstellungen }, true)
		showSuccess(t('mailarchiv', 'Saved'))
		await laden()
	} catch (e) {
		showError(fehlerText(e))
	} finally {
		speichert.value = false
	}
}

async function verankern(): Promise<void> {
	laeuft.value = true
	try {
		const r = await api<{ ergebnis: string }>('post', 'verwaltung/dateien/verankern')
		if (r.ergebnis === 'ok') {
			showSuccess(t('mailarchiv', 'Anchored.'))
		} else if (r.ergebnis === 'nichts_neu') {
			showSuccess(t('mailarchiv', 'Nothing new to anchor.'))
		} else if (r.ergebnis === 'aus') {
			showError(t('mailarchiv', 'The timestamp anchor is switched off.'))
		} else {
			showError(ankerHinweisText(r.ergebnis))
		}
		await laden()
	} catch (e) {
		showError(fehlerText(e))
	} finally {
		laeuft.value = false
	}
}

async function pruefen(): Promise<void> {
	laeuft.value = true
	try {
		const r = await api<{ ok: boolean, dateien: number, fertig: boolean }>('post', 'verwaltung/dateien/pruefen')
		if (!r.fertig) {
			showSuccess(n('mailarchiv', '%n file checked so far, the rest follows in the background.', '%n files checked so far, the rest follows in the background.', r.dateien))
		} else if (r.ok) {
			showSuccess(n('mailarchiv', '%n file checked, no deviations.', '%n files checked, no deviations.', r.dateien))
		} else {
			showError(t('mailarchiv', 'Deviations found. Details below.'))
		}
		await laden()
	} catch (e) {
		showError(fehlerText(e))
	} finally {
		laeuft.value = false
	}
}

function abgelehntText(grund: string): string {
	const texte: Record<string, () => string> = {
		zu_gross: () => t('mailarchiv', 'The file is larger than allowed.'),
		leer: () => t('mailarchiv', 'Empty files are not archived.'),
		nicht_lesbar: () => t('mailarchiv', 'The file could not be read.'),
		speicher: () => t('mailarchiv', 'The file could not be stored.'),
	}
	return texte[grund] ? texte[grund]() : t('mailarchiv', 'Archiving failed several times.')
}

async function abgelehntLeeren(): Promise<void> {
	laeuft.value = true
	try {
		await api('delete', 'verwaltung/dateien/abgelehnt')
		await laden()
	} catch (e) {
		showError(fehlerText(e))
	} finally {
		laeuft.value = false
	}
}

async function entscheiden(antrag: number, freigeben: boolean): Promise<void> {
	laeuft.value = true
	try {
		await api('post', 'verwaltung/dateien/loeschantrag/' + antrag, { freigeben }, true)
		showSuccess(freigeben ? t('mailarchiv', 'The file was deleted.') : t('mailarchiv', 'The request was rejected.'))
		await laden()
	} catch (e) {
		showError(fehlerText(e))
	} finally {
		laeuft.value = false
	}
}

async function einlesen(i: number): Promise<void> {
	try {
		const r = await api<{ vorgemerkt: number }>('post', 'verwaltung/dateien/ordner/' + i + '/einlesen')
		showSuccess(n('mailarchiv', '%n file queued for archiving.', '%n files queued for archiving.', r.vorgemerkt))
		await laden()
	} catch (e) {
		showError(fehlerText(e))
	}
}

function pruefFehlerText(f: { art: string, id?: number, seq?: number }): string {
	const id = f.id ?? 0
	const texte: Record<string, () => string> = {
		pruefsumme: () => t('mailarchiv', 'File {id}: the content has changed', { id }),
		datei_fehlt: () => t('mailarchiv', 'File {id}: the stored file is missing', { id }),
		ohne_eintrag: () => t('mailarchiv', 'File {id}: no matching log entry', { id }),
		geaendert: () => t('mailarchiv', 'File {id}: data differs from the log', { id }),
		zeile_fehlt: () => t('mailarchiv', 'Log entry #{seq}: the archived file is missing', { seq: -id }),
		anker_fehlt: () => t('mailarchiv', 'Log entry #{seq}: the anchor receipt is missing', { seq: f.seq ?? 0 }),
		anker_passt_nicht: () => t('mailarchiv', 'Anchor #{seq} does not match the log', { seq: f.seq ?? 0 }),
		pruefsumme_offen: () => n('mailarchiv', '%n file still differs from an earlier check', '%n files still differ from an earlier check', id),
		anker_nicht_pruefbar: () => t('mailarchiv', 'Anchor #{seq}: signed with an unknown key. Update the app.', { seq: f.seq ?? 0 }),
		anker_testschluessel: () => t('mailarchiv', 'Anchor #{seq}: signed with a test key, not a genuine timestamp', { seq: f.seq ?? 0 }),
		anker_zeit: () => t('mailarchiv', 'Anchor #{seq}: the time does not match the signed receipt', { seq: f.seq ?? 0 }),
	}
	return texte[f.art] ? texte[f.art]() : t('mailarchiv', 'Anchor #{seq}: the receipt is invalid', { seq: f.seq ?? 0 })
}

onMounted(laden)
</script>

<style scoped>
.dateiarchiv h3 {
	margin-top: 24px;
}

.dateiarchiv__laden {
	display: flex;
	justify-content: center;
	padding: 24px;
}

.dateiarchiv__kacheln {
	display: grid;
	grid-template-columns: repeat(auto-fill, minmax(180px, 1fr));
	gap: 12px;
	margin-bottom: 12px;
}

.dateiarchiv__kachel {
	display: flex;
	flex-direction: column;
	gap: 2px;
	padding: 12px 16px;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
}

.dateiarchiv__kachel strong {
	font-size: 1.4em;
}

.dateiarchiv__kachel span {
	color: var(--color-text-maxcontrast);
}

.dateiarchiv__kachel-name {
	font-size: 0.9em;
}

.dateiarchiv__klein {
	color: var(--color-text-maxcontrast);
	max-width: 760px;
}

.dateiarchiv__zeile {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 8px;
	margin: 8px 0;
}

.dateiarchiv__antraege {
	display: flex;
	flex-direction: column;
	gap: 8px;
	margin: 8px 0 16px;
}

.dateiarchiv__antrag {
	display: flex;
	flex-wrap: wrap;
	justify-content: space-between;
	gap: 12px;
	padding: 12px 16px;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
}

.dateiarchiv__antrag > div:first-child {
	display: flex;
	flex-direction: column;
	gap: 2px;
	min-width: 0;
}

.dateiarchiv__antrag q {
	font-style: italic;
}

.dateiarchiv__knoepfe {
	display: flex;
	align-items: center;
	gap: 8px;
}

.dateiarchiv__runde {
	margin-top: 4px;
	color: var(--color-text-maxcontrast);
}

.dateiarchiv__ungueltig {
	color: var(--color-error-text);
	font-weight: 600;
}

.dateiarchiv__tabelle {
	width: 100%;
	max-width: 900px;
	border-collapse: collapse;
	margin: 8px 0;
}

.dateiarchiv__tabelle th,
.dateiarchiv__tabelle td {
	padding: 4px 8px;
	text-align: start;
	border-bottom: 1px solid var(--color-border);
	vertical-align: middle;
}

.dateiarchiv__tabelle .zahl {
	text-align: end;
}

.dateiarchiv__tabelle input,
.dateiarchiv__tabelle select {
	width: 100%;
	margin: 0;
}

.dateiarchiv__aktionen {
	display: flex;
	gap: 4px;
	justify-content: flex-end;
}

.dateiarchiv__mono {
	font-family: var(--font-face-monospace, monospace);
}

.dateiarchiv__fehler {
	margin: 4px 0 0;
	padding-inline-start: 20px;
	list-style: disc;
}

.dateiarchiv__jahre {
	display: grid;
	grid-template-columns: repeat(auto-fill, minmax(160px, 1fr));
	gap: 8px;
	max-width: 760px;
}

.dateiarchiv__feld {
	display: flex;
	flex-direction: column;
	gap: 2px;
}

.dateiarchiv__feld span {
	color: var(--color-text-maxcontrast);
}

.dateiarchiv__feld input {
	width: 100%;
	margin: 0;
}
</style>
