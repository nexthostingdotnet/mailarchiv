<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
  - Lizenzpaket 1.5.1 – erzeugt aus pakete/lizenz/ui/PlusKurzstatus.vue, nicht hier ändern (node ops/lizenz-kopieren.mjs)
  -
  - Kurzer Lizenzstatus oben auf der Admin-Seite der App (Prüfbericht 20.12., K01 / Designvorschlag 1): zuerst die
  - fachliche Einrichtung, der Lizenzstatus nur als eine Zeile mit Link zum Abschnitt „Plus“ (#plus in PlusSeite.vue).
  - Keine Props: liest den Kurzstand „lizenz“ über usePlus() und folgt plusAktualisieren() (Teststart, Schlüssel …).
-->
<template>
	<div class="plus-kurzstatus" data-test="plus-kurzstatus" :data-zustand="stand.zustand">
		<p class="plus-kurzstatus__zeile">
			<span class="plus-kurzstatus__stand" :class="`plus-kurzstatus__stand--${farbe}`" data-test="plus-kurzstatus-text">
				<span class="plus-kurzstatus__punkt" aria-hidden="true" />
				{{ text }}
			</span>
			<span v-if="stand.testserver" class="plus-kurzstatus__testserver" data-test="plus-kurzstatus-testserver">
				{{ t('mailarchiv', 'Test server active') }}
			</span>
			<a :href="ziel"
				class="plus-kurzstatus__link"
				data-test="plus-kurzstatus-link"
				@click="zuPlus">{{ t('mailarchiv', 'Plus and prices') }}</a>
		</p>
	</div>
</template>

<script setup lang="ts">
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { computed } from 'vue'
import { datum } from './plusTexte.ts'
import { usePlus } from './usePlus.ts'

const { stand } = usePlus()

/** Abschnitt „Plus“ auf der Admin-Seite der App (PlusSeite.vue, id="plus") */
const ziel = generateUrl('/settings/admin/mailarchiv') + '#plus'

const text = computed((): string => {
	switch (stand.value.zustand) {
	case 'test':
		return stand.value.gueltig_bis
			? t('mailarchiv', 'Free trial until {datum}', { datum: datum(stand.value.gueltig_bis) })
			: t('mailarchiv', 'Free trial')
	case 'aktiv':
	case 'kulanz':
		return t('mailarchiv', 'Plus active')
	case 'abgelaufen':
	case 'gesperrt':
	case 'belegt':
		return t('mailarchiv', 'Plus paused')
	default:
		return t('mailarchiv', 'Free version')
	}
})

const farbe = computed((): 'an' | 'warnung' | 'aus' => {
	switch (stand.value.zustand) {
	case 'test':
	case 'aktiv':
		return 'an'
	case 'kulanz':
	case 'abgelaufen':
	case 'gesperrt':
	case 'belegt':
		return 'warnung'
	default:
		return 'aus'
	}
})

/** Liegt der Abschnitt auf derselben Seite: hinscrollen und fokussieren statt neu laden. */
function zuPlus(e: MouseEvent): void {
	const abschnitt = document.getElementById('plus')
	if (abschnitt === null || e.ctrlKey || e.metaKey || e.shiftKey || e.button !== 0) {
		return
	}
	e.preventDefault()
	abschnitt.scrollIntoView?.({ block: 'start' })
	abschnitt.focus({ preventScroll: true })
	window.history.replaceState?.(window.history.state, '', '#plus')
}
</script>

<style scoped>
.plus-kurzstatus {
	/* gleiche Einrückung wie NcSettingsSection, damit die Zeile mit den Abschnitten darunter fluchtet */
	padding: calc(var(--default-grid-baseline) * 5) 30px 0;
	max-width: 900px;
}

.plus-kurzstatus__zeile {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: calc(var(--default-grid-baseline) * 2) calc(var(--default-grid-baseline) * 4);
	margin: 0;
}

.plus-kurzstatus__stand {
	display: inline-flex;
	align-items: center;
	gap: calc(var(--default-grid-baseline) * 2);
	font-weight: bold;
}

.plus-kurzstatus__punkt {
	width: 10px;
	height: 10px;
	border-radius: 50%;
	flex-shrink: 0;
	background-color: var(--color-text-maxcontrast);
}

/* Textfarben statt Flächenfarben: in Hell und Dunkel ausreichend Kontrast zum Hintergrund */
.plus-kurzstatus__stand--an .plus-kurzstatus__punkt {
	background-color: var(--color-success-text);
}

.plus-kurzstatus__stand--warnung .plus-kurzstatus__punkt {
	background-color: var(--color-warning-text);
}

.plus-kurzstatus__testserver {
	padding: 0 calc(var(--default-grid-baseline) * 2);
	border: 2px solid var(--color-error);
	border-radius: var(--border-radius-pill, var(--border-radius-large));
	color: var(--color-error-text);
	font-weight: bold;
}

.plus-kurzstatus__link {
	text-decoration: underline;
}
</style>
