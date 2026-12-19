<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - Kurzer Hinweis neben einer Aktion, die Plus braucht. Der Server prüft das ohnehin selbst.
-->
<template>
	<span class="plus-hinweis">
		<span>{{ t('mailarchiv', 'Needs Plus ({funktion}).', { funktion: plusName(funktion) }) }}</span>
		<PlusTestZeile class="plus-hinweis__test" />
	</span>
</template>

<script setup lang="ts">
import { t } from '@nextcloud/l10n'
import PlusTestZeile from '../lizenz/PlusTestZeile.vue'
import { plusName } from '../texte.ts'

defineProps<{ funktion: string }>()
</script>

<style scoped>
.plus-hinweis {
	color: var(--color-text-maxcontrast);
	font-style: italic;
}

.plus-hinweis__test {
	margin-inline-start: 8px;
	font-style: normal;
}
</style>
