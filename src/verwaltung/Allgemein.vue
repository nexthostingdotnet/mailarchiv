<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - Allgemeine Einstellungen und Dokumentvorlagen (Verfahrensdokumentation, Löschkonzept, Prüferzugang; Plus).
-->
<template>
	<div class="allgemein">
		<form class="allgemein__formular" @submit.prevent="speichern">
			<label class="allgemein__feld">
				<span>{{ t('mailarchiv', 'Daily limit of new mails per mailbox') }}</span>
				<select v-model.number="f.tagesgrenze">
					<option v-for="g in stand.tagesgrenzen" :key="g" :value="g">{{ zahl(g) }}</option>
				</select>
			</label>
			<NcTextField v-model="f.max_groesse_mb" type="number" :label="t('mailarchiv', 'Largest mail to archive (MB)')" />
			<NcTextField v-model="f.revisor_gruppe" :disabled="!admin" :label="t('mailarchiv', 'Revision group (may request access)')" />
			<NcTextField v-model="f.siegel_empfaenger" :disabled="!admin" :label="t('mailarchiv', 'Send the daily seal to (email addresses, comma separated)')" />
			<NcTextField v-model="f.pruef_gb_tag" type="number" :label="t('mailarchiv', 'Integrity check: GB per day')" />
			<p v-if="!admin" class="allgemein__klein">
				{{ t('mailarchiv', 'Revision group, seal recipients, automatic deletion and local servers can only be changed by administrators.') }}
			</p>
			<NcCheckboxRadioSwitch v-model="f.auto_loeschen" :disabled="!admin" type="switch">
				{{ t('mailarchiv', 'Delete mails automatically when their retention period has ended') }}
			</NcCheckboxRadioSwitch>
			<NcCheckboxRadioSwitch v-model="f.anker_an" type="switch" :disabled="!plus.anker && !f.anker_an">
				{{ t('mailarchiv', 'Anchor the daily seal with a signed timestamp (Plus; sends only the hash to lizenz.nexthosting.net)') }}
			</NcCheckboxRadioSwitch>
			<NcCheckboxRadioSwitch v-model="f.lokale_server" type="switch" :disabled="!admin">
				{{ t('mailarchiv', 'Allow mail servers in local and private networks (only administrators)') }}
			</NcCheckboxRadioSwitch>
			<p class="allgemein__klein">
				{{ t('mailarchiv', 'Off by default. Only switch it on if your mail server runs in your own network, because it lets the archive connect to internal addresses.') }}
			</p>
			<div>
				<NcButton variant="primary" type="submit">
					{{ t('mailarchiv', 'Save settings') }}
				</NcButton>
			</div>
		</form>

		<h3>{{ t('mailarchiv', 'Document templates') }}</h3>
		<p class="allgemein__klein">
			{{ t('mailarchiv', 'Templates in German, filled with your settings. They are examples, not legal advice.') }}
		</p>
		<div class="allgemein__zeile">
			<NcButton :disabled="!plus.vorlagen" @click="vorlage('verfahrensdoku')">
				{{ t('mailarchiv', 'Process documentation') }}
			</NcButton>
			<NcButton :disabled="!plus.vorlagen" @click="vorlage('loeschkonzept')">
				{{ t('mailarchiv', 'Deletion concept') }}
			</NcButton>
			<NcButton :disabled="!plus.vorlagen" @click="vorlage('prueferzugang')">
				{{ t('mailarchiv', 'Auditor access sheet') }}
			</NcButton>
			<PlusHinweis v-if="!plus.vorlagen" funktion="vorlagen" />
		</div>
	</div>
</template>

<script setup lang="ts">
import type { PlusSchalter, Stand } from './typen.ts'

import { showError, showSuccess } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { reactive } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import PlusHinweis from './PlusHinweis.vue'
import { api, formularSenden } from '../api.ts'
import { fehlerText, zahl } from '../texte.ts'

const props = defineProps<{
	stand: Stand
	plus: PlusSchalter
	admin: boolean
}>()

const emit = defineEmits<{ neu: [] }>()

const e = props.stand.einstellungen
const f = reactive({
	tagesgrenze: e.tagesgrenze,
	max_groesse_mb: String(e.max_groesse_mb),
	revisor_gruppe: e.revisor_gruppe,
	siegel_empfaenger: e.siegel_empfaenger,
	pruef_gb_tag: String(e.pruef_gb_tag),
	auto_loeschen: e.auto_loeschen,
	anker_an: e.anker_an,
	lokale_server: e.lokale_server,
})

async function speichern(): Promise<void> {
	try {
		await api('put', 'verwaltung/einstellungen', {
			einstellungen: {
				tagesgrenze: f.tagesgrenze,
				max_groesse_mb: Number(f.max_groesse_mb),
				revisor_gruppe: f.revisor_gruppe.trim(),
				siegel_empfaenger: f.siegel_empfaenger,
				pruef_gb_tag: Number(f.pruef_gb_tag),
				auto_loeschen: f.auto_loeschen,
				anker_an: f.anker_an,
				lokale_server: f.lokale_server,
			},
		})
		showSuccess(t('mailarchiv', 'Settings saved.'))
		emit('neu')
	} catch (err) {
		showError(fehlerText(err))
	}
}

function vorlage(art: string): void {
	formularSenden('/verwaltung/vorlage', { art })
}
</script>

<style scoped>
.allgemein h3 {
	margin-top: 24px;
}

.allgemein__formular {
	display: flex;
	flex-direction: column;
	gap: 10px;
	max-width: 600px;
}

.allgemein__feld {
	display: flex;
	flex-direction: column;
	gap: 2px;
}

.allgemein__feld span,
.allgemein__klein {
	color: var(--color-text-maxcontrast);
}

.allgemein__zeile {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 8px;
}
</style>
