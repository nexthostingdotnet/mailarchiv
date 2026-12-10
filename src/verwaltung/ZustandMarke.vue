<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - Zustand eines Postfachs als Text mit Farbe (Farbe nie allein: der Text sagt dasselbe).
-->
<template>
	<span class="zustand" :class="'zustand--' + zustand">{{ text }}</span>
</template>

<script setup lang="ts">
import { t } from '@nextcloud/l10n'
import { computed } from 'vue'

const props = defineProps<{ zustand: string }>()

const text = computed(() => ({
	aktiv: t('mailarchiv', 'active'),
	pausiert: t('mailarchiv', 'paused'),
	pausiert_lizenz: t('mailarchiv', 'paused (plan)'),
	stillgelegt: t('mailarchiv', 'shut down'),
	fehler: t('mailarchiv', 'error'),
} as Record<string, string>)[props.zustand] ?? props.zustand)
</script>

<style scoped>
.zustand {
	display: inline-block;
	padding: 0 8px;
	border-radius: var(--border-radius-pill);
	background: var(--color-background-dark);
}

.zustand--aktiv {
	background: var(--color-success);
	color: var(--color-success-text);
}

.zustand--fehler {
	background: var(--color-error);
	color: var(--color-error-text);
}

.zustand--pausiert_lizenz {
	background: var(--color-warning);
	color: var(--color-warning-text);
}
</style>
