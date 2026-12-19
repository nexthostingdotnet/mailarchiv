<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
  - Lizenzpaket 1.4.0 – erzeugt aus pakete/lizenz/ui/HinweisKarte.vue, nicht hier ändern (node ops/lizenz-kopieren.mjs)
  -
  - Test- oder Bewertungskarte oben in der Startansicht (Beschluss Reichweite 19.12., 1.5 und 1.6). Ob und welche Karte
  - kommt, entscheidet der Server (Initial State „hinweis“ = {karte, tage, werte}); hier nur Anzeige. Nur für Admins,
  - höchstens eine, kein Pop-up, nichts im Browser gespeichert. Test und Bewertung stehen nie im selben Text.
-->
<template>
	<section v-if="sichtbar"
		class="nh-hinweis"
		:aria-labelledby="titelId"
		:data-test="'hinweis-' + karte">
		<template v-if="karte === 'test'">
			<h3 :id="titelId" class="nh-hinweis__titel">
				{{ t('mailarchiv', 'Try Plus free for 30 days') }}
			</h3>
			<p class="nh-hinweis__text">
				{{ t('mailarchiv', 'No account, no payment details. The trial ends by itself, no costs.') }}
				<template v-if="imTest">
					{{ imTest }}
				</template>
			</p>
			<div class="nh-hinweis__knoepfe">
				<NcButton :disabled="laeuft" data-test="hinweis-testen" @click="dialogOffen = true">
					<template v-if="laeuft" #icon>
						<NcLoadingIcon :size="20" />
					</template>
					{{ t('mailarchiv', 'Try for 30 days') }}
				</NcButton>
				<NcButton :disabled="laeuft" data-test="hinweis-spaeter" @click="melden('spaeter')">
					{{ t('mailarchiv', 'Later') }}
				</NcButton>
				<NcButton :disabled="laeuft" data-test="hinweis-nie" @click="melden('nie')">
					{{ t('mailarchiv', 'Don\'t show again') }}
				</NcButton>
			</div>
		</template>

		<template v-else>
			<h3 :id="titelId" class="nh-hinweis__titel">
				{{ t('mailarchiv', 'Is {app} part of your setup?', { app: appAnzeigename() }, undefined, ALS_TEXT) }}
			</h3>
			<p class="nh-hinweis__text">
				{{ n('mailarchiv', 'You have been using {app} for %n day.', 'You have been using {app} for %n days.', tage, { app: appAnzeigename() }, ALS_TEXT) }}
				{{ t('mailarchiv', 'An honest rating in the Nextcloud App Store helps other admins decide, whether positive or critical. You need a free App Store account for this.') }}
			</p>
			<div class="nh-hinweis__knoepfe">
				<NcButton :href="STORE_BEWERTUNG"
					target="_blank"
					rel="noreferrer noopener"
					data-test="hinweis-bewerten"
					@click="melden('geklickt')">
					{{ t('mailarchiv', 'Rate in the App Store') }}<span aria-hidden="true">&nbsp;&#x2197;&#xFE0E;</span><span class="hidden-visually"> {{ t('mailarchiv', '(opens in a new tab)') }}</span>
				</NcButton>
				<NcButton data-test="hinweis-spaeter" @click="melden('spaeter')">
					{{ t('mailarchiv', 'Later') }}
				</NcButton>
				<NcButton data-test="hinweis-nie" @click="melden('nie')">
					{{ t('mailarchiv', 'Don\'t ask again') }}
				</NcButton>
			</div>
			<p class="nh-hinweis__klein">
				{{ t('mailarchiv', 'Found a bug?') }}
				<a :href="GITHUB_ISSUES" target="_blank" rel="noreferrer noopener">{{ t('mailarchiv', 'Report it on GitHub.') }}<span class="hidden-visually"> {{ t('mailarchiv', '(opens in a new tab)') }}</span></a>
			</p>
		</template>

		<NcDialog v-if="dialogOffen"
			v-model:open="dialogOffen"
			:name="t('mailarchiv', 'Start the free trial now?')"
			:message="t('mailarchiv', 'No account, no payment details. The trial ends by itself, no costs.')"
			:buttons="dialogKnoepfe" />
	</section>
	<div v-if="meldung" :role="meldung.typ === 'error' ? 'alert' : 'status'" data-test="hinweis-meldung">
		<NcNoteCard :type="meldung.typ">
			{{ meldung.text }}
		</NcNoteCard>
	</div>
</template>

<script setup lang="ts">
import type { HinweisAktion } from './lizenzApi.ts'

import { loadState } from '@nextcloud/initial-state'
import { n, t } from '@nextcloud/l10n'
import { PasswordConfirmationCancelledError } from '@nextcloud/password-confirmation'
import { computed, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { ausfuehren, hinweisMelden } from './lizenzApi.ts'
import { ablehnungText, appAnzeigename, fehlerText, GITHUB_ISSUES, imTestText, STORE_BEWERTUNG } from './plusTexte.ts'
import { plusAktualisieren } from './usePlus.ts'

export interface HinweisStand {
	karte: 'test' | 'bewertung' | null
	tage: number
	werte: Record<string, number>
}

const props = defineProps<{
	/** Nur für Tests; sonst kommt der Stand aus dem Initial State „hinweis“. */
	anfangsStand?: HinweisStand
}>()

// Namen der App enthalten „&“: Vue maskiert selbst, @nextcloud/l10n soll es nicht noch einmal tun
const ALS_TEXT = { escape: false, sanitize: false }

const stand = props.anfangsStand ?? loadState<HinweisStand | null>('mailarchiv', 'hinweis', null)
// Nur Admins bekommen vom Server eine Karte (Hinweise::fuerStartansicht)
const karte = ref(stand?.karte ?? null)
const tage = stand?.tage ?? 0
const imTest = imTestText(stand?.werte)
const titelId = 'nh-hinweis-titel-mailarchiv'
const laeuft = ref(false)
const dialogOffen = ref(false)
const meldung = ref<{ typ: 'success' | 'warning' | 'error', text: string } | null>(null)

const sichtbar = computed(() => karte.value === 'test' || karte.value === 'bewertung')

const dialogKnoepfe = computed(() => [
	{ label: t('mailarchiv', 'Cancel'), callback: () => undefined },
	{ label: t('mailarchiv', 'Try for 30 days'), variant: 'primary' as const, callback: () => { testStarten() } },
])

/** Karte ausblenden und dem Server melden; ein Fehler beim Melden bleibt still (die Karte kommt dann eben wieder). */
function melden(aktion: HinweisAktion): void {
	const art = karte.value
	if (art === null) {
		return
	}
	karte.value = null
	hinweisMelden(art, aktion).catch(() => undefined)
}

/** Dieselbe Aktion wie der Knopf auf der Plus-Seite (POST /lizenz/test mit Passwortbestätigung). */
async function testStarten(): Promise<void> {
	if (laeuft.value) {
		return
	}
	laeuft.value = true
	try {
		const ergebnis = await ausfuehren('test')
		plusAktualisieren(ergebnis.stand)
		if (ergebnis.fehler) {
			meldung.value = { typ: 'error', text: fehlerText(ergebnis.fehler) }
		} else if (ergebnis.abgelehnt) {
			meldung.value = { typ: 'warning', text: ablehnungText(ergebnis.abgelehnt) }
			melden('geklickt')
		} else {
			meldung.value = { typ: 'success', text: t('mailarchiv', 'Your free trial has started.') }
			melden('geklickt')
		}
	} catch (e) {
		if (!(e instanceof PasswordConfirmationCancelledError)) {
			meldung.value = { typ: 'error', text: fehlerText('') }
		}
	} finally {
		laeuft.value = false
	}
}
</script>

<style scoped>
.nh-hinweis {
	max-width: 900px;
	margin: calc(var(--default-grid-baseline) * 2) calc(var(--default-grid-baseline) * 4);
	padding: calc(var(--default-grid-baseline) * 3) calc(var(--default-grid-baseline) * 4);
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
	background: var(--color-main-background);
}

.nh-hinweis__titel {
	margin: 0;
	font-size: 1.05em;
	font-weight: bold;
}

.nh-hinweis__text {
	margin-block: var(--default-grid-baseline) calc(var(--default-grid-baseline) * 2);
}

.nh-hinweis__knoepfe {
	display: flex;
	flex-wrap: wrap;
	gap: calc(var(--default-grid-baseline) * 2);
}

.nh-hinweis__klein {
	margin-top: calc(var(--default-grid-baseline) * 2);
	color: var(--color-text-maxcontrast);
	font-size: 0.9em;
}

.nh-hinweis__klein a {
	text-decoration: underline;
}

.nh-hinweis a.button-vue {
	text-decoration: none;
}
</style>
