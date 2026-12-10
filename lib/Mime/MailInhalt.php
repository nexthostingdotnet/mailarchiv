<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Mime;

/**
 * Lesbare Sicht auf eine Mail für Anzeige und Index: Kopfdaten, Text, HTML, Anhänge.
 * Exchange-Journalberichte (X-MS-Exchange-Organization-Journal-Report) werden erkannt: Angezeigt und indiziert wird die
 * enthaltene Originalmail, die tatsächlichen Empfänger aus dem Bericht kommen als Umschlag-Adressen dazu.
 */
final class MailInhalt {
	public string $betreff = '';
	public ?int $datum = null;
	public ?string $messageId = null;
	/** @var array{name: string, adresse: string}|null */
	public ?array $von = null;
	/** @var list<array{name: string, adresse: string}> */
	public array $an = [];
	/** @var list<array{name: string, adresse: string}> */
	public array $cc = [];
	/** @var list<array{name: string, adresse: string}> */
	public array $bcc = [];
	/** @var list<string> */
	public array $umschlag = [];
	public string $text = '';
	public ?string $html = null;
	/** @var list<array{nr: int, name: string, typ: string, groesse: int, teil: MimeTeil}> */
	public array $anhaenge = [];
	/** @var array<string, MimeTeil> Content-ID → Teil (eingebettete Bilder) */
	public array $cid = [];
	public bool $journal = false;
	public MimeTeil $wurzel;

	private function __construct(MimeTeil $wurzel) {
		$this->wurzel = $wurzel;
	}

	/**
	 * @param bool $journalPostfach Journalberichte nur in Journal-Postfächern auspacken. In jedem anderen Postfach könnte
	 *                              sonst jeder Absender mit dem Journal-Kopf eine beliebige „innere“ Mail vorzeigen.
	 */
	public static function aus(MimeTeil $wurzel, bool $journalPostfach = false): self {
		$aussen = $wurzel;
		$journal = $journalPostfach && $aussen->kopfRoh('x-ms-exchange-organization-journal-report') !== null;
		$innen = null;
		$bericht = '';
		if ($journal) {
			foreach ($aussen->teile as $t) {
				if ($t->typ === 'message/rfc822' && $t->nachricht !== null && $innen === null) {
					$innen = $t->nachricht;
				} elseif ($t->typ === 'text/plain' && $bericht === '') {
					$bericht = $t->text();
				}
			}
		}
		$m = new self($innen ?? $aussen);
		$m->journal = $journal && $innen !== null;
		$k = $m->wurzel;
		$m->betreff = mb_substr($k->kopfText('subject') ?? '', 0, 500);
		$m->messageId = $k->kopfRoh('message-id') !== null ? trim((string)$k->kopfRoh('message-id')) : null;
		$m->datum = self::datum($k->kopfRoh('date'));
		$von = Adressen::lesen($k->kopfRoh('from'));
		$m->von = $von[0] ?? null;
		$m->an = Adressen::lesen(self::alle($k, 'to'));
		$m->cc = Adressen::lesen(self::alle($k, 'cc'));
		$m->bcc = Adressen::lesen(self::alle($k, 'bcc'));
		$umschlag = [];
		foreach (['delivered-to', 'x-original-to', 'envelope-to'] as $h) {
			foreach (Adressen::lesen(self::alle($aussen, $h)) as $a) {
				$umschlag[] = $a['adresse'];
			}
		}
		if ($m->journal) {
			foreach (preg_split('/\r?\n/', $bericht) ?: [] as $zeile) {
				if (preg_match('/^(Sender|From|To|Cc|Bcc|Recipient|On-Behalf-Of)\s*:\s*(.+)$/i', trim($zeile), $mm) === 1) {
					foreach (preg_split('/[,;]\s*/', $mm[2]) ?: [] as $teil) {
						// „Recipient: a@b, Expanded: liste@b“ → nur Adressen
						$teil = preg_replace('/^(Expanded|Forwarded)\s*:\s*/i', '', trim($teil)) ?? '';
						foreach (Adressen::lesen($teil) as $a) {
							$umschlag[] = $a['adresse'];
						}
					}
				}
			}
		}
		$m->umschlag = array_values(array_unique($umschlag));
		$m->sammeln($k);
		return $m;
	}

	private static function alle(MimeTeil $t, string $name): ?string {
		$w = $t->kopf[$name] ?? [];
		return $w === [] ? null : implode(', ', $w);
	}

	public static function datum(?string $roh): ?int {
		if ($roh === null) {
			return null;
		}
		$roh = trim(preg_replace('/\([^)]*\)/', '', $roh) ?? $roh);
		$t = strtotime($roh);
		return $t === false ? null : $t;
	}

	private function sammeln(MimeTeil $t): void {
		$textTeil = null;
		$htmlTeil = null;
		$nr = 0;
		$this->laufen($t, $textTeil, $htmlTeil, $nr);
		if ($textTeil !== null) {
			$this->text = $textTeil->text();
		}
		if ($htmlTeil !== null) {
			$this->html = $htmlTeil->text();
			if ($textTeil === null) {
				$this->text = HtmlReiniger::nurText($this->html);
			}
		}
	}

	private function laufen(MimeTeil $t, ?MimeTeil &$textTeil, ?MimeTeil &$htmlTeil, int &$nr): void {
		if ($t->teile !== []) {
			foreach ($t->teile as $u) {
				$this->laufen($u, $textTeil, $htmlTeil, $nr);
			}
			return;
		}
		$cid = $t->contentId();
		if ($cid !== null && str_starts_with($t->typ, 'image/')) {
			$this->cid[$cid] = $t;
		}
		$istText = $t->typ === 'text/plain' || $t->typ === 'text/html';
		if ($istText && $t->disposition !== 'attachment') {
			if ($t->typ === 'text/plain' && $textTeil === null) {
				$textTeil = $t;
				return;
			}
			if ($t->typ === 'text/html' && $htmlTeil === null) {
				$htmlTeil = $t;
				return;
			}
		}
		if ($t->istAnhang() || $istText) {
			if ($cid !== null && $t->disposition !== 'attachment' && str_starts_with($t->typ, 'image/')) {
				return;
			}
			$nr++;
			$name = $t->dateiname;
			if ($name === null || $name === '') {
				$name = $t->typ === 'message/rfc822' && $t->nachricht !== null
					? MimeLeser::dateiname(($t->nachricht->kopfText('subject') ?? 'mail') . '.eml')
					: 'anhang-' . $nr;
			}
			$this->anhaenge[] = ['nr' => $nr, 'name' => $name, 'typ' => $t->typ, 'groesse' => strlen($t->inhalt()), 'teil' => $t];
		}
	}

	/** @return list<string> alle Adressen mit Art für ma_adresse */
	public function adressenNachArt(): array {
		$aus = [];
		if ($this->von !== null) {
			$aus[] = 'von:' . $this->von['adresse'];
		}
		foreach (['an' => $this->an, 'cc' => $this->cc, 'bcc' => $this->bcc] as $art => $liste) {
			foreach ($liste as $a) {
				$aus[] = $art . ':' . $a['adresse'];
			}
		}
		foreach ($this->umschlag as $a) {
			$aus[] = 'umschlag:' . $a;
		}
		return array_values(array_unique($aus));
	}

	public function empfaengerKurz(): string {
		$l = array_map(fn (array $a): string => $a['adresse'], array_merge($this->an, $this->cc));
		return mb_substr(implode(', ', array_slice($l, 0, 10)), 0, 500);
	}
}
