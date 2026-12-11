<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - Einzelheiten einer archivierten Datei: Eckdaten, Prüfsumme, Eintrag in der Protokollkette und Zeitanker.
  - Wird im Archiv der Nutzer und im Prüferzugang gezeigt.
-->
<template>
	<article class="datei" :aria-labelledby="'datei-titel-' + datei.id">
		<header class="datei__kopf">
			<span class="datei__symbol" aria-hidden="true">
				<IconFileXml v-if="datei.art === 'erechnung'" :size="28" />
				<IconFileSign v-else-if="datei.art === 'vertrag'" :size="28" />
				<IconReceipt v-else-if="datei.art === 'beleg'" :size="28" />
				<IconFileDocument v-else :size="28" />
			</span>
			<div class="datei__titel">
				<h2 :id="'datei-titel-' + datei.id">
					{{ datei.name }}
				</h2>
				<p>{{ artName(datei.art) }} · {{ groesse(datei.groesse) }} · {{ datei.mime }}</p>
			</div>
		</header>

		<div class="datei__aktionen">
			<NcButton variant="primary" :href="downloadUrl">
				<template #icon>
					<IconDownload :size="20" />
				</template>
				{{ t('mailarchiv', 'Download original') }}
			</NcButton>
			<NcButton v-if="pruefbar" :disabled="prueft" @click="emit('pruefen')">
				<template #icon>
					<IconCheckDecagram :size="20" />
				</template>
				{{ t('mailarchiv', 'Verify checksum') }}
			</NcButton>
			<NcButton v-if="loeschbar" variant="tertiary" @click="emit('loeschen')">
				<template #icon>
					<IconDelete :size="20" />
				</template>
				{{ t('mailarchiv', 'Request deletion') }}
			</NcButton>
		</div>

		<ul class="datei__marken" :aria-label="t('mailarchiv', 'Integrity')">
			<li :class="datei.eintrag?.echt ? 'datei__marke--gut' : 'datei__marke--schlecht'">
				<IconLinkVariant :size="18" />
				<span v-if="datei.eintrag?.echt">{{ t('mailarchiv', 'Entry #{seq} in the log chain', { seq: datei.eintrag.seq }) }}</span>
				<span v-else>{{ t('mailarchiv', 'Log entry missing or changed') }}</span>
			</li>
			<li :class="datei.anker?.gueltig ? 'datei__marke--gut' : (datei.anker ? 'datei__marke--schlecht' : 'datei__marke--offen')">
				<IconClockCheck :size="18" />
				<span v-if="datei.anker && !datei.anker.gueltig">{{ t('mailarchiv', 'Timestamp could not be verified') }}</span>
				<span v-else-if="datei.anker">{{ t('mailarchiv', 'Timestamp from {datum}', { datum: datumZeit(datei.anker.zeit) }) }}</span>
				<span v-else>{{ t('mailarchiv', 'Not anchored yet') }}</span>
			</li>
			<li :class="datei.pruefung_abweichung ? 'datei__marke--schlecht' : (datei.geprueft_am ? 'datei__marke--gut' : 'datei__marke--offen')">
				<IconShieldCheck :size="18" />
				<span v-if="datei.pruefung_abweichung">{{ t('mailarchiv', 'The last check found a deviation') }}</span>
				<span v-else-if="datei.geprueft_am">{{ t('mailarchiv', 'Checked {datum}', { datum: datumZeit(datei.geprueft_am) }) }}</span>
				<span v-else>{{ t('mailarchiv', 'Not checked yet') }}</span>
			</li>
		</ul>

		<dl class="datei__daten">
			<dt>{{ t('mailarchiv', 'Archived') }}</dt>
			<dd>{{ datumZeit(datei.archiviert_am) }}</dd>
			<dt>{{ t('mailarchiv', 'Keep until') }}</dt>
			<dd>{{ datei.frist_bis ? datum(datei.frist_bis) : t('mailarchiv', 'no period set') }}</dd>
			<dt>{{ t('mailarchiv', 'Source') }}</dt>
			<dd>{{ quelleName(datei.quelle) }}</dd>
			<template v-if="datei.herkunft">
				<dt>{{ t('mailarchiv', 'Origin') }}</dt>
				<dd class="datei__umbruch">
					{{ datei.herkunft }}
				</dd>
			</template>
			<template v-if="datei.nutzer">
				<dt>{{ t('mailarchiv', 'Archived by') }}</dt>
				<dd>{{ datei.nutzer }}</dd>
			</template>
			<dt>SHA-256</dt>
			<dd class="datei__mono">
				{{ datei.sha256 }}
			</dd>
			<template v-if="datei.eintrag">
				<dt>{{ t('mailarchiv', 'Entry hash') }}</dt>
				<dd class="datei__mono">
					{{ datei.eintrag.hash }}
				</dd>
			</template>
			<template v-if="datei.anker">
				<dt>{{ t('mailarchiv', 'Anchored chain head') }}</dt>
				<dd class="datei__mono">
					#{{ datei.anker.seq }} · {{ datei.anker.kopf_hash }}
				</dd>
			</template>
		</dl>
		<p class="datei__hinweis">
			{{ t('mailarchiv', 'The checksum identifies the file exactly. The log entry and the timestamp show that it existed unchanged at that time. The export contains everything needed to check this without this app.') }}
		</p>
	</article>
</template>

<script setup lang="ts">
import type { DateiVoll } from './dateiApi.ts'

import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import IconCheckDecagram from 'vue-material-design-icons/CheckDecagram.vue'
import IconClockCheck from 'vue-material-design-icons/ClockCheckOutline.vue'
import IconDelete from 'vue-material-design-icons/DeleteOutline.vue'
import IconDownload from 'vue-material-design-icons/Download.vue'
import IconFileDocument from 'vue-material-design-icons/FileDocumentOutline.vue'
import IconFileSign from 'vue-material-design-icons/FileSign.vue'
import IconFileXml from 'vue-material-design-icons/FileXmlBox.vue'
import IconLinkVariant from 'vue-material-design-icons/LinkVariant.vue'
import IconReceipt from 'vue-material-design-icons/ReceiptTextOutline.vue'
import IconShieldCheck from 'vue-material-design-icons/ShieldCheckOutline.vue'
import { datum, datumZeit, groesse } from '../texte.ts'
import { artName, quelleName } from './dateiApi.ts'

defineProps<{ datei: DateiVoll, downloadUrl: string, pruefbar?: boolean, prueft?: boolean, loeschbar?: boolean }>()
const emit = defineEmits<{ pruefen: [], loeschen: [] }>()
</script>

<style scoped>
.datei {
	max-width: 860px;
	padding: 16px 24px 32px;
}

.datei__kopf {
	display: flex;
	gap: 12px;
	align-items: flex-start;
	padding-inline-start: 40px;
}

.datei__symbol {
	display: flex;
	align-items: center;
	justify-content: center;
	flex: 0 0 48px;
	height: 48px;
	border-radius: var(--border-radius-large);
	background: var(--color-primary-element-light);
	color: var(--color-primary-element-light-text);
}

.datei__titel {
	min-width: 0;
}

.datei__titel h2 {
	margin: 0;
	font-size: 1.3em;
	overflow-wrap: anywhere;
}

.datei__titel p {
	margin: 2px 0 0;
	color: var(--color-text-maxcontrast);
}

.datei__aktionen {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
	margin: 16px 0;
}

.datei__marken {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
	margin: 0 0 16px;
	padding: 0;
	list-style: none;
}

.datei__marken li {
	display: inline-flex;
	align-items: center;
	gap: 6px;
	padding: 4px 10px;
	border-radius: var(--border-radius-pill);
	border: 1px solid var(--color-border);
}

.datei__marke--gut {
	color: var(--color-success-text);
	border-color: var(--color-success) !important;
}

.datei__marke--schlecht {
	color: var(--color-error-text);
	border-color: var(--color-error) !important;
}

.datei__marke--offen {
	color: var(--color-text-maxcontrast);
}

.datei__daten {
	display: grid;
	grid-template-columns: max-content 1fr;
	gap: 6px 16px;
	margin: 0;
}

.datei__daten dt {
	color: var(--color-text-maxcontrast);
}

.datei__daten dd {
	margin: 0;
	min-width: 0;
}

.datei__mono {
	font-family: var(--font-face-monospace, monospace);
	font-size: 0.9em;
	overflow-wrap: anywhere;
}

.datei__umbruch {
	overflow-wrap: anywhere;
}

.datei__hinweis {
	margin-top: 16px;
	color: var(--color-text-maxcontrast);
}
</style>
