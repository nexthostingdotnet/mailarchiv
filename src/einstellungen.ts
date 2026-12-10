// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
import { createApp } from 'vue'
import Einstellungen from './Einstellungen.vue'

const ziel = document.getElementById('mailarchiv-einstellungen')
if (ziel) {
	createApp(Einstellungen).mount(ziel)
}
