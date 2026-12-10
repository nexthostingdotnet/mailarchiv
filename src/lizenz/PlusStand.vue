<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
  - Lizenzpaket 1.0.0 – erzeugt aus pakete/lizenz/ui/PlusStand.vue, nicht hier ändern (node ops/lizenz-kopieren.mjs)
  -
  - Eckdaten der Lizenz: Stufe, Plätze, Laufzeit, verdeckter Schlüssel, letzte Prüfung. Nie der Klartext-Schlüssel.
-->
<template>
	<dl class="plus-stand">
		<template v-if="stand.inhaber">
			<dt>{{ t('mailarchiv', 'Licensed to') }}</dt>
			<dd data-test="inhaber">
				{{ stand.inhaber }}
			</dd>
		</template>
		<template v-if="stand.ueberlappung_bis">
			<dt>{{ t('mailarchiv', 'Moving, Plus here until') }}</dt>
			<dd>{{ datumZeit(stand.ueberlappung_bis) }}</dd>
		</template>
		<template v-if="stand.stufe">
			<dt>{{ t('mailarchiv', 'Plan') }}</dt>
			<dd>{{ stand.art === 'test' ? t('mailarchiv', 'Free trial') : stand.stufe }}</dd>
		</template>
		<template v-if="plaetzeText">
			<dt>{{ stand.plaetze_bezeichnung ?? t('mailarchiv', 'Included') }}</dt>
			<dd>{{ plaetzeText }}</dd>
		</template>
		<template v-if="stand.endet_am">
			<dt>{{ t('mailarchiv', 'Ends on') }}</dt>
			<dd>{{ datum(stand.endet_am) }}</dd>
		</template>
		<template v-else-if="stand.gueltig_bis">
			<dt>{{ stand.art === 'test' ? t('mailarchiv', 'Trial until') : t('mailarchiv', 'Paid until') }}</dt>
			<dd>{{ datum(stand.gueltig_bis) }}</dd>
		</template>
		<template v-if="stand.schluessel_verdeckt">
			<dt>{{ t('mailarchiv', 'License key') }}</dt>
			<dd><code :aria-label="t('mailarchiv', 'License key, hidden except for the last characters')">{{ stand.schluessel_verdeckt }}</code></dd>
		</template>
		<dt>{{ t('mailarchiv', 'Last checked') }}</dt>
		<dd>
			<template v-if="stand.letzter_erfolg">
				<time :datetime="stand.letzter_erfolg" :title="datumZeit(stand.letzter_erfolg)">{{ relativ(stand.letzter_erfolg) }}</time>
			</template>
			<template v-else>
				{{ t('mailarchiv', 'never') }}
			</template>
		</dd>
		<template v-if="stand.letzter_fehler && stand.letzter_versuch && stand.letzter_versuch !== stand.letzter_erfolg">
			<dt>{{ t('mailarchiv', 'Last attempt') }}</dt>
			<dd>
				<time :datetime="stand.letzter_versuch" :title="datumZeit(stand.letzter_versuch)">{{ relativ(stand.letzter_versuch) }}</time>:
				{{ fehlerText(stand.letzter_fehler) }}
			</dd>
		</template>
	</dl>
</template>

<script setup lang="ts">
import type { PlusStand } from './lizenzApi.ts'

import { formatRelativeTime, t } from '@nextcloud/l10n'
import { computed } from 'vue'
import { datum, datumZeit, fehlerText } from './plusTexte.ts'

const props = defineProps<{
	stand: PlusStand
}>()

const plaetzeText = computed((): string => {
	const p = props.stand.plaetze
	if (p === null) {
		return ''
	}
	if (p === 0) {
		return t('mailarchiv', 'unlimited')
	}
	const genutzt = props.stand.plaetze_genutzt
	if (genutzt !== null) {
		return t('mailarchiv', '{genutzt} of {plaetze}', { genutzt: String(genutzt), plaetze: String(p) })
	}
	return String(p)
})

function relativ(iso: string): string {
	return formatRelativeTime(Date.parse(iso))
}
</script>

<style scoped>
.plus-stand {
	display: grid;
	grid-template-columns: minmax(10em, max-content) 1fr;
	gap: var(--default-grid-baseline) calc(var(--default-grid-baseline) * 4);
	margin-block: calc(var(--default-grid-baseline) * 3);
}

/* Nextcloud-Kern gibt dt/dd eigene Breiten, Ausrichtung und Abstände – hier bewusst zurücksetzen */
.plus-stand dt,
.plus-stand dd {
	width: auto;
	min-height: 0;
	margin: 0;
	padding: 0;
	text-align: start;
	float: none;
}

.plus-stand dt {
	grid-column: 1;
	color: var(--color-text-maxcontrast);
}

.plus-stand dt::first-letter {
	text-transform: uppercase;
}

.plus-stand dd {
	grid-column: 2;
}

@media (max-width: 600px) {
	.plus-stand {
		grid-template-columns: 1fr;
	}

	.plus-stand dt,
	.plus-stand dd {
		grid-column: 1;
	}

	.plus-stand dd {
		margin-bottom: calc(var(--default-grid-baseline) * 2);
	}
}
</style>
