<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
  - Lizenzpaket 1.1.0 – erzeugt aus pakete/lizenz/ui/DiagnoseSeite.vue, nicht hier ändern (node ops/lizenz-kopieren.mjs)
  -
  - Zwei Abschnitte nur für Nextcloud-Admins (PlusSeite zeigt sie nur mit echter_admin):
  -  - Diagnosebericht: auf Klick erstellt, nur angezeigt, zum Kopieren oder Herunterladen. Gesendet wird nichts.
  -  - Anonyme Nutzungsstatistik: Schalter (Standard aus), klarer Text, „Beispiel ansehen“ zeigt genau die Daten.
-->
<template>
	<div class="nh-diagnose">
		<NcSettingsSection :name="t('mailarchiv', 'Diagnostic report')"
			:description="t('mailarchiv', 'A text report for our support: versions, settings, background jobs and recent errors of this app. It contains no names, email or web addresses, contents, passwords or keys. Nothing is sent automatically: you read the report and send it to us yourself if you want.')">
			<p class="nh-diagnose__knoepfe">
				<NcButton :disabled="berichtLaedt" data-test="bericht" @click="berichtErstellen">
					<template v-if="berichtLaedt" #icon>
						<NcLoadingIcon :size="20" />
					</template>
					{{ t('mailarchiv', 'Create report') }}
				</NcButton>
			</p>
			<NcNoteCard v-if="berichtFehler" type="error">
				{{ t('mailarchiv', 'The report could not be created. Please try again later.') }}
			</NcNoteCard>
			<template v-if="bericht !== null">
				<label class="nh-diagnose__label" :for="feldId">{{ t('mailarchiv', 'Report') }}</label>
				<textarea :id="feldId"
					ref="berichtFeld"
					class="nh-diagnose__bericht"
					data-test="bericht-text"
					readonly
					spellcheck="false"
					rows="16"
					:value="bericht" />
				<p class="nh-diagnose__knoepfe">
					<NcButton data-test="kopieren" @click="kopieren">
						{{ t('mailarchiv', 'Copy') }}
					</NcButton>
					<NcButton data-test="herunterladen" @click="herunterladen">
						{{ t('mailarchiv', 'Download') }}
					</NcButton>
				</p>
				<p role="status" aria-live="polite" class="nh-diagnose__dezent">
					{{ kopiert ? t('mailarchiv', 'Copied to the clipboard.') : '' }}
				</p>
			</template>
		</NcSettingsSection>

		<NcSettingsSection :name="t('mailarchiv', 'Anonymous usage statistics')"
			:description="t('mailarchiv', 'Helps us to see which versions and functions are in use. Off unless you switch it on.')">
			<NcNoteCard v-if="statistikFehler" type="error">
				{{ t('mailarchiv', 'The setting could not be loaded or saved. Please reload the page.') }}
			</NcNoteCard>
			<template v-if="statistik">
				<NcCheckboxRadioSwitch :model-value="statistik.an"
					type="switch"
					:disabled="schaltet"
					data-test="statistik-schalter"
					@update:model-value="schalten">
					{{ t('mailarchiv', 'Send anonymous usage statistics') }}
				</NcCheckboxRadioSwitch>
				<div class="nh-diagnose__text" data-test="statistik-text">
					<p>{{ t('mailarchiv', 'When switched on, this Nextcloud sends the following to {ziel} at most once a week:', { ziel: statistik.ziel }) }}</p>
					<ul>
						<li>{{ t('mailarchiv', 'a random identifier that is created only for this purpose (not derived from this Nextcloud, its address or a license key)') }}</li>
						<li>{{ t('mailarchiv', 'this app and its version, the main versions of Nextcloud and PHP, the database type and the default language') }}</li>
						<li>{{ t('mailarchiv', 'whether Plus is active') }}</li>
						<li>{{ t('mailarchiv', 'the number of users and of objects of this app only as a rough range, for example 11-50') }}</li>
						<li>{{ t('mailarchiv', 'which functions of this app are set up (yes or no)') }}</li>
					</ul>
					<p>{{ t('mailarchiv', 'Never sent: names, email addresses, the address of this Nextcloud, contents, files or exact numbers. Our server does not store the IP address of the request. Data is deleted after 13 months. Switching off stops the sending at once and deletes the identifier.') }}</p>
				</div>
				<p class="nh-diagnose__knoepfe">
					<NcButton variant="tertiary" data-test="beispiel" @click="beispielZeigen">
						{{ t('mailarchiv', 'Show example') }}
					</NcButton>
					<NcButton v-if="statistik.an"
						variant="tertiary"
						:disabled="schaltet"
						data-test="kennung"
						@click="kennungNeu">
						{{ t('mailarchiv', 'Create new identifier') }}
					</NcButton>
				</p>
				<p v-if="statistik.an" class="nh-diagnose__dezent" data-test="statistik-stand">
					{{ statistik.gesendet ? t('mailarchiv', 'Last sent: {zeit}', { zeit: datumZeit(statistik.gesendet) }) : t('mailarchiv', 'Not sent yet. The first sending happens with one of the next background jobs.') }}
					<template v-if="statistik.fehler">
						{{ t('mailarchiv', 'The last attempt failed and will be repeated later.') }}
					</template>
				</p>
				<template v-if="beispiel !== null">
					<p class="nh-diagnose__dezent">
						{{ t('mailarchiv', 'Exactly these data would be sent now:') }}
					</p>
					<pre class="nh-diagnose__beispiel" data-test="beispiel-daten">{{ beispiel }}</pre>
				</template>
			</template>
			<NcLoadingIcon v-else-if="!statistikFehler" :size="32" />
		</NcSettingsSection>
	</div>
</template>

<script setup lang="ts">
import type { StatistikStand } from './diagnoseApi.ts'

import { t } from '@nextcloud/l10n'
import { PasswordConfirmationCancelledError } from '@nextcloud/password-confirmation'
import { onMounted, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import { beispielLaden, berichtLaden, neueKennung, statistikLaden, statistikSchalten } from './diagnoseApi.ts'
import { datumZeit } from './plusTexte.ts'

const feldId = 'mailarchiv-diagnose-bericht'
const bericht = ref<string | null>(null)
const berichtLaedt = ref(false)
const berichtFehler = ref(false)
const berichtFeld = ref<HTMLTextAreaElement | null>(null)
const kopiert = ref(false)

const statistik = ref<StatistikStand | null>(null)
const statistikFehler = ref(false)
const schaltet = ref(false)
const beispiel = ref<string | null>(null)

async function berichtErstellen(): Promise<void> {
	berichtLaedt.value = true
	berichtFehler.value = false
	kopiert.value = false
	try {
		bericht.value = await berichtLaden()
	} catch {
		berichtFehler.value = true
	} finally {
		berichtLaedt.value = false
	}
}

async function kopieren(): Promise<void> {
	if (bericht.value === null) {
		return
	}
	try {
		await navigator.clipboard.writeText(bericht.value)
		kopiert.value = true
	} catch {
		// ohne Zugriff auf die Zwischenablage: Text markieren, der Admin kopiert selbst
		berichtFeld.value?.focus()
		berichtFeld.value?.select()
	}
}

function herunterladen(): void {
	if (bericht.value === null) {
		return
	}
	const blob = new Blob([bericht.value], { type: 'text/plain;charset=utf-8' })
	const url = URL.createObjectURL(blob)
	const a = document.createElement('a')
	a.href = url
	a.download = 'mailarchiv-diagnose-' + new Date().toISOString().slice(0, 10) + '.txt'
	document.body.appendChild(a)
	a.click()
	a.remove()
	URL.revokeObjectURL(url)
}

async function laden(): Promise<void> {
	try {
		statistik.value = await statistikLaden()
	} catch {
		statistikFehler.value = true
	}
}

async function schalten(an: boolean): Promise<void> {
	if (schaltet.value || statistik.value === null) {
		return
	}
	schaltet.value = true
	statistikFehler.value = false
	try {
		statistik.value = await statistikSchalten(an)
		if (beispiel.value !== null) {
			await beispielZeigen()
		}
	} catch (e) {
		if (!(e instanceof PasswordConfirmationCancelledError)) {
			statistikFehler.value = true
		}
	} finally {
		schaltet.value = false
	}
}

async function kennungNeu(): Promise<void> {
	schaltet.value = true
	try {
		statistik.value = await neueKennung()
		if (beispiel.value !== null) {
			await beispielZeigen()
		}
	} catch {
		statistikFehler.value = true
	} finally {
		schaltet.value = false
	}
}

async function beispielZeigen(): Promise<void> {
	try {
		beispiel.value = JSON.stringify(await beispielLaden(), null, 2)
	} catch {
		statistikFehler.value = true
	}
}

onMounted(laden)
</script>

<style scoped>
.nh-diagnose__knoepfe {
	display: flex;
	flex-wrap: wrap;
	gap: calc(var(--default-grid-baseline) * 2);
	margin-block: calc(var(--default-grid-baseline) * 2);
}

.nh-diagnose__label {
	display: block;
	font-weight: bold;
	margin-top: calc(var(--default-grid-baseline) * 2);
}

.nh-diagnose__bericht {
	width: 100%;
	max-width: 900px;
	font-family: var(--font-face-monospace, monospace);
	font-size: 0.9em;
	white-space: pre;
	overflow: auto;
}

.nh-diagnose__text {
	max-width: 900px;
}

.nh-diagnose__text ul {
	list-style: disc;
	padding-inline-start: calc(var(--default-grid-baseline) * 6);
}

.nh-diagnose__text p {
	margin-block: var(--default-grid-baseline);
}

.nh-diagnose__dezent {
	color: var(--color-text-maxcontrast);
}

.nh-diagnose__beispiel {
	max-width: 900px;
	padding: calc(var(--default-grid-baseline) * 2);
	background: var(--color-background-dark);
	border-radius: var(--border-radius);
	font-family: var(--font-face-monospace, monospace);
	font-size: 0.9em;
	white-space: pre-wrap;
	overflow-wrap: anywhere;
}
</style>
