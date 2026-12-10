<!--
  - SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
  - SPDX-License-Identifier: AGPL-3.0-or-later
  -
  - Eine archivierte Mail lesen. HTML kommt bereits gereinigt vom Server und wird zusätzlich in einem iframe ohne
  - Rechte angezeigt (sandbox ohne allow-scripts/allow-same-origin, eigene CSP im Dokument): kein Skript, kein
  - Nachladen von außen, kein Zugriff auf die Nextcloud-Sitzung.
-->
<template>
	<article class="mail-ansicht" :aria-labelledby="'betreff-' + mail.id">
		<header class="mail-ansicht__kopf">
			<h2 :id="'betreff-' + mail.id" class="mail-ansicht__betreff">
				{{ mail.betreff || t('mailarchiv', '(no subject)') }}
			</h2>
			<dl class="mail-ansicht__daten">
				<dt>{{ t('mailarchiv', 'From') }}</dt>
				<dd>{{ adressen(mail.von ? [mail.von] : []) }}</dd>
				<dt>{{ t('mailarchiv', 'To') }}</dt>
				<dd>{{ adressen(mail.an) }}</dd>
				<template v-if="mail.cc.length">
					<dt>{{ t('mailarchiv', 'Cc') }}</dt>
					<dd>{{ adressen(mail.cc) }}</dd>
				</template>
				<template v-if="mail.bcc.length">
					<dt>{{ t('mailarchiv', 'Bcc') }}</dt>
					<dd>{{ adressen(mail.bcc) }}</dd>
				</template>
				<dt>{{ t('mailarchiv', 'Date') }}</dt>
				<dd>{{ datumZeit(mail.datum) }}</dd>
				<dt>{{ t('mailarchiv', 'Archived') }}</dt>
				<dd>{{ datumZeit(mail.archiviert_am) }}</dd>
				<dt>{{ t('mailarchiv', 'Retention until') }}</dt>
				<dd>
					{{ mail.frist_bis ? datum(mail.frist_bis) : t('mailarchiv', 'no deletion planned') }}
					<span v-if="mail.halt" class="mail-ansicht__marke">{{ t('mailarchiv', 'Legal hold') }}</span>
				</dd>
				<template v-if="mail.postfaecher && mail.postfaecher.length">
					<dt>{{ t('mailarchiv', 'Mailbox') }}</dt>
					<dd>{{ mail.postfaecher.map(p => p.name).join(', ') }}</dd>
				</template>
				<template v-if="mail.journal && mail.umschlag.length">
					<dt>{{ t('mailarchiv', 'Envelope recipients') }}</dt>
					<dd>{{ mail.umschlag.join(', ') }}</dd>
				</template>
			</dl>
			<div class="mail-ansicht__aktionen">
				<slot name="aktionen" />
			</div>
		</header>

		<NcNoteCard v-if="mail.importiert" type="warning">
			{{ t('mailarchiv', 'Imported from a file. Sender and date come from the file and were not confirmed by a mail server.') }}
		</NcNoteCard>
		<NcNoteCard v-if="mail.zu_gross" type="info">
			{{ t('mailarchiv', 'This mail is very large. Only the original file can be downloaded.') }}
		</NcNoteCard>
		<NcNoteCard v-else-if="mail.blockiert > 0" type="info">
			{{ n('mailarchiv', '%n external image was blocked to protect your privacy.', '%n external images were blocked to protect your privacy.', mail.blockiert) }}
		</NcNoteCard>

		<div v-if="mail.anhaenge.length" class="mail-ansicht__anhaenge">
			<h3>{{ n('mailarchiv', '%n attachment', '%n attachments', mail.anhaenge.length) }}</h3>
			<ul>
				<li v-for="a in mail.anhaenge" :key="a.nr">
					<a :href="anhangUrl(a.nr)" download>
						{{ a.name || t('mailarchiv', 'Attachment {nr}', { nr: a.nr }) }}
					</a>
					<span class="mail-ansicht__klein">{{ groesse(a.groesse) }}</span>
				</li>
			</ul>
		</div>

		<div class="mail-ansicht__inhalt">
			<div v-if="mail.html"
				class="mail-ansicht__umschalter"
				role="group"
				:aria-label="t('mailarchiv', 'Display')">
				<NcCheckboxRadioSwitch v-model="alsText" type="switch">
					{{ t('mailarchiv', 'Show as plain text') }}
				</NcCheckboxRadioSwitch>
			</div>
			<iframe v-if="mail.html && !alsText"
				class="mail-ansicht__rahmen"
				sandbox=""
				referrerpolicy="no-referrer"
				:title="t('mailarchiv', 'Mail content')"
				:srcdoc="mail.html" />
			<pre v-else class="mail-ansicht__text">{{ mail.text || t('mailarchiv', '(no text content)') }}</pre>
		</div>

		<details class="mail-ansicht__technik">
			<summary>{{ t('mailarchiv', 'Technical details') }}</summary>
			<dl class="mail-ansicht__daten">
				<dt>SHA-256</dt>
				<dd class="mail-ansicht__mono">
					{{ mail.sha256 }}
				</dd>
				<dt>{{ t('mailarchiv', 'Size') }}</dt>
				<dd>{{ groesse(mail.groesse) }}</dd>
				<template v-if="mail.message_id">
					<dt>Message-ID</dt>
					<dd class="mail-ansicht__mono">
						{{ mail.message_id }}
					</dd>
				</template>
			</dl>
			<table class="mail-ansicht__kopfzeilen">
				<caption class="hidden-visually">
					{{ t('mailarchiv', 'Header lines') }}
				</caption>
				<tbody>
					<tr v-for="(k, i) in mail.kopfzeilen" :key="i">
						<th scope="row">
							{{ k.name }}
						</th>
						<td>{{ k.wert }}</td>
					</tr>
				</tbody>
			</table>
		</details>
	</article>
</template>

<script setup lang="ts">
import type { Adresse, MailVoll } from '../api.ts'

import { n, t } from '@nextcloud/l10n'
import { ref, watch } from 'vue'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { datum, datumZeit, groesse } from '../texte.ts'

const props = defineProps<{
	mail: MailVoll
	anhangUrl: (nr: number) => string
}>()

const alsText = ref(false)
watch(() => props.mail.id, () => {
	alsText.value = false
})

function adressen(liste: Adresse[]): string {
	if (liste.length === 0) {
		return '–'
	}
	return liste.map(a => (a.name ? a.name + ' <' + a.adresse + '>' : a.adresse)).join(', ')
}
</script>

<style scoped>
.mail-ansicht {
	display: flex;
	flex-direction: column;
	gap: 12px;
	padding: 12px 16px 24px;
	min-width: 0;
}

.mail-ansicht__betreff {
	margin: 0 0 8px;
	font-size: 1.4em;
	overflow-wrap: anywhere;
}

.mail-ansicht__daten {
	display: grid;
	grid-template-columns: max-content 1fr;
	gap: 2px 12px;
	margin: 0;
}

.mail-ansicht__daten dt {
	color: var(--color-text-maxcontrast);
}

.mail-ansicht__daten dd {
	margin: 0;
	overflow-wrap: anywhere;
}

.mail-ansicht__marke {
	margin-inline-start: 8px;
	padding: 0 6px;
	border-radius: var(--border-radius-pill);
	background: var(--color-warning);
	color: var(--color-warning-text);
}

.mail-ansicht__aktionen {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
	margin-top: 12px;
}

.mail-ansicht__anhaenge h3 {
	font-size: 1em;
	margin: 0 0 4px;
}

.mail-ansicht__anhaenge ul {
	display: flex;
	flex-wrap: wrap;
	gap: 4px 16px;
}

.mail-ansicht__anhaenge a {
	text-decoration: underline;
}

.mail-ansicht__klein {
	margin-inline-start: 4px;
	color: var(--color-text-maxcontrast);
}

.mail-ansicht__rahmen {
	width: 100%;
	min-height: 60vh;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
	/* Mails sind fast immer für hellen Hintergrund gestaltet */
	background: #fff;
}

.mail-ansicht__text {
	white-space: pre-wrap;
	overflow-wrap: anywhere;
	font-family: var(--font-face);
	margin: 0;
}

.mail-ansicht__technik summary {
	cursor: pointer;
	color: var(--color-text-maxcontrast);
}

.mail-ansicht__mono {
	font-family: monospace;
}

.mail-ansicht__kopfzeilen {
	margin-top: 8px;
	font-size: 0.9em;
	width: 100%;
}

.mail-ansicht__kopfzeilen th {
	text-align: start;
	vertical-align: top;
	padding-inline-end: 12px;
	color: var(--color-text-maxcontrast);
	white-space: nowrap;
}

.mail-ansicht__kopfzeilen td {
	overflow-wrap: anywhere;
}
</style>
