<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - Dateiarchiv im Archiv der Nutzer: Belege, Verträge und E-Rechnungen suchen, ansehen, prüfen, exportieren und
  - (mit dem Zusatzbaustein) hochladen. Wer es sieht, entscheidet der Server (Verwalter und eingestellte Gruppe).
-->
<template>
	<NcAppContent :show-details="datei !== null || laedtDatei"
		:list-min-width="34"
		:list-max-width="48"
		@update:show-details="zurueckZurListe">
		<template #list>
			<section v-if="start.plus"
				class="dateien__ablage"
				:class="{ 'dateien__ablage--ziehen': ziehen }"
				:aria-label="t('mailarchiv', 'Archive files')"
				@dragenter.prevent="ziehen = true"
				@dragover.prevent="ziehen = true"
				@dragleave.prevent="ziehen = false"
				@drop.prevent="fallenGelassen">
				<IconTrayArrowUp :size="28" class="dateien__ablage-symbol" />
				<p class="dateien__ablage-text">
					{{ t('mailarchiv', 'Drop receipts, contracts or e-invoices here') }}
				</p>
				<div class="dateien__ablage-zeile">
					<label class="dateien__feld dateien__feld--eng">
						<span class="hidden-visually">{{ t('mailarchiv', 'Type') }}</span>
						<select v-model="ablageArt" :aria-label="t('mailarchiv', 'Type of the new files')">
							<option value="auto">{{ artName('auto') }}</option>
							<option v-for="a in ARTEN" :key="a" :value="a">{{ artName(a) }}</option>
						</select>
					</label>
					<NcButton :disabled="laedtHoch" @click="waehler?.click()">
						<template #icon>
							<NcLoadingIcon v-if="laedtHoch" :size="20" />
							<IconCloudUpload v-else :size="20" />
						</template>
						{{ t('mailarchiv', 'Choose files') }}
					</NcButton>
					<input ref="waehler"
						type="file"
						multiple
						class="hidden-visually"
						tabindex="-1"
						aria-hidden="true"
						@change="gewaehlt">
				</div>
				<div v-if="start.kontingent" class="dateien__kontingent">
					<NcProgressBar :value="belegtProzent" :error="belegtProzent >= 95" size="small" />
					<span>{{ t('mailarchiv', '{belegt} of {gesamt} used', { belegt: groesseDezimal(start.bytes ?? 0), gesamt: groesseDezimal(start.kontingent) }) }}</span>
				</div>
			</section>
			<NcNoteCard v-else type="info" class="dateien__hinweis">
				{{ t('mailarchiv', 'Archiving new files needs the file archive add-on. Everything already archived stays readable and exportable.') }}
			</NcNoteCard>

			<form v-if="durchsuchbar"
				class="dateien__suche"
				role="search"
				@submit.prevent="suchen()">
				<NcTextField v-model="filter.q"
					:label="t('mailarchiv', 'Search files')"
					:placeholder="t('mailarchiv', 'Name, invoice number, words in the text')"
					trailing-button-icon="close"
					:show-trailing-button="!!filter.q"
					@trailing-button-click="filter.q = ''; suchen()" />
				<div class="dateien__filter">
					<label class="dateien__feld">
						<span>{{ t('mailarchiv', 'Type') }}</span>
						<select v-model="filter.art" @change="suchen()">
							<option value="">{{ t('mailarchiv', 'All types') }}</option>
							<option v-for="a in ARTEN" :key="a" :value="a">{{ artName(a) }}</option>
						</select>
					</label>
					<label class="dateien__feld">
						<span>{{ t('mailarchiv', 'Source') }}</span>
						<select v-model="filter.quelle" @change="suchen()">
							<option value="">{{ t('mailarchiv', 'All sources') }}</option>
							<option v-for="q in QUELLEN" :key="q" :value="q">{{ quelleName(q) }}</option>
						</select>
					</label>
					<label class="dateien__feld">
						<span>{{ t('mailarchiv', 'Archived from') }}</span>
						<input v-model="filter.von" type="date" @change="suchen()">
					</label>
					<label class="dateien__feld">
						<span>{{ t('mailarchiv', 'Archived until') }}</span>
						<input v-model="filter.bis" type="date" @change="suchen()">
					</label>
				</div>
			</form>

			<div v-if="durchsuchbar" class="dateien__stand" aria-live="polite">
				<span v-if="seite">{{ n('mailarchiv', '%n file', '%n files', seite.gesamt) }}</span>
				<NcButton v-if="seite && seite.gesamt > 0" variant="tertiary" @click="exportieren">
					<template #icon>
						<IconDownload :size="20" />
					</template>
					{{ t('mailarchiv', 'Export') }}
				</NcButton>
			</div>

			<NcNoteCard v-if="fehler" type="error">
				{{ fehler }}
			</NcNoteCard>

			<ul v-if="seite && seite.treffer.length" class="dateien__liste" :aria-label="t('mailarchiv', 'Archived files')">
				<NcListItem v-for="d in seite.treffer"
					:key="d.id"
					:name="d.name"
					:active="datei?.id === d.id"
					:details="listenDatum(d.archiviert_am)"
					:href="'#/datei/' + d.id"
					compact
					@click.prevent="oeffnen(d.id)">
					<template #icon>
						<span class="dateien__art" :class="'dateien__art--' + d.art" aria-hidden="true">
							<IconFileXml v-if="d.art === 'erechnung'" :size="18" />
							<IconFileSign v-else-if="d.art === 'vertrag'" :size="18" />
							<IconReceipt v-else-if="d.art === 'beleg'" :size="18" />
							<IconFileDocument v-else :size="18" />
						</span>
					</template>
					<template #subname>
						{{ artName(d.art) }} · {{ groesse(d.groesse) }}
					</template>
				</NcListItem>
			</ul>
			<NcEmptyContent v-else-if="seite && !laedt"
				:name="gefiltert ? t('mailarchiv', 'No files found') : t('mailarchiv', 'No files archived yet')"
				:description="gefiltert ? '' : leerText">
				<template #icon>
					<IconFileCabinet />
				</template>
			</NcEmptyContent>
			<div v-if="laedt" class="dateien__laden">
				<NcLoadingIcon :size="32" :name="t('mailarchiv', 'Loading')" />
			</div>
			<div v-if="seite && seite.weiter && !laedt" class="dateien__mehr">
				<NcButton wide @click="suchen(seite.treffer.length)">
					{{ t('mailarchiv', 'Load more') }}
				</NcButton>
			</div>
		</template>

		<div v-if="laedtDatei" class="dateien__laden">
			<NcLoadingIcon :size="32" :name="t('mailarchiv', 'Loading')" />
		</div>
		<DateiDetails v-else-if="datei"
			:datei="datei"
			:download-url="appUrl('/dateien/' + datei.id + '/original')"
			:prueft="prueft"
			pruefbar
			loeschbar
			@pruefen="pruefsumme"
			@loeschen="loeschDialog = true" />
		<NcEmptyContent v-else
			:name="t('mailarchiv', 'No file selected')"
			:description="start.dateien ? t('mailarchiv', '{n} files archived, {groesse} in total.', { n: zahl(start.dateien), groesse: groesseDezimal(start.bytes ?? 0) }) : ''">
			<template #icon>
				<IconFileCabinet />
			</template>
		</NcEmptyContent>
		<NcDialog v-if="loeschDialog && datei"
			:name="t('mailarchiv', 'Request deletion of this file')"
			:buttons="loeschKnoepfe"
			@closing="loeschDialog = false">
			<p>{{ t('mailarchiv', 'Archived files are normally kept until the end of their retention period. A second person in the archive administration decides on the request, for example when a file was archived by mistake or for a GDPR erasure request. Nothing is deleted while a legal hold is active.') }}</p>
			<NcNoteCard v-if="!datei.frist_bis || datei.frist_bis * 1000 > Date.now()" type="warning">
				{{ t('mailarchiv', 'The retention period of this file has not ended yet.') }}
			</NcNoteCard>
			<NcTextArea v-model="loeschGrund" :label="t('mailarchiv', 'Reason (at least 10 characters)')" :maxlength="500" />
		</NcDialog>
	</NcAppContent>
</template>

<script setup lang="ts">
import type { Art, DateiSeite, DateiStart, DateiVoll, HochladeErgebnis } from './dateiApi.ts'

import { showError, showSuccess, showWarning } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import { computed, onMounted, reactive, ref } from 'vue'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcListItem from '@nextcloud/vue/components/NcListItem'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcProgressBar from '@nextcloud/vue/components/NcProgressBar'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import IconCloudUpload from 'vue-material-design-icons/CloudUploadOutline.vue'
import IconDownload from 'vue-material-design-icons/Download.vue'
import IconFileCabinet from 'vue-material-design-icons/FileCabinet.vue'
import IconFileDocument from 'vue-material-design-icons/FileDocumentOutline.vue'
import IconFileSign from 'vue-material-design-icons/FileSign.vue'
import IconFileXml from 'vue-material-design-icons/FileXmlBox.vue'
import IconReceipt from 'vue-material-design-icons/ReceiptTextOutline.vue'
import IconTrayArrowUp from 'vue-material-design-icons/TrayArrowUp.vue'
import DateiDetails from './DateiDetails.vue'
import { appUrl, formularSenden } from '../api.ts'
import { fehlerText, groesse, groesseDezimal, listenDatum, zahl } from '../texte.ts'
import { ablageFehlerText, ARTEN, artName, dateiFilterFuerApi, LEERER_FILTER, quelleName, seitenApi } from './dateiApi.ts'

const props = defineProps<{ start: DateiStart }>()
const emit = defineEmits<{ neu: [] }>()

const QUELLEN = ['hochladen', 'ordner', 'regel', 'occ']

const filter = reactive({ ...LEERER_FILTER })
const seite = ref<DateiSeite | null>(null)
const datei = ref<DateiVoll | null>(null)
const laedt = ref(false)
const laedtDatei = ref(false)
const laedtHoch = ref(false)
const prueft = ref(false)
const loeschDialog = ref(false)
const loeschGrund = ref('')
const fehler = ref('')
const ziehen = ref(false)
const ablageArt = ref<Art | 'auto'>('auto')
const waehler = ref<HTMLInputElement | null>(null)

const gefiltert = computed(() => Object.keys(dateiFilterFuerApi(filter)).length > 0)
/** Such- und Filterleiste erst, wenn es etwas zu durchsuchen gibt */
const durchsuchbar = computed(() => gefiltert.value || (props.start.dateien ?? 0) > 0 || (seite.value?.gesamt ?? 0) > 0)
/** Zum Hochladen auffordern nur, wenn der Upload auch freigeschaltet ist */
const leerText = computed(() => (props.start.plus
	? t('mailarchiv', 'Upload files here, or let an administrator set up input folders or a Flow rule.')
	: t('mailarchiv', 'Files appear here once an administrator has set up the file archive add-on.')))
const belegtProzent = computed(() => {
	const k = props.start.kontingent ?? 0
	return k > 0 ? Math.min(100, Math.round(((props.start.bytes ?? 0) / k) * 100)) : 0
})

async function suchen(offset = 0): Promise<void> {
	laedt.value = true
	fehler.value = ''
	try {
		const r = await seitenApi<DateiSeite>('get', '/dateien/liste', { ...dateiFilterFuerApi(filter), offset })
		seite.value = offset > 0 && seite.value ? { treffer: [...seite.value.treffer, ...r.treffer], gesamt: seite.value.gesamt, weiter: r.weiter } : r
	} catch (e) {
		fehler.value = fehlerText(e)
	} finally {
		laedt.value = false
	}
}

async function oeffnen(id: number): Promise<void> {
	laedtDatei.value = true
	try {
		datei.value = await seitenApi<DateiVoll>('get', '/dateien/' + id)
		history.replaceState(null, '', '#/datei/' + id)
	} catch (e) {
		showError(fehlerText(e))
		datei.value = null
	} finally {
		laedtDatei.value = false
	}
}

function zurueckZurListe(zeigen: unknown): void {
	if (!zeigen) {
		datei.value = null
		history.replaceState(null, '', '#/dateien')
	}
}

const loeschKnoepfe = computed(() => [
	{ label: t('mailarchiv', 'Cancel'), callback: (): undefined => undefined },
	{
		label: t('mailarchiv', 'Send request'),
		variant: 'primary' as const,
		disabled: loeschGrund.value.trim().length < 10,
		callback: async () => {
			try {
				await seitenApi('post', '/dateien/' + datei.value?.id + '/loeschantrag', { grund: loeschGrund.value.trim() })
				showSuccess(t('mailarchiv', 'The request was sent to the administration.'))
				loeschGrund.value = ''
			} catch (e) {
				showError(fehlerText(e))
			}
		},
	},
])

async function pruefsumme(): Promise<void> {
	if (!datei.value) {
		return
	}
	prueft.value = true
	try {
		const r = await seitenApi<{ ok: boolean }>('post', '/dateien/' + datei.value.id + '/pruefsumme')
		if (r.ok) {
			showSuccess(t('mailarchiv', 'The checksum matches. The file is unchanged since archiving.'))
		} else {
			showError(t('mailarchiv', 'The checksum does not match! The administration has been informed.'))
		}
	} catch (e) {
		showError(fehlerText(e))
	} finally {
		prueft.value = false
	}
}

async function hochladen(dateien: File[]): Promise<void> {
	if (!dateien.length || laedtHoch.value) {
		return
	}
	laedtHoch.value = true
	let neu = 0
	let doppelt = 0
	const fehlerListe: string[] = []
	try {
		// in Paketen zu 10 Dateien (Grenze des Servers: 50 je Anfrage, dazu die Größe der Anfrage)
		for (let i = 0; i < dateien.length; i += 10) {
			const fd = new FormData()
			for (const d of dateien.slice(i, i + 10)) {
				fd.append('datei[]', d, d.name)
			}
			fd.append('art', ablageArt.value)
			const r = await seitenApi<{ ergebnisse: HochladeErgebnis[] }>('post', '/dateien/hochladen', fd)
			for (const e of r.ergebnisse) {
				if (e.fehler) {
					fehlerListe.push(e.name + ': ' + ablageFehlerText(e.fehler))
				} else if (e.neu) {
					neu++
				} else {
					doppelt++
				}
			}
			if (r.ergebnisse.some(e => e.fehler === 'kontingent')) {
				break
			}
		}
	} catch (e) {
		fehlerListe.push(fehlerText(e))
	} finally {
		laedtHoch.value = false
	}
	if (neu > 0) {
		showSuccess(n('mailarchiv', '%n file archived', '%n files archived', neu))
	}
	if (doppelt > 0) {
		showWarning(n('mailarchiv', '%n file was already in the archive', '%n files were already in the archive', doppelt))
	}
	for (const f of fehlerListe.slice(0, 5)) {
		showError(f)
	}
	emit('neu')
	await suchen()
}

function gewaehlt(e: Event): void {
	const input = e.target as HTMLInputElement
	hochladen(Array.from(input.files ?? []))
	input.value = ''
}

function fallenGelassen(e: DragEvent): void {
	ziehen.value = false
	hochladen(Array.from(e.dataTransfer?.files ?? []))
}

function exportieren(): void {
	formularSenden('/dateien/export', { filter: JSON.stringify(dateiFilterFuerApi(filter)) })
}

onMounted(async () => {
	await suchen()
	const m = /^#\/datei\/(\d+)$/.exec(window.location.hash)
	if (m) {
		oeffnen(Number(m[1]))
	}
})
</script>

<style scoped>
.dateien__ablage {
	display: flex;
	flex-direction: column;
	align-items: center;
	gap: 8px;
	margin: 8px 8px 0 56px;
	padding: 16px 12px;
	border: 2px dashed var(--color-border-dark);
	border-radius: var(--border-radius-large);
	text-align: center;
	transition: background-color 0.15s, border-color 0.15s;
}

.dateien__ablage--ziehen {
	border-color: var(--color-primary-element);
	background: var(--color-primary-element-light);
}

.dateien__ablage-symbol {
	color: var(--color-primary-element);
}

.dateien__ablage-text {
	margin: 0;
	color: var(--color-text-maxcontrast);
}

.dateien__ablage-zeile {
	display: flex;
	flex-wrap: wrap;
	justify-content: center;
	gap: 8px;
}

.dateien__kontingent {
	display: flex;
	flex-direction: column;
	gap: 4px;
	width: 100%;
	font-size: 0.9em;
	color: var(--color-text-maxcontrast);
}

.dateien__hinweis {
	margin: 8px 8px 0 56px !important;
}

.dateien__suche {
	display: flex;
	flex-direction: column;
	gap: 8px;
	padding: 8px 8px 8px 56px;
}

.dateien__filter {
	display: grid;
	grid-template-columns: repeat(2, minmax(0, 1fr));
	gap: 8px;
}

.dateien__feld {
	display: flex;
	flex-direction: column;
	gap: 2px;
}

.dateien__feld span {
	color: var(--color-text-maxcontrast);
	font-size: 0.9em;
}

.dateien__feld input,
.dateien__feld select {
	width: 100%;
	margin: 0;
}

.dateien__feld--eng select {
	min-height: var(--default-clickable-area);
}

.dateien__stand {
	display: flex;
	align-items: center;
	justify-content: space-between;
	min-height: 44px;
	padding: 0 8px 0 16px;
	color: var(--color-text-maxcontrast);
}

.dateien__liste {
	padding: 0 4px;
}

.dateien__art {
	display: flex;
	align-items: center;
	justify-content: center;
	width: 32px;
	height: 32px;
	border-radius: var(--border-radius-element, 8px);
	background: var(--color-background-dark);
	color: var(--color-text-maxcontrast);
}

.dateien__art--erechnung,
.dateien__art--beleg {
	background: var(--color-primary-element-light);
	color: var(--color-primary-element-light-text);
}

.dateien__laden,
.dateien__mehr {
	display: flex;
	justify-content: center;
	padding: 16px;
}
</style>
