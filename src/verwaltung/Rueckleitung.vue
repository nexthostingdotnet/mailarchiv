<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - Weiterleitungsadresse (Redirect-URI) dieser Nextcloud zum Kopieren, daneben der Link zur passenden Anleitung.
  - Ohne Anbieter: beide Anleitungen.
-->
<template>
	<div class="rueckleitung">
		<span class="rueckleitung__titel">{{ t('mailarchiv', 'Redirect URI for the app registration') }}</span>
		<div class="rueckleitung__zeile">
			<code class="rueckleitung__adresse">{{ adresse }}</code>
			<NcButton variant="secondary" size="small" @click="kopieren">
				<template #icon>
					<IconKopieren :size="18" />
				</template>
				{{ t('mailarchiv', 'Copy') }}
			</NcButton>
		</div>
		<span class="rueckleitung__links">
			<a v-if="anbieter !== 'microsoft'"
				:href="anleitung('google')"
				target="_blank"
				rel="noopener noreferrer">{{ t('mailarchiv', 'Guide: connect Gmail and Google Workspace') }} ↗</a>
			<a v-if="anbieter !== 'google'"
				:href="anleitung('microsoft')"
				target="_blank"
				rel="noopener noreferrer">{{ t('mailarchiv', 'Guide: connect Microsoft 365 and Outlook') }} ↗</a>
		</span>
	</div>
</template>

<script setup lang="ts">
import { showError, showSuccess } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import NcButton from '@nextcloud/vue/components/NcButton'
import IconKopieren from 'vue-material-design-icons/ContentCopy.vue'
import { anleitung } from './anleitung.ts'

const props = defineProps<{
	adresse: string
	anbieter?: 'google' | 'microsoft' | null
}>()

async function kopieren(): Promise<void> {
	try {
		await navigator.clipboard.writeText(props.adresse)
		showSuccess(t('mailarchiv', 'Redirect URI copied.'))
	} catch {
		showError(t('mailarchiv', 'Copying did not work. Please select the address and copy it by hand.'))
	}
}
</script>

<style scoped>
.rueckleitung {
	display: flex;
	flex-direction: column;
	gap: 4px;
}

.rueckleitung__titel {
	color: var(--color-text-maxcontrast);
}

.rueckleitung__zeile {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: 8px;
}

.rueckleitung__adresse {
	overflow-wrap: anywhere;
	user-select: all;
	padding: 2px 6px;
	border-radius: var(--border-radius);
	background: var(--color-background-dark);
}

.rueckleitung__links {
	display: flex;
	flex-wrap: wrap;
	gap: 4px 16px;
}

.rueckleitung__links a {
	color: var(--color-primary-element-text-dark, var(--color-primary-element));
	text-decoration: underline;
}
</style>
