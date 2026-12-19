<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
  - Lizenzpaket 1.4.0 – erzeugt aus pakete/lizenz/ui/PlusTestZeile.vue, nicht hier ändern (node ops/lizenz-kopieren.mjs)
  -
  - Zweiter Teil jedes Plus-Hinweises an einer gesperrten Stelle (Beschluss Reichweite 19.12., 1.4): nach dem Nutzen
  - (steht in der App) der kostenlose Test. Admins bekommen den Link auf den Testknopf der Plus-Seite (#plus-test),
  - alle anderen die Bitte an die Administration. Ist ein Schlüssel da oder lief hier schon ein Test: wie bisher nur
  - „Learn more about Plus“ (Admins). ohne-test: Funktion ist im Test nicht enthalten (E-Rechnung, Prüfdienst).
-->
<template>
	<span class="nh-plus-test" data-test="plus-test-zeile">
		<template v-if="ohneTest">
			<span>{{ t('mailarchiv', 'It is not included in the trial.') }}</span>
			<a v-if="admin" :href="plusSeite">{{ t('mailarchiv', 'Learn more about Plus') }}</a>
		</template>
		<template v-else-if="testMoeglich">
			<template v-if="admin">
				<span>{{ t('mailarchiv', 'You can try Plus free for 30 days.') }}</span>
				<a :href="plusSeite + '#plus-test'" data-test="plus-test-link">{{ t('mailarchiv', 'Try now') }}</a>
			</template>
			<span v-else>{{ t('mailarchiv', 'Ask your administrator to try Plus free for 30 days.') }}</span>
		</template>
		<a v-else-if="admin" :href="plusSeite">{{ t('mailarchiv', 'Learn more about Plus') }}</a>
		<span v-else>{{ t('mailarchiv', 'Your administrator can activate Plus.') }}</span>
	</span>
</template>

<script setup lang="ts">
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { usePlus } from './usePlus.ts'

defineProps<{
	/** Die Funktion ist im kostenlosen Test nicht enthalten (kein Testangebot an dieser Stelle). */
	ohneTest?: boolean
}>()

const { admin, testMoeglich } = usePlus()
const plusSeite = generateUrl('/settings/admin/mailarchiv')
</script>

<style scoped>
.nh-plus-test {
	display: inline-flex;
	flex-wrap: wrap;
	gap: 4px 8px;
}

.nh-plus-test a {
	text-decoration: underline;
}
</style>
