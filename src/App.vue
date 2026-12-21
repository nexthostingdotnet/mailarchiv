<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - Archiv für Nutzer: zugewiesene Postfächer durchsuchen, Mails lesen, Original und Anhänge laden, exportieren.
  - Revisoren können eine befristete Einsicht beantragen (Freigabe durch eine zweite Person in der Verwaltung).
-->
<template>
	<NcContent app-name="mailarchiv">
		<NcAppNavigation :aria-label="t('mailarchiv', 'Mail archive')">
			<template #list>
				<NcAppNavigationCaption :name="einsichtAktiv ? t('mailarchiv', 'Revision access') : t('mailarchiv', 'Mailboxes')" />
				<NcAppNavigationItem :name="t('mailarchiv', 'All mails')"
					:active="filter.postfach === '' && !einsichtAktiv && ansicht === 'mails'"
					@click="umfangWaehlen(null, '')">
					<template #icon>
						<IconInbox :size="20" />
					</template>
				</NcAppNavigationItem>
				<NcAppNavigationItem v-for="p in start?.postfaecher ?? []"
					:key="p.id"
					:name="p.name"
					:active="filter.postfach === p.id && !einsichtAktiv && ansicht === 'mails'"
					@click="umfangWaehlen(null, p.id)">
					<template #icon>
						<IconMail :size="20" />
					</template>
				</NcAppNavigationItem>

				<template v-if="dateiStart?.zugriff">
					<NcAppNavigationCaption :name="t('mailarchiv', 'File archive')" />
					<NcAppNavigationItem :name="t('mailarchiv', 'Documents')"
						:active="ansicht === 'dateien'"
						@click="dateienZeigen">
						<template #icon>
							<IconFileCabinet :size="20" />
						</template>
						<template v-if="dateiStart.dateien" #counter>
							<NcCounterBubble :count="dateiStart.dateien" />
						</template>
					</NcAppNavigationItem>
				</template>

				<template v-if="(start?.suchen ?? []).length">
					<NcAppNavigationCaption :name="t('mailarchiv', 'Saved searches')" />
					<NcAppNavigationItem v-for="s in start?.suchen ?? []"
						:key="'s' + s.id"
						:name="s.name"
						@click="sucheAnwenden(s.abfrage)">
						<template #icon>
							<IconMagnify :size="20" />
						</template>
						<template #actions>
							<NcActionButton close-after-click @click="sucheLoeschen(s.id)">
								<template #icon>
									<IconDelete :size="20" />
								</template>
								{{ t('mailarchiv', 'Delete') }}
							</NcActionButton>
						</template>
					</NcAppNavigationItem>
				</template>

				<template v-if="start?.revisor || (start?.einsichten ?? []).length">
					<NcAppNavigationCaption :name="t('mailarchiv', 'Revision access')" />
					<NcAppNavigationItem v-for="e in start?.einsichten ?? []"
						:key="'e' + e.id"
						:name="einsichtName(e)"
						:active="einsicht === e.id"
						:disabled="e.zustand !== 'frei'"
						@click="e.zustand === 'frei' && umfangWaehlen(e.id, '')">
						<template #icon>
							<IconShieldSearch :size="20" />
						</template>
						<template v-if="e.zustand === 'frei' || e.zustand === 'beantragt'" #actions>
							<NcActionButton close-after-click @click="einsichtBeenden(e.id)">
								{{ t('mailarchiv', 'End access') }}
							</NcActionButton>
						</template>
					</NcAppNavigationItem>
					<NcAppNavigationItem v-if="start?.revisor"
						:name="t('mailarchiv', 'Request access')"
						@click="einsichtDialog = true">
						<template #icon>
							<IconPlus :size="20" />
						</template>
					</NcAppNavigationItem>
				</template>
			</template>
			<template v-if="start?.verwalter" #footer>
				<div class="archiv__fuss">
					<a :href="verwaltungUrl">{{ t('mailarchiv', 'Administration') }}</a>
				</div>
			</template>
		</NcAppNavigation>

		<DateiArchiv v-if="ansicht === 'dateien' && dateiStart?.zugriff" :start="dateiStart" @neu="dateiStartLaden" />
		<NcAppContent v-else
			:show-details="mail !== null || laedtMail"
			:list-min-width="30"
			:list-max-width="45"
			@update:show-details="zurueckZurListe">
			<template #list>
				<form v-if="durchsuchbar"
					class="archiv__suche"
					role="search"
					@submit.prevent="suchen()">
					<NcTextField v-model="filter.q"
						:label="t('mailarchiv', 'Search')"
						:placeholder="t('mailarchiv', 'Words, “exact phrase”, word*')"
						trailing-button-icon="close"
						:show-trailing-button="!!filter.q"
						@trailing-button-click="filter.q = ''; suchen()" />
					<div class="archiv__suchzeile">
						<NcButton variant="primary" type="submit">
							{{ t('mailarchiv', 'Search') }}
						</NcButton>
						<NcButton :aria-expanded="mehrFilter ? 'true' : 'false'" aria-controls="archiv-filter" @click="mehrFilter = !mehrFilter">
							{{ mehrFilter ? t('mailarchiv', 'Fewer filters') : t('mailarchiv', 'More filters') }}
						</NcButton>
					</div>
					<div v-show="mehrFilter" id="archiv-filter" class="archiv__filter">
						<NcTextField v-model="filter.absender" :label="t('mailarchiv', 'Sender address')" />
						<NcTextField v-model="filter.empfaenger" :label="t('mailarchiv', 'Recipient address')" />
						<label class="archiv__feld">
							<span>{{ t('mailarchiv', 'From date') }}</span>
							<input v-model="filter.von" type="date">
						</label>
						<label class="archiv__feld">
							<span>{{ t('mailarchiv', 'To date') }}</span>
							<input v-model="filter.bis" type="date">
						</label>
						<label class="archiv__feld">
							<span>{{ t('mailarchiv', 'Direction') }}</span>
							<select v-model="filter.richtung">
								<option value="">{{ t('mailarchiv', 'Incoming and outgoing') }}</option>
								<option value="ein">{{ t('mailarchiv', 'Incoming') }}</option>
								<option value="aus">{{ t('mailarchiv', 'Outgoing') }}</option>
							</select>
						</label>
						<label v-if="ordnerListe.length" class="archiv__feld">
							<span>{{ t('mailarchiv', 'Folder') }}</span>
							<select v-model="filter.ordner">
								<option value="">{{ t('mailarchiv', 'All folders') }}</option>
								<option v-for="o in ordnerListe" :key="o.id" :value="o.id">{{ o.name }}</option>
							</select>
						</label>
						<NcCheckboxRadioSwitch v-model="filter.anhang">
							{{ t('mailarchiv', 'Only mails with attachments') }}
						</NcCheckboxRadioSwitch>
						<div class="archiv__suchzeile">
							<NcButton @click="filterLeeren">
								{{ t('mailarchiv', 'Reset filters') }}
							</NcButton>
							<NcButton v-if="start?.plus.anhang_volltext" @click="sucheSpeichern">
								{{ t('mailarchiv', 'Save search') }}
							</NcButton>
						</div>
					</div>
				</form>

				<div v-if="durchsuchbar" class="archiv__stand" aria-live="polite">
					<span v-if="seite">{{ n('mailarchiv', '%n mail', '%n mails', seite.gesamt) }}</span>
					<NcButton v-if="seite && seite.gesamt > 0" variant="tertiary" @click="exportieren(false)">
						<template #icon>
							<IconDownload :size="20" />
						</template>
						{{ t('mailarchiv', 'Export') }}
					</NcButton>
					<NcButton v-if="seite && seite.gesamt > 0 && start?.plus.pruefexport && (start.verwalter || einsichtAktiv)"
						variant="tertiary"
						:title="t('mailarchiv', 'With log, audit report and timestamps')"
						@click="exportieren(true)">
						<template #icon>
							<IconCheckDecagram :size="20" />
						</template>
						{{ t('mailarchiv', 'Audit export') }}
					</NcButton>
				</div>

				<NcNoteCard v-if="fehler" type="error">
					{{ fehler }}
				</NcNoteCard>

				<ul v-if="seite && seite.treffer.length" class="archiv__liste" :aria-label="t('mailarchiv', 'Search results')">
					<NcListItem v-for="m in seite.treffer"
						:key="m.id"
						:name="m.absender_name || m.absender || t('mailarchiv', '(unknown sender)')"
						:active="mail?.id === m.id"
						:details="listenDatum(m.datum)"
						:href="'#/mail/' + m.id"
						compact
						@click.prevent="mailOeffnen(m.id)">
						<template #subname>
							<span class="archiv__betreff">
								<IconPaperclip v-if="m.anhaenge > 0" :size="14" :title="t('mailarchiv', 'Has attachments')" />
								{{ m.betreff || t('mailarchiv', '(no subject)') }}
							</span>
						</template>
					</NcListItem>
				</ul>
				<NcEmptyContent v-else-if="seite && !laedt && !durchsuchbar && start?.verwalter && (start?.postfaecher_gesamt ?? 0) > 0"
					:name="t('mailarchiv', 'Mailbox connected, but not shared with you yet')"
					:description="t('mailarchiv', 'Only people listed under “Who may read it” at the mailbox see its mails in the archive. Add yourself or others there.')">
					<template #icon>
						<IconInbox />
					</template>
					<template #action>
						<NcButton variant="primary" :href="ersterPostfachUrl">
							{{ t('mailarchiv', 'Set up access') }}
						</NcButton>
					</template>
				</NcEmptyContent>
				<NcEmptyContent v-else-if="seite && !laedt && !durchsuchbar && start?.verwalter"
					:name="t('mailarchiv', 'No mailbox connected yet')"
					:description="t('mailarchiv', 'Connect the first mailbox and its mails are archived completely and searchably.')">
					<template #icon>
						<IconInbox />
					</template>
					<template #action>
						<NcButton variant="primary" :href="ersterPostfachUrl">
							{{ t('mailarchiv', 'Connect first mailbox') }}
						</NcButton>
					</template>
				</NcEmptyContent>
				<NcEmptyContent v-else-if="seite && !laedt"
					:name="!durchsuchbar ? t('mailarchiv', 'No mailbox assigned') : t('mailarchiv', 'No mails found')"
					:description="!durchsuchbar ? t('mailarchiv', 'You do not have access to an archived mailbox yet. Ask an administrator or the person in charge of the mail archive to give you access.') : ''">
					<template #icon>
						<IconInbox />
					</template>
				</NcEmptyContent>
				<div v-if="laedt" class="archiv__laden">
					<NcLoadingIcon :size="32" :name="t('mailarchiv', 'Loading')" />
				</div>
				<div v-if="seite && seite.weiter && !laedt" class="archiv__mehr">
					<NcButton wide @click="mehrLaden">
						{{ t('mailarchiv', 'Load more') }}
					</NcButton>
				</div>
			</template>

			<div v-if="laedtMail" class="archiv__laden">
				<NcLoadingIcon :size="32" :name="t('mailarchiv', 'Loading')" />
			</div>
			<MailAnsicht v-else-if="mail" :mail="mail" :anhang-url="anhangUrl">
				<template #aktionen>
					<NcButton :href="originalUrl(mail.id)">
						<template #icon>
							<IconDownload :size="20" />
						</template>
						{{ t('mailarchiv', 'Original (.eml)') }}
					</NcButton>
					<NcButton @click="pruefsumme(mail.id)">
						<template #icon>
							<IconCheckDecagram :size="20" />
						</template>
						{{ t('mailarchiv', 'Verify checksum') }}
					</NcButton>
					<NcButton v-if="start?.plus.fristen && !einsichtAktiv" @click="loeschDialog = true">
						{{ t('mailarchiv', 'Request deletion') }}
					</NcButton>
				</template>
			</MailAnsicht>
			<template v-else>
				<HinweisKarte />
				<NcEmptyContent :name="t('mailarchiv', 'No mail selected')">
					<template #icon>
						<IconMail />
					</template>
				</NcEmptyContent>
			</template>
		</NcAppContent>

		<NcDialog v-if="loeschDialog"
			:name="t('mailarchiv', 'Request early deletion')"
			:buttons="loeschKnoepfe"
			@closing="loeschDialog = false">
			<p>{{ t('mailarchiv', 'Mails under a retention period are normally kept. A second person in the administration decides on the request, for example for a GDPR erasure request.') }}</p>
			<NcTextArea v-model="loeschGrund" :label="t('mailarchiv', 'Reason')" />
		</NcDialog>

		<NcDialog v-if="einsichtDialog"
			:name="t('mailarchiv', 'Request revision access')"
			:buttons="einsichtKnoepfe"
			@closing="einsichtDialog = false">
			<p>{{ t('mailarchiv', 'Access is granted by a second person and ends automatically. Everything you open is logged.') }}</p>
			<NcTextArea v-model="einsichtForm.grund" :label="t('mailarchiv', 'Reason')" />
			<NcTextField v-model="einsichtForm.tage" type="number" :label="t('mailarchiv', 'Days (1–14)')" />
			<p>{{ t('mailarchiv', 'Limit the access to addresses and/or a period (at least one).') }}</p>
			<NcTextField v-model="einsichtForm.adressen" :label="t('mailarchiv', 'Email addresses (comma separated)')" />
			<label class="archiv__feld">
				<span>{{ t('mailarchiv', 'From date') }}</span>
				<input v-model="einsichtForm.von" type="date">
			</label>
			<label class="archiv__feld">
				<span>{{ t('mailarchiv', 'To date') }}</span>
				<input v-model="einsichtForm.bis" type="date">
			</label>
		</NcDialog>
	</NcContent>
</template>

<script setup lang="ts">
import type { Einsicht, Filter, MailVoll, Start, TrefferSeite } from './api.ts'
import type { DateiStart } from './dateien/dateiApi.ts'

import { showError, showSuccess } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue'
import NcActionButton from '@nextcloud/vue/components/NcActionButton'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcAppNavigation from '@nextcloud/vue/components/NcAppNavigation'
import NcAppNavigationCaption from '@nextcloud/vue/components/NcAppNavigationCaption'
import NcAppNavigationItem from '@nextcloud/vue/components/NcAppNavigationItem'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcContent from '@nextcloud/vue/components/NcContent'
import NcCounterBubble from '@nextcloud/vue/components/NcCounterBubble'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcListItem from '@nextcloud/vue/components/NcListItem'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import IconCheckDecagram from 'vue-material-design-icons/CheckDecagram.vue'
import IconDelete from 'vue-material-design-icons/Delete.vue'
import IconDownload from 'vue-material-design-icons/Download.vue'
import IconFileCabinet from 'vue-material-design-icons/FileCabinet.vue'
import IconInbox from 'vue-material-design-icons/Inbox.vue'
import IconMagnify from 'vue-material-design-icons/Magnify.vue'
import IconMail from 'vue-material-design-icons/Email.vue'
import IconPaperclip from 'vue-material-design-icons/Paperclip.vue'
import IconPlus from 'vue-material-design-icons/Plus.vue'
import IconShieldSearch from 'vue-material-design-icons/ShieldSearch.vue'
import MailAnsicht from './components/MailAnsicht.vue'
import DateiArchiv from './dateien/DateiArchiv.vue'
import { api, appUrl, filterAusSuche, filterFuerApi, filterZumSpeichern, formularSenden } from './api.ts'
import { seitenApi } from './dateien/dateiApi.ts'
import { datum, fehlerText, listenDatum } from './texte.ts'
import HinweisKarte from './lizenz/HinweisKarte.vue'

const LEER: Filter = { q: '', postfach: '', ordner: '', richtung: '', von: '', bis: '', anhang: false, absender: '', empfaenger: '' }

const start = ref<Start | null>(null)
const filter = reactive<Filter>({ ...LEER })
const einsicht = ref<number | null>(null)
const seite = ref<TrefferSeite | null>(null)
const mail = ref<MailVoll | null>(null)
const laedt = ref(false)
const laedtMail = ref(false)
const fehler = ref('')
const mehrFilter = ref(false)
const loeschDialog = ref(false)
const loeschGrund = ref('')
const einsichtDialog = ref(false)
const einsichtForm = reactive({ grund: '', tage: '7', adressen: '', von: '', bis: '' })

const ansicht = ref<'mails' | 'dateien'>(/^#\/(dateien|datei\/\d+)$/.test(window.location.hash) ? 'dateien' : 'mails')
const dateiStart = ref<DateiStart | null>(null)

const einsichtAktiv = computed(() => einsicht.value !== null)
const verwaltungUrl = generateUrl('/settings/admin/mailarchiv')
const ersterPostfachUrl = generateUrl('/settings/admin/mailarchiv') + '?reiter=postfaecher'
/** Such- und Filterleiste erst, wenn es etwas zu durchsuchen gibt (Postfach, Revisionszugang, Journal oder eine Suche läuft) */
const durchsuchbar = computed(() => {
	const s = start.value
	return s === null || s.postfaecher.length > 0 || einsichtAktiv.value || s.revisor || s.journal
})
const ordnerListe = computed(() => {
	const p = start.value?.postfaecher.find(x => x.id === filter.postfach)
	return p ? p.ordner : []
})

function parameter(): Record<string, string | number> {
	const p = filterFuerApi(filter)
	if (einsicht.value !== null) {
		p.einsicht = einsicht.value
	}
	return p
}

async function startLaden(): Promise<void> {
	try {
		start.value = await api<Start>('get', 'start')
	} catch (e) {
		fehler.value = fehlerText(e)
	}
}

async function dateiStartLaden(): Promise<void> {
	try {
		dateiStart.value = await seitenApi<DateiStart>('get', '/dateien/start')
	} catch {
		dateiStart.value = { zugriff: false }
	}
}

function dateienZeigen(): void {
	ansicht.value = 'dateien'
	mail.value = null
	history.replaceState(null, '', '#/dateien')
}

async function suchen(offset = 0): Promise<void> {
	laedt.value = true
	fehler.value = ''
	try {
		const r = await api<TrefferSeite>('get', 'mails', { ...parameter(), offset })
		if (offset > 0 && seite.value) {
			seite.value = { treffer: [...seite.value.treffer, ...r.treffer], gesamt: seite.value.gesamt, weiter: r.weiter }
		} else {
			seite.value = r
		}
	} catch (e) {
		fehler.value = fehlerText(e)
	} finally {
		laedt.value = false
	}
}

function mehrLaden(): void {
	suchen(seite.value?.treffer.length ?? 0)
}

function umfangWaehlen(e: number | null, postfach: number | ''): void {
	if (ansicht.value === 'dateien') {
		history.replaceState(null, '', '#')
	}
	ansicht.value = 'mails'
	einsicht.value = e
	filter.postfach = postfach
	filter.ordner = ''
	mail.value = null
	suchen()
}

function filterLeeren(): void {
	Object.assign(filter, { ...LEER, postfach: filter.postfach })
	suchen()
}

function sucheAnwenden(abfrage: Filter): void {
	ansicht.value = 'mails'
	Object.assign(filter, { ...LEER, ...filterAusSuche(abfrage) })
	einsicht.value = null
	suchen()
}

/**
 * @param id Mail
 * @param verlauf false, wenn die Adresse schon stimmt (Zurück-Knopf, Neuladen, eingefügter Link)
 */
async function mailOeffnen(id: number, verlauf = true): Promise<void> {
	const ausListe = mail.value === null
	laedtMail.value = true
	try {
		const p: Record<string, number> = {}
		if (einsicht.value !== null) {
			p.einsicht = einsicht.value
		}
		mail.value = await api<MailVoll>('get', 'mails/' + id, p)
		if (verlauf) {
			// Aus der Liste ein neuer Verlaufseintrag: „Zurück“ führt zur Liste (am Handy der übliche Weg), nicht aus der App
			history[ausListe ? 'pushState' : 'replaceState'](null, '', '#/mail/' + id)
		}
	} catch (e) {
		showError(fehlerText(e))
		mail.value = null
	} finally {
		laedtMail.value = false
	}
}

function zurueckZurListe(zeigen: unknown): void {
	if (!zeigen) {
		mail.value = null
		history.replaceState(null, '', '#')
	}
}

/** Zurück-Knopf oder geänderte Adresse: Mail, Liste oder Dateien passend dazu zeigen */
function ausAdresse(): void {
	const m = /^#\/mail\/(\d+)$/.exec(window.location.hash)
	if (m) {
		ansicht.value = 'mails'
		if (mail.value?.id !== Number(m[1])) {
			mailOeffnen(Number(m[1]), false)
		}
	} else if (/^#\/(dateien|datei\/\d+)$/.test(window.location.hash)) {
		ansicht.value = 'dateien'
		mail.value = null
	} else {
		ansicht.value = 'mails'
		mail.value = null
	}
}

function originalUrl(id: number): string {
	return appUrl('/mail/' + id + '/original', { einsicht: einsicht.value })
}

function anhangUrl(nr: number): string {
	return appUrl('/mail/' + (mail.value?.id ?? 0) + '/anhang/' + nr, { einsicht: einsicht.value })
}

async function pruefsumme(id: number): Promise<void> {
	try {
		const p: Record<string, number> = {}
		if (einsicht.value !== null) {
			p.einsicht = einsicht.value
		}
		const r = await api<{ ok: boolean }>('post', 'mails/' + id + '/pruefsumme', p)
		if (r.ok) {
			showSuccess(t('mailarchiv', 'The checksum matches. The mail is unchanged since archiving.'))
		} else {
			showError(t('mailarchiv', 'The checksum does not match! The administration has been informed.'))
		}
	} catch (e) {
		showError(fehlerText(e))
	}
}

function exportieren(pruefung: boolean): void {
	const felder: Record<string, string> = { filter: JSON.stringify(filterFuerApi(filter)), pruefung: pruefung ? '1' : '0' }
	if (einsicht.value !== null) {
		felder.einsicht = String(einsicht.value)
	}
	formularSenden('/export', felder)
}

async function sucheSpeichern(): Promise<void> {
	const name = window.prompt(t('mailarchiv', 'Name of the search'))
	if (!name) {
		return
	}
	try {
		await api('post', 'suchen', { name, abfrage: filterZumSpeichern(filter) })
		await startLaden()
	} catch (e) {
		showError(fehlerText(e))
	}
}

async function sucheLoeschen(id: number): Promise<void> {
	try {
		await api('delete', 'suchen/' + id)
		await startLaden()
	} catch (e) {
		showError(fehlerText(e))
	}
}

const loeschKnoepfe = computed(() => [
	{ label: t('mailarchiv', 'Cancel'), callback: (): undefined => undefined },
	{
		label: t('mailarchiv', 'Send request'),
		variant: 'primary' as const,
		disabled: loeschGrund.value.trim() === '',
		callback: async () => {
			try {
				await api('post', 'mails/' + mail.value?.id + '/loeschantrag', { grund: loeschGrund.value })
				showSuccess(t('mailarchiv', 'The request was sent to the administration.'))
				loeschGrund.value = ''
			} catch (e) {
				showError(fehlerText(e))
			}
		},
	},
])

function einsichtName(e: Einsicht): string {
	const z: Record<string, string> = {
		beantragt: t('mailarchiv', 'requested'),
		frei: t('mailarchiv', 'until {datum}', { datum: datum(e.gueltig_bis) }),
		abgelehnt: t('mailarchiv', 'rejected'),
		beendet: t('mailarchiv', 'ended'),
		abgelaufen: t('mailarchiv', 'expired'),
	}
	return '#' + e.id + ' – ' + (z[e.zustand] ?? e.zustand)
}

const einsichtKnoepfe = computed(() => [
	{ label: t('mailarchiv', 'Cancel'), callback: (): undefined => undefined },
	{
		label: t('mailarchiv', 'Request'),
		variant: 'primary' as const,
		disabled: einsichtForm.grund.trim() === '',
		callback: async () => {
			try {
				const f: Record<string, unknown> = { ...filterFuerApi({ von: einsichtForm.von, bis: einsichtForm.bis }) }
				const adressen = einsichtForm.adressen.split(',').map(a => a.trim()).filter(a => a !== '')
				if (adressen.length) {
					f.adressen = adressen
				}
				await api('post', 'einsicht', { grund: einsichtForm.grund, tage: Number(einsichtForm.tage) || 7, filter: f })
				showSuccess(t('mailarchiv', 'Access requested. A second person has to approve it.'))
				einsichtForm.grund = ''
				await startLaden()
			} catch (e) {
				showError(fehlerText(e))
			}
		},
	},
])

async function einsichtBeenden(id: number): Promise<void> {
	try {
		await api('post', 'einsicht/' + id + '/beenden')
		if (einsicht.value === id) {
			umfangWaehlen(null, '')
		}
		await startLaden()
	} catch (e) {
		showError(fehlerText(e))
	}
}

onMounted(async () => {
	await Promise.all([startLaden(), dateiStartLaden()])
	// Nur Zugriff aufs Dateiarchiv (kein Postfach, keine Revision): gleich die Dateien zeigen. Verwalter ohne Postfach und
	// ohne Dateien landen dagegen bei der Aufforderung, das erste Postfach anzubinden (Prüfbericht 20.12., W09).
	if (dateiStart.value?.zugriff && start.value && start.value.postfaecher.length === 0 && !start.value.revisor && !start.value.journal
		&& (!start.value.verwalter || (dateiStart.value.dateien ?? 0) > 0)) {
		ansicht.value = 'dateien'
	}
	if (ansicht.value === 'dateien' && dateiStart.value?.zugriff) {
		return
	}
	ansicht.value = 'mails'
	await suchen()
	const m = /^#\/mail\/(\d+)$/.exec(window.location.hash)
	if (m) {
		mailOeffnen(Number(m[1]), false)
	}
})
onMounted(() => window.addEventListener('popstate', ausAdresse))
onBeforeUnmount(() => window.removeEventListener('popstate', ausAdresse))
</script>

<style scoped>
.archiv__suche {
	display: flex;
	flex-direction: column;
	gap: 8px;
	padding: 8px 8px 8px 56px;
}

.archiv__suchzeile {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
}

.archiv__filter {
	display: flex;
	flex-direction: column;
	gap: 8px;
}

.archiv__feld {
	display: flex;
	flex-direction: column;
	gap: 2px;
}

.archiv__feld span {
	color: var(--color-text-maxcontrast);
}

.archiv__feld input,
.archiv__feld select {
	width: 100%;
	margin: 0;
}

.archiv__stand {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	justify-content: space-between;
	min-height: 44px;
	padding: 0 8px 0 16px;
	color: var(--color-text-maxcontrast);
}

/* Knöpfe umbrechen statt kürzen */
.archiv__stand > :deep(button) {
	flex-shrink: 0;
}

.archiv__liste {
	padding: 0 4px;
}

.archiv__betreff {
	display: inline-flex;
	align-items: center;
	gap: 4px;
}

.archiv__laden,
.archiv__mehr {
	display: flex;
	justify-content: center;
	padding: 16px;
}

.archiv__fuss {
	padding: 8px 16px;
}

.archiv__fuss a {
	text-decoration: underline;
}
</style>
