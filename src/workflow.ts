// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
//
// Ablaufregel „Im Dateiarchiv ablegen“ auf der Flow-Seite (App workflowengine): Auswahl der Art als Web Component.
// Flow setzt das Attribut model-value und erwartet bei Änderung ein Ereignis update:model-value mit detail [wert].
// Die Regel selbst läuft serverseitig (lib/Datei/DateiOperation.php); leerer Wert = Art automatisch erkennen.
import { t } from '@nextcloud/l10n'
import { ARTEN, artName } from './dateien/arten.ts'

const ID = 'OCA\\MailArchiv\\Datei\\DateiOperation'
const ELEMENT = 'mailarchiv-datei-art'

class DateiArtAuswahl extends HTMLElement {

	static observedAttributes = ['model-value']
	private auswahl: HTMLSelectElement | null = null

	connectedCallback(): void {
		if (this.auswahl) {
			return
		}
		const label = document.createElement('label')
		label.style.display = 'flex'
		label.style.flexDirection = 'column'
		label.style.gap = '2px'
		const text = document.createElement('span')
		text.textContent = t('mailarchiv', 'Type in the file archive')
		const s = document.createElement('select')
		s.style.width = '100%'
		for (const wert of ['', ...ARTEN]) {
			const o = document.createElement('option')
			o.value = wert
			o.textContent = artName(wert === '' ? 'auto' : wert)
			s.appendChild(o)
		}
		s.value = this.getAttribute('model-value') ?? ''
		s.addEventListener('change', () => {
			this.dispatchEvent(new CustomEvent('update:model-value', { detail: [s.value], bubbles: true }))
		})
		label.append(text, s)
		this.appendChild(label)
		this.auswahl = s
	}

	attributeChangedCallback(_name: string, _alt: string | null, neu: string | null): void {
		if (this.auswahl) {
			this.auswahl.value = ARTEN.includes(neu as typeof ARTEN[number]) ? (neu as string) : ''
		}
	}

}

if (!customElements.get(ELEMENT)) {
	customElements.define(ELEMENT, DateiArtAuswahl)
}

const flow = (window as unknown as { OCA?: { WorkflowEngine?: { registerOperator?: (o: Record<string, unknown>) => void } } }).OCA?.WorkflowEngine
flow?.registerOperator?.({
	id: ID,
	color: '#0f6b5c',
	operation: '',
	element: ELEMENT,
})
