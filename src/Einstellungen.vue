<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - Verwaltung des Mail-Archivs (Admins und delegierte Archivverwalter). Verwalter sehen nie Mailinhalte, nur Zahlen,
  - Zustände und das Protokoll. Darunter der Plus-Abschnitt aus dem Lizenzpaket (nur für echte Admins).
-->
<template>
	<div class="mailarchiv-einstellungen">
		<NcSettingsSection :name="t('mailarchiv', 'Mail archive')"
			:description="t('mailarchiv', 'Archive mailboxes completely and searchably for the legal retention periods. Every change is logged and shows up in the integrity check.')">
			<div class="verwaltung__reiter"
				role="tablist"
				:aria-label="t('mailarchiv', 'Areas')"
				@keydown="reiterTaste">
				<button v-for="(r, i) in REITER"
					:id="'reiter-' + r.id"
					:key="r.id"
					:ref="el => reiterKnoepfe[i] = el as HTMLButtonElement"
					role="tab"
					type="button"
					class="verwaltung__reiterknopf"
					:class="{ 'verwaltung__reiterknopf--aktiv': aktiv === r.id }"
					:aria-selected="aktiv === r.id ? 'true' : 'false'"
					:aria-controls="'tafel-' + r.id"
					:tabindex="aktiv === r.id ? 0 : -1"
					@click="aktiv = r.id">
					{{ r.name() }}
				</button>
			</div>

			<NcNoteCard v-if="fehler" type="error">
				{{ fehler }}
			</NcNoteCard>
			<div v-if="!stand" class="verwaltung__laden">
				<NcLoadingIcon :size="32" :name="t('mailarchiv', 'Loading')" />
			</div>
			<div v-else
				:id="'tafel-' + aktiv"
				role="tabpanel"
				:aria-labelledby="'reiter-' + aktiv"
				class="verwaltung__tafel">
				<Uebersicht v-if="aktiv === 'uebersicht'"
					:stand="stand"
					:plus="plus"
					@neu="laden" />
				<Postfaecher v-else-if="aktiv === 'postfaecher'"
					:stand="stand"
					:plus="plus"
					@neu="laden" />
				<Aufbewahrung v-else-if="aktiv === 'aufbewahrung'"
					:stand="stand"
					:plus="plus"
					@neu="laden" />
				<Zugaenge v-else-if="aktiv === 'zugaenge'" :plus="plus" />
				<Dateiarchiv v-else-if="aktiv === 'dateiarchiv'" />
				<Integritaet v-else-if="aktiv === 'integritaet'" :stand="stand" @neu="laden" />
				<Allgemein v-else-if="aktiv === 'allgemein'"
					:stand="stand"
					:plus="plus"
					:admin="verwaltung.admin"
					@neu="laden" />
			</div>
		</NcSettingsSection>

		<!-- Plus-Abschnitt aus dem Lizenzpaket (src/lizenz, Kopie – nicht hier ändern). -->
		<PlusSeite />
	</div>
</template>

<script setup lang="ts">
import type { Stand, Verwaltung } from './verwaltung/typen.ts'

import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import { computed, onMounted, ref, watch } from 'vue'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import PlusSeite from './lizenz/PlusSeite.vue'
import { beiPlusWechsel } from './lizenz/plusWechsel.ts'
import Allgemein from './verwaltung/Allgemein.vue'
import Aufbewahrung from './verwaltung/Aufbewahrung.vue'
import Dateiarchiv from './verwaltung/Dateiarchiv.vue'
import Integritaet from './verwaltung/Integritaet.vue'
import Postfaecher from './verwaltung/Postfaecher.vue'
import Uebersicht from './verwaltung/Uebersicht.vue'
import Zugaenge from './verwaltung/Zugaenge.vue'
import { api } from './api.ts'
import { fehlerText } from './texte.ts'

const REITER = [
	{ id: 'uebersicht', name: () => t('mailarchiv', 'Overview') },
	{ id: 'postfaecher', name: () => t('mailarchiv', 'Mailboxes') },
	{ id: 'aufbewahrung', name: () => t('mailarchiv', 'Retention') },
	{ id: 'zugaenge', name: () => t('mailarchiv', 'Auditors and revision') },
	{ id: 'dateiarchiv', name: () => t('mailarchiv', 'File archive') },
	{ id: 'integritaet', name: () => t('mailarchiv', 'Integrity and log') },
	{ id: 'allgemein', name: () => t('mailarchiv', 'Settings') },
] as const

const verwaltung = loadState<Verwaltung>('mailarchiv', 'verwaltung', { admin: false, plus: {}, app_url: '' })
const gewuenscht = new URLSearchParams(window.location.search).get('reiter')
const aktiv = ref<string>(REITER.some(r => r.id === gewuenscht) ? gewuenscht as string : 'uebersicht')
// Reiter in die Adresse schreiben: Neuladen und Lesezeichen bleiben auf dem Bereich
watch(aktiv, (id) => {
	const u = new URL(window.location.href)
	u.searchParams.set('reiter', id)
	window.history.replaceState(window.history.state, '', u)
})
const reiterKnoepfe = ref<HTMLButtonElement[]>([])
const stand = ref<Stand | null>(null)
// Plus-Rechte: zuerst aus dem Seitenzustand, danach aus jeder Übersicht (Teststart, Schlüssel oder Planwechsel ohne Neuladen)
const plus = computed(() => stand.value?.plus ?? verwaltung.plus)
const fehler = ref('')

async function laden(): Promise<void> {
	try {
		stand.value = await api<Stand>('get', 'verwaltung/uebersicht')
		fehler.value = ''
	} catch (e) {
		fehler.value = fehlerText(e)
	}
}

/** Pfeiltasten, Pos1 und Ende wechseln den Reiter (WAI-ARIA Tabs). */
function reiterTaste(e: KeyboardEvent): void {
	const i = REITER.findIndex(r => r.id === aktiv.value)
	let neu = -1
	if (e.key === 'ArrowRight') {
		neu = (i + 1) % REITER.length
	} else if (e.key === 'ArrowLeft') {
		neu = (i - 1 + REITER.length) % REITER.length
	} else if (e.key === 'Home') {
		neu = 0
	} else if (e.key === 'End') {
		neu = REITER.length - 1
	}
	if (neu >= 0) {
		e.preventDefault()
		aktiv.value = REITER[neu].id
		reiterKnoepfe.value[neu]?.focus()
	}
}

// Test gestartet, Schlüssel eingegeben oder Plan gewechselt: Einstellungen und Plus-Rechte neu laden (Prüfbericht W06)
beiPlusWechsel(() => { laden() })

onMounted(() => {
	laden()
	const oauth = new URLSearchParams(window.location.search).get('oauth')
	if (oauth) {
		aktiv.value = 'postfaecher'
	}
})
</script>

<style scoped>
.verwaltung__reiter {
	display: flex;
	flex-wrap: wrap;
	gap: 4px;
	margin-bottom: 16px;
	border-bottom: 1px solid var(--color-border);
}

.verwaltung__reiterknopf {
	margin: 0;
	padding: 8px;
	min-height: var(--default-clickable-area);
	border: none;
	border-bottom: 3px solid transparent;
	border-radius: 0;
	background: none;
	color: var(--color-main-text);
	font-weight: normal;
	cursor: pointer;
}

.verwaltung__reiterknopf:hover {
	background: var(--color-background-hover);
}

.verwaltung__reiterknopf--aktiv {
	border-bottom-color: var(--color-primary-element);
	font-weight: bold;
}

.verwaltung__reiterknopf:focus-visible {
	outline: 2px solid var(--color-main-text);
	outline-offset: -2px;
}

.verwaltung__laden {
	display: flex;
	justify-content: center;
	padding: 24px;
}
</style>
