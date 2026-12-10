// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Einstieg für die Hauptseite der App (Archiv für Nutzer).
import { createApp } from 'vue'
import App from './App.vue'

const ziel = document.getElementById('mailarchiv')
if (ziel) {
	createApp(App).mount(ziel)
}
