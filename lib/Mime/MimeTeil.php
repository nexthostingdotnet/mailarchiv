<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Mime;

/**
 * Ein Teil einer MIME-Nachricht (auch die Nachricht selbst). Nur lesen, nie verändern: die archivierte Datei bleibt
 * unberührt, dieser Baum dient allein Anzeige und Index.
 */
final class MimeTeil {
	/** @var array<string, list<string>> Kopfzeilen (Name klein) → Rohwerte, entfaltet */
	public array $kopf = [];
	public string $typ = 'text/plain';
	/** @var array<string, string> */
	public array $param = [];
	public ?string $disposition = null;
	public ?string $dateiname = null;
	public string $koerper = '';
	/** @var list<MimeTeil> */
	public array $teile = [];
	public ?MimeTeil $nachricht = null;

	public function kopfRoh(string $name): ?string {
		return $this->kopf[strtolower($name)][0] ?? null;
	}

	public function kopfText(string $name): ?string {
		$r = $this->kopfRoh($name);
		return $r === null ? null : Zeichensatz::kopf($r);
	}

	/** Inhalt nach Transfer-Kodierung (Bytes). */
	public function inhalt(): string {
		$kod = strtolower(trim((string)$this->kopfRoh('content-transfer-encoding')));
		if ($kod === 'base64') {
			$sauber = preg_replace('/[^A-Za-z0-9+\/=]/', '', $this->koerper) ?? '';
			return base64_decode($sauber, false);
		}
		if ($kod === 'quoted-printable') {
			return quoted_printable_decode($this->koerper);
		}
		return $this->koerper;
	}

	/** Text in UTF-8 (nur für text/*). */
	public function text(): string {
		return Zeichensatz::utf8($this->inhalt(), $this->param['charset'] ?? null);
	}

	public function istAnhang(): bool {
		if ($this->disposition === 'attachment') {
			return true;
		}
		if ($this->teile !== []) {
			return false;
		}
		if ($this->typ === 'message/rfc822') {
			return true;
		}
		if ($this->dateiname !== null && $this->dateiname !== '' && !str_starts_with($this->typ, 'text/')) {
			return true;
		}
		return !str_starts_with($this->typ, 'text/') && !str_starts_with($this->typ, 'multipart/');
	}

	public function contentId(): ?string {
		$c = $this->kopfRoh('content-id');
		return $c === null ? null : trim($c, " \t<>");
	}
}
