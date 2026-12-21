<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - RFC-3161-Zeitstempel der Tagessiegel (Plus „zeitstempel“): an/aus, eingebaute Stelle oder eine eigene mit Wurzel.
-->
<template>
	<div class="zeitstempel">
		<h3>{{ t('mailarchiv', 'Timestamps (RFC 3161)') }}</h3>
		<p class="zeitstempel__klein">
			{{ t('mailarchiv', 'With Plus, every daily seal also gets an RFC 3161 timestamp. Only the hash of the seal is sent, never any content. The app checks every answer against the root certificate of the timestamp authority before it stores it.') }}
		</p>
		<p class="zeitstempel__klein">
			{{ t('mailarchiv', '{stelle} issues electronic timestamps, not qualified timestamps under eIDAS. If you need qualified timestamps, enter a timestamp authority of your choice below.', { stelle: info.standard }) }}
		</p>
		<PlusHinweis v-if="!info.plus" funktion="zeitstempel" />

		<NcCheckboxRadioSwitch v-model="f.an" type="switch" :disabled="!info.plus && !f.an">
			{{ t('mailarchiv', 'Add a timestamp to every daily seal') }}
		</NcCheckboxRadioSwitch>

		<fieldset class="zeitstempel__stelle" :disabled="!f.an || !info.plus">
			<legend>{{ t('mailarchiv', 'Timestamp authority') }}</legend>
			<NcCheckboxRadioSwitch v-model="art"
				value="standard"
				name="zeitstempel_stelle"
				type="radio">
				{{ t('mailarchiv', '{stelle} (default)', { stelle: info.standard }) }}
			</NcCheckboxRadioSwitch>
			<NcCheckboxRadioSwitch v-model="art"
				value="eigen"
				name="zeitstempel_stelle"
				type="radio">
				{{ t('mailarchiv', 'Own timestamp authority') }}
			</NcCheckboxRadioSwitch>
			<template v-if="art === 'eigen'">
				<NcTextField v-model="f.url" :label="t('mailarchiv', 'Address (URL) of the timestamp authority')" placeholder="https://" />
				<p v-if="info.wurzel_name" class="zeitstempel__klein">
					{{ t('mailarchiv', 'Root certificate in use: {name}', { name: info.wurzel_name }) }}
				</p>
				<NcTextArea v-model="f.wurzel"
					:label="info.wurzel_name ? t('mailarchiv', 'Replace root certificate (PEM, optional)') : t('mailarchiv', 'Root certificate of the timestamp authority (PEM)')"
					resize="vertical"
					rows="4"
					placeholder="-----BEGIN CERTIFICATE-----" />
				<label class="zeitstempel__datei">
					{{ t('mailarchiv', 'Or load it from a file') }}
					<input type="file" accept=".pem,.crt,.cer,.der,text/plain" @change="dateiLesen">
				</label>
			</template>
		</fieldset>
		<NcNoteCard v-if="f.an && art === 'standard' && !info.standard_bereit" type="info">
			{{ t('mailarchiv', 'The timestamp service of Nexthosting is not available in this version of the app yet. You can enter your own timestamp authority.') }}
		</NcNoteCard>
		<NcNoteCard v-if="info.plus && info.an && info.fehler" type="warning" data-test="zeitstempel-fehler">
			{{ fehlerZeile }}
		</NcNoteCard>
		<div class="zeitstempel__zeile">
			<NcButton :disabled="speichert || !speicherbar" @click="speichern">
				{{ t('mailarchiv', 'Save timestamp settings') }}
			</NcButton>
			<NcLoadingIcon v-if="speichert" :size="20" />
		</div>
	</div>
</template>

<script setup lang="ts">
import type { ZeitstempelInfo } from './typen.ts'

import { showError, showSuccess } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { computed, reactive, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import PlusHinweis from './PlusHinweis.vue'
import { api, ApiFehler } from '../api.ts'
import { fehlerText } from '../texte.ts'

const props = defineProps<{ info: ZeitstempelInfo }>()
const emit = defineEmits<{ neu: [] }>()

const f = reactive({ an: props.info.an, url: props.info.url, wurzel: '' })
const art = ref<'standard' | 'eigen'>(props.info.eigen ? 'eigen' : 'standard')
const speichert = ref(false)

// Nur bei geändertem Stand: „Jetzt prüfen“ und „Jetzt siegeln“ laden die Seite neu und leerten sonst eine halb ausgefüllte Maske
watch(() => JSON.stringify([props.info.an, props.info.eigen, props.info.url, props.info.wurzel_name]), () => {
	f.an = props.info.an
	f.url = props.info.url
	art.value = props.info.eigen ? 'eigen' : 'standard'
})
/** Ohne Plus lässt sich nur ausschalten; sonst gibt es nichts zu speichern. */
const speicherbar = computed(() => props.info.plus || f.an !== props.info.an)

const fehlerZeile = computed(() => {
	const gruende: Record<string, () => string> = {
		netz: () => t('mailarchiv', 'the timestamp authority could not be reached'),
		lokal: () => t('mailarchiv', 'the timestamp authority is in a local or private network, which is blocked in the settings'),
		http: () => t('mailarchiv', 'the timestamp authority answered with an error'),
		abgelehnt: () => t('mailarchiv', 'the timestamp authority rejected the request'),
		limit: () => t('mailarchiv', 'the daily limit of requests was reached'),
		wurzel: () => t('mailarchiv', 'the answer does not lead to the root certificate'),
		zweck: () => t('mailarchiv', 'the signing certificate is not meant for timestamps'),
		signatur: () => t('mailarchiv', 'the signature of the answer is not valid'),
		hash: () => t('mailarchiv', 'the answer is for a different hash'),
		nonce: () => t('mailarchiv', 'the answer does not belong to the request'),
		zeit: () => t('mailarchiv', 'the time in the answer is not plausible'),
		openssl: () => t('mailarchiv', 'PHP on this server lacks the OpenSSL functions needed'),
	}
	const grund = gruende[props.info.fehler ?? '']?.() ?? t('mailarchiv', 'the answer could not be read')
	return t('mailarchiv', 'The last timestamp could not be added: {grund}. The seal itself is complete; the app tries again for up to seven days.', { grund })
})

async function dateiLesen(e: Event): Promise<void> {
	const datei = (e.target as HTMLInputElement).files?.[0]
	if (!datei) {
		return
	}
	if (datei.size > 20000) {
		showError(t('mailarchiv', 'This file is too large for a root certificate.'))
		return
	}
	const bytes = new Uint8Array(await datei.arrayBuffer())
	if (bytes[0] === 0x30) {
		// DER (.cer/.crt): Vertrauensdiensteanbieter veröffentlichen ihre Wurzel meist so; als PEM übernehmen
		const b64 = btoa(Array.from(bytes, b => String.fromCharCode(b)).join(''))
		f.wurzel = '-----BEGIN CERTIFICATE-----\n' + (b64.match(/.{1,64}/g) ?? []).join('\n') + '\n-----END CERTIFICATE-----\n'
	} else {
		f.wurzel = new TextDecoder().decode(bytes)
	}
}

async function speichern(): Promise<void> {
	speichert.value = true
	try {
		const eigen = art.value === 'eigen'
		await api('put', 'verwaltung/zeitstempel', {
			zeitstempel: { an: f.an, eigen, url: eigen ? f.url.trim() : '', wurzel: eigen ? f.wurzel : '' },
		}, true)
		f.wurzel = ''
		showSuccess(t('mailarchiv', 'Timestamp settings saved.'))
		emit('neu')
	} catch (e) {
		const felder: Record<string, () => string> = {
			zeitstempel_url: () => t('mailarchiv', 'Please enter a valid address starting with https:// or http://.'),
			zeitstempel_wurzel: () => t('mailarchiv', 'Please add the root certificate of the timestamp authority as PEM.'),
		}
		showError(e instanceof ApiFehler && felder[e.code] ? felder[e.code]() : fehlerText(e))
	} finally {
		speichert.value = false
	}
}
</script>

<style scoped>
.zeitstempel__klein {
	color: var(--color-text-maxcontrast);
}

.zeitstempel__stelle {
	margin: 8px 0;
	display: flex;
	flex-direction: column;
	gap: 8px;
	max-width: 640px;
}

.zeitstempel__stelle legend {
	font-weight: bold;
}

.zeitstempel__datei {
	display: flex;
	flex-direction: column;
	gap: 4px;
	color: var(--color-text-maxcontrast);
}

.zeitstempel__zeile {
	display: flex;
	align-items: center;
	gap: 8px;
	margin: 8px 0;
}
</style>
