<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
  - Lizenzpaket 1.5.1 – erzeugt aus pakete/lizenz/ui/PlusSeite.vue, nicht hier ändern (node ops/lizenz-kopieren.mjs)
  -
  - Einstellungsabschnitt „Plus“ (PLAN-0 6.3) mit allen Zuständen. Bekommt den Admin-Stand als Initial State „plus“
  - (AdminSettings::getForm → Uebersicht::fuerAdmin). Der Klartext-Schlüssel steht nur im Eingabefeld und wird nach
  - dem Speichern sofort geleert.
-->
<template>
	<!-- id="plus": Ziel des Kurzstatus oben auf der Admin-Seite (PlusKurzstatus.vue, Link „Plus and prices“) -->
	<NcSettingsSection id="plus"
		tabindex="-1"
		class="plus-abschnitt"
		:name="t('mailarchiv', 'Plus')"
		:description="t('mailarchiv', 'The free version keeps working without a license. Plus adds the functions listed below.')">
		<!-- Ohne Initial State „plus“ (z. B. Einstellungsseite für delegierte Admins) wird der Stand per GET /lizenz geladen -->
		<NcLoadingIcon v-if="!bereit && !ladeFehler" :size="32" data-test="laden" />
		<NcNoteCard v-else-if="!bereit" type="error" data-test="ladefehler">
			{{ t('mailarchiv', 'The license status could not be loaded. Please reload the page.') }}
		</NcNoteCard>
		<div v-else class="plus-seite" :aria-busy="laeuft !== null ? 'true' : 'false'">
			<!-- Bänder, die unabhängig vom Zustand gelten -->
			<NcNoteCard v-if="stand.testmodus" type="error" :heading="t('mailarchiv', 'Test server active')">
				{{ t('mailarchiv', 'This Nextcloud asks {ziel} instead of our license server. Only for development.', { ziel: stand.gesendet.ziel }) }}
			</NcNoteCard>
			<NcNoteCard v-if="!stand.sodium" type="error">
				{{ t('mailarchiv', 'The PHP extension sodium is missing on this server, so license answers cannot be verified.') }}
				<a :href="SODIUM_DOKU" target="_blank" rel="noreferrer noopener">{{ t('mailarchiv', 'Nextcloud documentation on PHP modules') }}<span aria-hidden="true"> ↗</span><span class="hidden-visually"> {{ t('mailarchiv', '(opens in a new tab)') }}</span></a>
			</NcNoteCard>
			<NcNoteCard v-if="hinweis" type="warning">
				{{ hinweis }}
			</NcNoteCard>

			<!-- Zustand -->
			<div class="plus-seite__zustand" data-test="zustand" :data-zustand="stand.zustand">
				<template v-if="stand.zustand === 'keine'">
					<p class="plus-seite__lead" data-test="lead">
						{{ leadText }}
					</p>
				</template>

				<NcNoteCard v-else-if="stand.zustand === 'test'" type="info">
					<p>{{ testText }}</p>
					<p class="plus-seite__links">
						<a :href="APP_URL" data-test="zur-app">{{ t('mailarchiv', 'Go to the app') }}</a>
						<a :href="stand.links.shop" target="_blank" rel="noreferrer noopener">{{ t('mailarchiv', 'Buy Plus') }}<span aria-hidden="true"> ↗</span><span class="hidden-visually"> {{ t('mailarchiv', '(opens in a new tab)') }}</span></a>
					</p>
				</NcNoteCard>

				<NcNoteCard v-else-if="stand.zustand === 'aktiv'" type="success">
					{{ t('mailarchiv', 'Plus is active.') }}
					<a :href="APP_URL" class="plus-seite__zur-app">{{ t('mailarchiv', 'Go to the app') }}</a>
				</NcNoteCard>

				<NcNoteCard v-else-if="stand.zustand === 'kulanz'" type="warning">
					<p>{{ kulanzText }}</p>
					<p v-if="stand.letzter_fehler">
						{{ fehlerText(stand.letzter_fehler) }}
					</p>
				</NcNoteCard>

				<NcNoteCard v-else-if="stand.hinweis === 'wird_geprueft'" type="info" data-test="wird-geprueft">
					{{ hinweisText('wird_geprueft') }}
				</NcNoteCard>

				<NcNoteCard v-else-if="stand.zustand === 'abgelaufen' || stand.zustand === 'gesperrt'" type="error">
					<p>{{ endeText }}</p>
					<p>{{ t('mailarchiv', 'All data stays readable and exportable. Only new Plus actions are paused.') }}</p>
					<p class="plus-seite__links">
						<a :href="stand.links.shop" target="_blank" rel="noreferrer noopener">{{ t('mailarchiv', 'Prices and plans') }}<span aria-hidden="true"> ↗</span><span class="hidden-visually"> {{ t('mailarchiv', '(opens in a new tab)') }}</span></a>
						<a :href="stand.links.kundenbereich" target="_blank" rel="noreferrer noopener">{{ t('mailarchiv', 'Invoices in the customer area') }}<span aria-hidden="true"> ↗</span><span class="hidden-visually"> {{ t('mailarchiv', '(opens in a new tab)') }}</span></a>
					</p>
				</NcNoteCard>

				<NcNoteCard v-else-if="stand.zustand === 'belegt'" type="warning">
					<p>{{ ablehnungText(stand.grund ?? 'instanz_belegt') }}</p>
					<p v-if="stand.grund !== 'umzug_limit'">
						{{ t('mailarchiv', 'You can move the license to this Nextcloud. The other Nextcloud keeps Plus for at most 7 more days. A key can be moved 3 times within 12 months; you can also start the move in the customer area.') }}
					</p>
					<p class="plus-seite__knoepfe">
						<NcButton v-if="stand.grund !== 'umzug_limit'"
							variant="primary"
							:disabled="gesperrt"
							data-test="umzug"
							@click="ausfuehrenUnd('umzug')">
							<template v-if="laeuft === 'umzug'" #icon>
								<NcLoadingIcon :size="20" />
							</template>
							{{ t('mailarchiv', 'Move to this Nextcloud') }}
						</NcButton>
						<a :href="stand.links.kundenbereich" target="_blank" rel="noreferrer noopener">{{ t('mailarchiv', 'Customer area') }}<span aria-hidden="true"> ↗</span><span class="hidden-visually"> {{ t('mailarchiv', '(opens in a new tab)') }}</span></a>
					</p>
				</NcNoteCard>
			</div>

			<!-- Ergebnis der letzten Aktion: gleich unter dem Zustand, nicht unten nach den gepflegten Inhalten -->
			<div ref="meldungRef"
				class="plus-seite__meldung"
				tabindex="-1"
				data-test="meldung">
				<div :role="meldung?.typ === 'error' ? 'alert' : 'status'" aria-live="polite">
					<NcNoteCard v-if="meldung" :type="meldung.typ">
						{{ meldung.text }}
					</NcNoteCard>
				</div>
			</div>

			<PlusStand v-if="stand.zustand !== 'keine'" :stand="stand" />

			<!-- Plus-Funktionen der App -->
			<h3 class="plus-seite__titel">
				{{ t('mailarchiv', 'Plus functions') }}
			</h3>
			<ul class="plus-seite__funktionen" data-test="funktionen">
				<!-- drei Zustände (W07): aktiv, eingeschränkt (z. B. im Test nur Schnellcheck), nicht aktiv -->
				<li v-for="f in stand.funktionen"
					:key="f.name"
					:class="{ 'plus-seite__funktion--an': f.an && !f.eingeschraenkt, 'plus-seite__funktion--eingeschraenkt': f.an && !!f.eingeschraenkt }"
					:data-funktion="f.name">
					<span class="plus-seite__marke" aria-hidden="true">{{ f.an ? (f.eingeschraenkt ? '◐' : '✓') : '·' }}</span>
					<span class="plus-seite__funktion-text">
						{{ f.titel }}
						<span class="hidden-visually">{{ !f.an ? t('mailarchiv', '(not active)') : (f.eingeschraenkt ? t('mailarchiv', '(limited)') : t('mailarchiv', '(active)')) }}</span>
						<span v-if="f.an && f.eingeschraenkt" class="plus-seite__einschraenkung" data-test="eingeschraenkt">{{ f.eingeschraenkt }}</span>
					</span>
				</li>
			</ul>
			<p v-if="stand.zustand === 'keine' && !testGenutzt">
				<a :href="stand.links.shop" target="_blank" rel="noreferrer noopener">{{ t('mailarchiv', 'Prices and plans') }}<span aria-hidden="true"> ↗</span><span class="hidden-visually"> {{ t('mailarchiv', '(opens in a new tab)') }}</span></a>
			</p>

			<!-- Was steckt im Test (gleiche Sätze wie die Testkarte der Startansicht) -->
			<p v-if="stand.zustand === 'keine' && !testGenutzt" class="plus-seite__im-test" data-test="im-test">
				{{ t('mailarchiv', 'No account, no payment details. The trial ends by itself, no costs.') }}
				{{ imTestText(stand.im_test) }}
			</p>

			<!-- Aktionen; #plus-test ist das Ziel der Plus-Hinweise an gesperrten Stellen („Try now“) -->
			<div v-if="stand.zustand === 'keine'"
				id="plus-test"
				ref="testRef"
				class="plus-seite__knoepfe"
				data-test="plus-test">
				<NcButton v-if="!testGenutzt"
					variant="primary"
					:disabled="gesperrt"
					data-test="test"
					@click="ausfuehrenUnd('test')">
					<template v-if="laeuft === 'test'" #icon>
						<NcLoadingIcon :size="20" />
					</template>
					{{ testFortsetzbar ? t('mailarchiv', 'Continue free trial') : t('mailarchiv', 'Test for 30 days for free') }}
				</NcButton>
				<NcButton v-else
					variant="primary"
					:href="stand.links.shop"
					target="_blank"
					data-test="kaufen">
					{{ t('mailarchiv', 'Buy Plus') }}<span aria-hidden="true">&nbsp;&#x2197;&#xFE0E;</span><span class="hidden-visually"> {{ t('mailarchiv', '(opens in a new tab)') }}</span>
				</NcButton>
			</div>

			<form v-if="schluesselFeld"
				class="plus-seite__formular"
				data-test="formular"
				@submit.prevent="speichern">
				<NcPasswordField v-model="eingabe"
					class="plus-seite__eingabe"
					:label="stand.zustand === 'test' ? t('mailarchiv', 'Purchased license key') : t('mailarchiv', 'License key')"
					:helper-text="t('mailarchiv', 'You find the key in the customer area and in the order email.')"
					autocomplete="off"
					spellcheck="false"
					autocapitalize="characters"
					:disabled="gesperrt"
					:check-password-strength="false" />
				<NcButton type="submit"
					:disabled="gesperrt || eingabe.trim() === ''"
					data-test="speichern">
					<template v-if="laeuft === 'speichern'" #icon>
						<NcLoadingIcon :size="20" />
					</template>
					{{ t('mailarchiv', 'Save') }}
				</NcButton>
			</form>

			<div v-if="stand.schluessel_verdeckt" class="plus-seite__knoepfe">
				<NcButton :disabled="gesperrt"
					data-test="pruefen"
					@click="ausfuehrenUnd('pruefen')">
					<template v-if="laeuft === 'pruefen'" #icon>
						<NcLoadingIcon :size="20" />
					</template>
					{{ t('mailarchiv', 'Check now') }}
				</NcButton>
				<NcButton variant="tertiary"
					:disabled="gesperrt"
					data-test="entfernen"
					@click="dialogOffen = true">
					{{ t('mailarchiv', 'Remove key') }}
				</NcButton>
				<a v-if="stand.zustand === 'aktiv' || stand.zustand === 'kulanz'"
					:href="stand.links.kundenbereich"
					target="_blank"
					rel="noreferrer noopener">{{ t('mailarchiv', 'Customer area') }}<span aria-hidden="true"> ↗</span><span class="hidden-visually"> {{ t('mailarchiv', '(opens in a new tab)') }}</span></a>
			</div>

			<!-- Gepflegte Inhalte vom Lizenzserver (SCHNITTSTELLE 3.15) -->
			<div v-if="stand.inhalte && stand.inhalte.length > 0" class="plus-seite__inhalte" data-test="inhalte">
				<h4>{{ t('mailarchiv', 'Maintained content') }}</h4>
				<ul>
					<li v-for="i in stand.inhalte" :key="i.paket">
						<strong>{{ inhaltName(i.paket) }}</strong>: {{ inhaltZustand(i) }}
					</li>
				</ul>
				<p>
					<a :href="INHALTE_AENDERUNGEN"
						target="_blank"
						rel="noreferrer noopener"
						data-test="inhalte-aenderungen">{{ t('mailarchiv', 'What has changed?') }}<span aria-hidden="true"> ↗</span><span class="hidden-visually"> {{ t('mailarchiv', '(opens in a new tab)') }}</span></a>
				</p>
				<NcButton v-if="stand.plus_an"
					:disabled="gesperrt"
					data-test="inhalte-holen"
					@click="ausfuehrenUnd('inhalte')">
					<template v-if="laeuft === 'inhalte'" #icon>
						<NcLoadingIcon :size="20" />
					</template>
					{{ t('mailarchiv', 'Update now') }}
				</NcButton>
			</div>

			<PlusWasGesendetWird :gesendet="stand.gesendet"
				:inhalte="(stand.inhalte?.length ?? 0) > 0"
				:anker="stand.funktionen.some(f => f.name === 'anker')"
				:schluessel="stand.schluessel_verdeckt"
				:anfangs-offen="stand.zustand === 'keine'" />

			<!-- Test- und Bewertungshinweise der Startansicht (appconfig „hinweise“), ganz unten -->
			<NcCheckboxRadioSwitch v-if="stand.hinweise_an !== undefined"
				:model-value="stand.hinweise_an"
				:loading="hinweiseSchaltet"
				:disabled="hinweiseSchaltet"
				type="switch"
				class="plus-seite__hinweise"
				data-test="hinweise-schalter"
				@update:model-value="hinweiseUmschalten">
				{{ t('mailarchiv', 'Hints in this app (trial, rating)') }}
			</NcCheckboxRadioSwitch>
		</div>

		<NcDialog v-if="dialogOffen"
			v-model:open="dialogOffen"
			:name="t('mailarchiv', 'Remove license key?')"
			:message="dialogText"
			:buttons="dialogKnoepfe" />
	</NcSettingsSection>
	<DiagnoseSeite v-if="bereit && stand.echter_admin === true" />
</template>

<script setup lang="ts">
import type { Aktion, PlusStand as Stand } from './lizenzApi.ts'

import { loadState } from '@nextcloud/initial-state'
import { n, t } from '@nextcloud/l10n'
import { PasswordConfirmationCancelledError } from '@nextcloud/password-confirmation'
import { generateUrl } from '@nextcloud/router'
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import NcPasswordField from '@nextcloud/vue/components/NcPasswordField'
import DiagnoseSeite from './DiagnoseSeite.vue'
import PlusStand from './PlusStand.vue'
import PlusWasGesendetWird from './PlusWasGesendetWird.vue'
import { ausfuehren, hinweiseSchalten, standLaden } from './lizenzApi.ts'
import { ablehnungText, datum, datumZeit, fehlerText, hinweisText, imTestText, INHALTE_AENDERUNGEN, inhaltName, inhaltZustand, tageBis } from './plusTexte.ts'
import { plusAktualisieren } from './usePlus.ts'

const SODIUM_DOKU = 'https://docs.nextcloud.com/server/latest/admin_manual/installation/php_configuration.html'

const APP_URL = generateUrl('/apps/mailarchiv/')

const props = defineProps<{
	/** Nur für Tests; sonst kommt der Stand aus dem Initial State „plus“. */
	anfangsStand?: Stand
}>()

const anfang = props.anfangsStand ?? loadState<Stand | null>('mailarchiv', 'plus', null)
// Bis der Stand da ist, rendert die Vorlage nur Laden/Fehler (v-if="bereit"); die Berechnungen unten laufen erst danach.
const stand = ref<Stand>(anfang ?? ({} as Stand))
const bereit = ref(anfang !== null)
const ladeFehler = ref(false)
if (!bereit.value) {
	standLaden()
		.then((s) => {
			stand.value = s
			bereit.value = true
		})
		.catch(() => {
			ladeFehler.value = true
		})
}
const eingabe = ref('')
const laeuft = ref<Aktion | null>(null)
const dialogOffen = ref(false)
const meldung = ref<{ typ: 'success' | 'warning' | 'error', text: string } | null>(null)
const meldungRef = ref<HTMLElement | null>(null)
const testRef = ref<HTMLElement | null>(null)
const hinweiseSchaltet = ref(false)

/**
 * Link „Try now“ der Plus-Hinweise (…/settings/admin/<app>#plus-test): Die Seite lädt den Abschnitt erst nach dem
 * Sprung des Browsers, darum selbst zum Testknopf scrollen und ihn fokussieren.
 */
async function zumTestknopf(): Promise<void> {
	if (typeof window === 'undefined' || !bereit.value) {
		return
	}
	if (window.location.hash === '#plus') {
		// Link „Plus and prices“ des Kurzstatus von einer anderen Seite: zum Abschnitt
		await nextTick()
		const abschnitt = document.getElementById('plus')
		abschnitt?.scrollIntoView?.({ block: 'start' })
		abschnitt?.focus({ preventScroll: true })
		return
	}
	if (window.location.hash !== '#plus-test') {
		return
	}
	await nextTick()
	testRef.value?.scrollIntoView?.({ block: 'center' })
	testRef.value?.querySelector<HTMLElement>('button, a')?.focus()
}
onMounted(zumTestknopf)
watch(bereit, zumTestknopf)

async function hinweiseUmschalten(an: boolean): Promise<void> {
	if (hinweiseSchaltet.value) {
		return
	}
	hinweiseSchaltet.value = true
	try {
		stand.value = { ...stand.value, hinweise_an: await hinweiseSchalten(an) }
	} catch {
		meldung.value = { typ: 'error', text: fehlerText('') }
	} finally {
		hinweiseSchaltet.value = false
	}
}

const gesperrt = computed(() => laeuft.value !== null || !stand.value.sodium)
// „wird_geprueft“ steht als eigener Zustandskasten da (statt „abgelaufen“), nicht doppelt als Warnung
const hinweis = computed(() => (stand.value.hinweis && stand.value.hinweis !== 'wird_geprueft' ? hinweisText(stand.value.hinweis) : ''))
const schluesselFeld = computed(() => ['keine', 'test', 'abgelaufen', 'gesperrt', 'belegt'].includes(stand.value.zustand))

/** laufender Test wurde entfernt und lässt sich hier fortsetzen (Erik 18.12.) */
const testFortsetzbar = computed(() => {
	const bis = stand.value.test_fortsetzen_bis
	return typeof bis === 'string' && Date.parse(bis) > Date.parse(stand.value.jetzt)
})
/** Lizenzserver hat „test_verbraucht“ gemeldet: statt des Test-Knopfs „Plus kaufen“ */
const testGenutzt = computed(() => stand.value.test_genutzt === true && !testFortsetzbar.value)

const leadText = computed(() => {
	if (testFortsetzbar.value) {
		return t('mailarchiv', 'Plus is not active. Your free trial is paused. You can continue it here until {datum}.', { datum: datum(stand.value.test_fortsetzen_bis ?? null) })
	}
	if (testGenutzt.value) {
		return t('mailarchiv', 'Plus is not active. The free trial has already been used on this Nextcloud. You can buy Plus in our shop.')
	}
	return t('mailarchiv', 'Plus is not active. You can test it for 30 days for free, without payment details.')
})

const dialogText = computed(() => {
	const s = stand.value
	if (s.schluessel_art === 'T' && s.gueltig_bis !== null && Date.parse(s.gueltig_bis) > Date.parse(s.jetzt)) {
		return t('mailarchiv', 'Plus stops on this Nextcloud at once. Your data stays. You can continue your free trial here until {datum}. A trial can be paused at most 5 times.', { datum: datum(s.gueltig_bis) })
	}
	if (s.schluessel_art === 'T') {
		return t('mailarchiv', 'Plus stops on this Nextcloud at once. Your data stays.')
	}
	return t('mailarchiv', 'Plus stops on this Nextcloud at once. Your data stays. The key is released and can be used on another Nextcloud.')
})

const testText = computed(() => {
	const tage = tageBis(stand.value.gueltig_bis, stand.value.jetzt)
	return n('mailarchiv', 'The trial runs for %n more day (until {datum}).', 'The trial runs for %n more days (until {datum}).', tage, { datum: datum(stand.value.gueltig_bis) })
})

const kulanzText = computed(() => t('mailarchiv', 'Our license server has not been reachable since {zeit}. Plus keeps running unchanged until {frist}.', {
	zeit: datumZeit(stand.value.letzter_erfolg),
	frist: datum(stand.value.frist_bis),
}))

const endeText = computed((): string => {
	const s = stand.value
	if (s.grund) {
		return ablehnungText(s.grund)
	}
	if (s.hinweis === 'systemzeit') {
		return hinweisText('systemzeit')
	}
	if (s.art === 'test' && s.gueltig_bis !== null && Date.parse(s.gueltig_bis) <= Date.parse(s.jetzt)) {
		return t('mailarchiv', 'The free trial has ended.')
	}
	if (s.endet_am !== null && Date.parse(s.endet_am) <= Date.parse(s.jetzt)) {
		return t('mailarchiv', 'The subscription ended on {datum}.', { datum: datum(s.endet_am) })
	}
	return t('mailarchiv', 'Our license server could not be reached for 14 days, so Plus was paused. It starts again with the next successful check.')
})

const ERFOLG: Record<Aktion, () => string> = {
	speichern: () => t('mailarchiv', 'The key was saved.'),
	test: () => t('mailarchiv', 'Your free trial has started.'),
	pruefen: () => t('mailarchiv', 'The license was checked.'),
	umzug: () => t('mailarchiv', 'The license now belongs to this Nextcloud.'),
	entfernen: () => t('mailarchiv', 'The key was removed.'),
	inhalte: () => t('mailarchiv', 'The maintained content was updated.'),
}

const dialogKnoepfe = computed(() => [
	{ label: t('mailarchiv', 'Cancel'), callback: () => undefined },
	{ label: t('mailarchiv', 'Remove key'), variant: 'error' as const, callback: () => { ausfuehrenUnd('entfernen') } },
])

function speichern(): void {
	if (eingabe.value.trim() !== '') {
		ausfuehrenUnd('speichern')
	}
}

async function ausfuehrenUnd(aktion: Aktion): Promise<void> {
	if (laeuft.value !== null) {
		return
	}
	laeuft.value = aktion
	meldung.value = null
	const fortsetzen = aktion === 'test' && testFortsetzbar.value
	try {
		const ergebnis = await ausfuehren(aktion, aktion === 'speichern' ? eingabe.value : undefined)
		stand.value = ergebnis.stand
		plusAktualisieren(ergebnis.stand)
		if (ergebnis.fehler) {
			meldung.value = { typ: 'error', text: fehlerText(ergebnis.fehler) }
		} else if (ergebnis.abgelehnt) {
			meldung.value = { typ: 'warning', text: ablehnungText(ergebnis.abgelehnt) }
		} else {
			meldung.value = { typ: 'success', text: fortsetzen ? t('mailarchiv', 'Your free trial is running again.') : ERFOLG[aktion]() }
		}
		if (aktion === 'speichern' && !ergebnis.fehler) {
			eingabe.value = ''
		}
	} catch (e) {
		// Passwortabfrage abgebrochen: still; sonst keine Antwort der Nextcloud
		if (!(e instanceof PasswordConfirmationCancelledError)) {
			meldung.value = { typ: 'error', text: fehlerText('') }
		}
	} finally {
		laeuft.value = null
	}
	if (meldung.value !== null) {
		await nextTick()
		meldungRef.value?.focus()
	}
}
</script>

<style scoped>
.plus-seite {
	max-width: 900px;
}

.plus-seite__inhalte ul {
	margin: 4px 0 8px 20px;
	list-style: disc;
}

.plus-seite__lead {
	margin-block: calc(var(--default-grid-baseline) * 2);
}

.plus-seite__titel {
	font-size: 1.1em;
	font-weight: bold;
	margin-block: calc(var(--default-grid-baseline) * 4) calc(var(--default-grid-baseline) * 2);
}

.plus-seite__funktionen {
	list-style: none;
	padding: 0;
	margin: 0;
}

.plus-seite__funktionen li {
	display: flex;
	gap: calc(var(--default-grid-baseline) * 2);
	padding-block: calc(var(--default-grid-baseline) / 2);
	color: var(--color-text-maxcontrast);
}

.plus-seite__funktionen li.plus-seite__funktion--an {
	color: var(--color-main-text);
}

.plus-seite__marke {
	width: 1.2em;
	flex-shrink: 0;
	text-align: center;
}

.plus-seite__funktion--an .plus-seite__marke {
	color: var(--color-success-text);
	font-weight: bold;
}

/* eingeschränkt: Titel normal lesbar, Marke in Warnfarbe, Erklärung darunter */
.plus-seite__funktionen li.plus-seite__funktion--eingeschraenkt {
	color: var(--color-main-text);
}

.plus-seite__funktion--eingeschraenkt .plus-seite__marke {
	color: var(--color-warning-text);
	font-weight: bold;
}

.plus-seite__einschraenkung {
	display: block;
	color: var(--color-text-maxcontrast);
}

/* Sprungziel des Kurzstatus: Abstand zum Knopf der Navigation oben links, Fokus nur per Tastatur sichtbar */
.plus-abschnitt,
#plus-test {
	scroll-margin-top: calc(var(--default-clickable-area, 44px) + 8px);
}

.plus-abschnitt:focus {
	outline: none;
}

.plus-abschnitt:focus-visible {
	outline: 2px solid var(--color-main-text);
	outline-offset: -2px;
}

.plus-seite__knoepfe,
.plus-seite__links {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: calc(var(--default-grid-baseline) * 2) calc(var(--default-grid-baseline) * 4);
	margin-block: calc(var(--default-grid-baseline) * 3);
}

.plus-seite__formular {
	display: flex;
	flex-wrap: wrap;
	align-items: flex-start;
	gap: calc(var(--default-grid-baseline) * 2);
	margin-block: calc(var(--default-grid-baseline) * 4);
}

.plus-seite__eingabe {
	flex: 1 1 22em;
	max-width: 32em;
}

.plus-seite__eingabe :deep(input) {
	font-family: var(--font-face-monospace, monospace);
}

.plus-seite__im-test {
	max-width: 60em;
}

.plus-seite__hinweise {
	margin-top: calc(var(--default-grid-baseline) * 4);
}

.plus-seite__meldung:focus {
	outline: none;
}

.plus-seite__meldung:focus-visible {
	outline: 2px solid var(--color-main-text);
	outline-offset: 2px;
}

.plus-seite a {
	text-decoration: underline;
}

/* NcButton mit href (z. B. „Plus kaufen“) ist ein <a>, aber ein Knopf: ohne Unterstrich */
.plus-seite a.button-vue {
	text-decoration: none;
}

.plus-seite p {
	margin-block: var(--default-grid-baseline);
}
</style>
