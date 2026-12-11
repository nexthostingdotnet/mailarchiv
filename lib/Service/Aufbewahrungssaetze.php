<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Service;

use OCA\MailArchiv\Lizenz\Inhalte;
use OCP\IL10N;

/**
 * Vorschlagssätze für Aufbewahrungsklassen. Eingebaut ist Deutschland (Frist::VORSCHLAG_DE). Mit Plus „fristen“
 * kommen gepflegte Sätze vom Lizenzserver dazu (Inhaltspaket „aufbewahrung“, SCHNITTSTELLE 3.15: heute DE, AT, CH),
 * jeweils mit Rechtsgrundlage und Stand. Ohne Plus oder ohne gültiges Paket bleibt es beim eingebauten Satz;
 * angelegte Klassen bleiben immer, wie sie sind.
 *
 * @psalm-type Satzklasse = array{system: string, monate: int, beginn: string, grundlage: string, name: string, name_en: string}
 * @psalm-type Satz = array{land: string, name: string, klassen: list<Satzklasse>}
 */
class Aufbewahrungssaetze {
	public const PAKET = 'aufbewahrung';
	private const SPRACHEN = ['de', 'en', 'pl', 'fr', 'it', 'es', 'nl', 'da'];

	/** @var array<array-key, mixed>|false|null */
	private array|false|null $paket = null;

	public function __construct(
		private IL10N $l,
		private ?Inhalte $inhalte = null,
	) {
	}

	/**
	 * Strenge Form des Pakets: {hinweis: {sprache: text}, saetze: {land: {name: {…}, klassen: [{system, monate, beginn,
	 * grundlage, name: {…}}]}}}. Klassen-Kennungen beginnen mit dem Land, Fristen 1–600 Monate.
	 *
	 * @param array<array-key, mixed> $inhalt
	 */
	public static function inhaltGueltig(array $inhalt): bool {
		if (array_keys($inhalt) !== ['hinweis', 'saetze'] || !self::texte($inhalt['hinweis'], 400)
			|| !is_array($inhalt['saetze']) || $inhalt['saetze'] === [] || array_is_list($inhalt['saetze']) || count($inhalt['saetze']) > 40) {
			return false;
		}
		foreach ($inhalt['saetze'] as $land => $satz) {
			if (!is_string($land) || preg_match('/^[a-z]{2}$/D', $land) !== 1 || !is_array($satz) || array_keys($satz) !== ['name', 'klassen']
				|| !self::texte($satz['name'], 100) || !is_array($satz['klassen']) || !array_is_list($satz['klassen'])
				|| $satz['klassen'] === [] || count($satz['klassen']) > 20) {
				return false;
			}
			$gesehen = [];
			foreach ($satz['klassen'] as $k) {
				if (!is_array($k) || array_keys($k) !== ['system', 'monate', 'beginn', 'grundlage', 'name']
					|| !is_string($k['system']) || preg_match('/^' . $land . '_[a-z0-9_]{1,20}$/D', $k['system']) !== 1 || isset($gesehen[$k['system']])
					|| !is_int($k['monate']) || $k['monate'] < 1 || $k['monate'] > 600
					|| !in_array($k['beginn'], ['jahresende', 'maildatum'], true)
					|| !is_string($k['grundlage']) || !self::text($k['grundlage'], 200)
					|| !self::texte($k['name'], 128)) {
					return false;
				}
				$gesehen[$k['system']] = true;
			}
		}
		return true;
	}

	/**
	 * Alle Sätze in der Sprache der Nutzerin, eingebauter Satz zuerst (ersetzt durch den gepflegten DE-Satz, wenn es
	 * ihn gibt).
	 *
	 * @return array{saetze: list<Satz>, hinweis: ?string, quelle: string}
	 */
	public function liste(): array {
		$p = $this->laden();
		$eingebaut = ['land' => 'de', 'name' => $this->l->t('Germany'), 'klassen' => array_map(fn (array $v): array => [
			'system' => $v['system'], 'monate' => $v['monate'], 'beginn' => $v['beginn'], 'grundlage' => '§ 257 HGB, § 147 AO',
			'name' => $this->l->t($v['name']), 'name_en' => $v['name'],
		], Frist::VORSCHLAG_DE)];
		if ($p === false) {
			return ['saetze' => [$eingebaut], 'hinweis' => null, 'quelle' => 'app'];
		}
		$saetze = [];
		/** @var array<string, array{name: array<string, string>, klassen: list<array{system: string, monate: int, beginn: string, grundlage: string, name: array<string, string>}>}> $roh */
		$roh = $p['saetze'];
		foreach ($roh as $land => $s) {
			$saetze[] = ['land' => $land, 'name' => $this->waehle($s['name']), 'klassen' => array_map(fn (array $k): array => [
				'system' => $k['system'], 'monate' => $k['monate'], 'beginn' => $k['beginn'], 'grundlage' => $k['grundlage'],
				'name' => $this->waehle($k['name']), 'name_en' => $k['name']['en'] ?? $this->waehle($k['name']),
			], $s['klassen'])];
		}
		if (!in_array('de', array_column($saetze, 'land'), true)) {
			array_unshift($saetze, $eingebaut);
		}
		/** @var array<string, string> $hinweis */
		$hinweis = $p['hinweis'];
		return ['saetze' => $saetze, 'hinweis' => $this->waehle($hinweis), 'quelle' => 'plus'];
	}

	/**
	 * Anzeigename einer Vorschlagsklasse (gespeichert mit englischem Namen) in der Sprache der Nutzerin, solange
	 * niemand sie umbenannt hat; sonst null.
	 */
	public function anzeigeName(?string $system, string $gespeichert): ?string {
		if ($system === null) {
			return null;
		}
		foreach ($this->liste()['saetze'] as $s) {
			foreach ($s['klassen'] as $k) {
				if ($k['system'] === $system && $k['name_en'] === $gespeichert) {
					return $k['name'];
				}
			}
		}
		return null;
	}

	/** @return array<array-key, mixed>|false */
	private function laden(): array|false {
		if ($this->paket === null) {
			$this->paket = false;
			try {
				$inhalt = $this->inhalte?->aktuell(self::PAKET);
			} catch (\Throwable) {
				$inhalt = null;
			}
			if (is_array($inhalt) && self::inhaltGueltig($inhalt)) {
				$this->paket = $inhalt;
			}
		}
		return $this->paket;
	}

	/** @param array<string, string> $texte */
	private function waehle(array $texte): string {
		$sprache = strtolower(substr($this->l->getLanguageCode(), 0, 2));
		return $texte[$sprache] ?? $texte['en'] ?? (string)reset($texte);
	}

	private static function texte(mixed $t, int $max): bool {
		if (!is_array($t) || !isset($t['en']) || count($t) > count(self::SPRACHEN)) {
			return false;
		}
		foreach ($t as $sprache => $text) {
			if (!in_array($sprache, self::SPRACHEN, true) || !is_string($text) || !self::text($text, $max)) {
				return false;
			}
		}
		return true;
	}

	private static function text(string $t, int $max): bool {
		return $t !== '' && mb_strlen($t) <= $max && preg_match('/[\x00-\x1F\x7F<>]/u', $t) !== 1 && mb_check_encoding($t, 'UTF-8');
	}
}
