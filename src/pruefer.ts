// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Einstieg für den Prüferzugang (öffentliche Seite /apps/mailarchiv/p/{token}).
import { createApp } from 'vue'
import PrueferApp from './PrueferApp.vue'

const ziel = document.getElementById('mailarchiv-pruefer')
if (ziel) {
	createApp(PrueferApp).mount(ziel)
}
