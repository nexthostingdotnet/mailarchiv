<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Index;

/**
 * Text aus Anhängen für die Volltextsuche (Plus „anhang_volltext“): PDF (smalot/pdfparser), DOCX/XLSX/PPTX/ODT/ODS/ODP
 * (ZIP + XML), Text/CSV/HTML direkt. Kein OCR: gescannte PDFs bleiben unsuchbar.
 * Grenzen: Anhang höchstens 25 MB (PDF 10 MB), entpackte XML-Daten höchstens 50 MB, Text höchstens 2 MB.
 * Fehler und Grenzüberschreitungen geben null zurück (die Mail bleibt im Index, nur der Anhang fehlt).
 */
final class AnhangText {
	public const MAX = 26214400;
	public const MAX_PDF = 10485760;
	private const MAX_ENTPACKT = 52428800;
	private const MAX_TEXT = 2097152;

	public static function text(string $typ, string $name, string $inhalt, ?string $tmpOrdner = null): ?string {
		$groesse = strlen($inhalt);
		if ($groesse === 0 || $groesse > self::MAX) {
			return null;
		}
		$endung = strtolower(pathinfo($name, PATHINFO_EXTENSION));
		try {
			if ($typ === 'application/pdf' || $endung === 'pdf') {
				return $groesse > self::MAX_PDF ? null : self::pdf($inhalt);
			}
			$office = [
				'docx' => ['word/document.xml'],
				'xlsx' => ['xl/sharedStrings.xml'],
				'pptx' => ['ppt/slides/'],
				'odt' => ['content.xml'], 'ods' => ['content.xml'], 'odp' => ['content.xml'],
			];
			if (isset($office[$endung])) {
				return self::zipXml($inhalt, $office[$endung], $tmpOrdner);
			}
			if (str_starts_with($typ, 'text/') || in_array($endung, ['txt', 'csv', 'xml', 'json', 'md', 'htm', 'html'], true)) {
				$t = substr($inhalt, 0, self::MAX_TEXT);
				if ($typ === 'text/html' || in_array($endung, ['htm', 'html'], true)) {
					$t = \OCA\MailArchiv\Mime\HtmlReiniger::nurText($t);
				}
				return mb_scrub($t, 'UTF-8');
			}
		} catch (\Throwable) {
			return null;
		}
		return null;
	}

	private static function pdf(string $inhalt): ?string {
		if (!class_exists(\Smalot\PdfParser\Parser::class)) {
			return null;
		}
		$cfg = new \Smalot\PdfParser\Config();
		$cfg->setRetainImageContent(false);
		$cfg->setDecodeMemoryLimit(32 * 1024 * 1024);
		$parser = new \Smalot\PdfParser\Parser([], $cfg);
		$text = $parser->parseContent($inhalt)->getText();
		return mb_substr(mb_scrub($text, 'UTF-8'), 0, self::MAX_TEXT);
	}

	/** @param list<string> $teile */
	private static function zipXml(string $inhalt, array $teile, ?string $tmpOrdner): ?string {
		$tmp = tempnam($tmpOrdner ?? sys_get_temp_dir(), 'ma-zip');
		if ($tmp === false) {
			return null;
		}
		try {
			file_put_contents($tmp, $inhalt);
			$zip = new \ZipArchive();
			if ($zip->open($tmp, \ZipArchive::RDONLY) !== true) {
				return null;
			}
			$text = '';
			$entpackt = 0;
			for ($i = 0; $i < $zip->numFiles && $i < 2000; $i++) {
				$st = $zip->statIndex($i);
				if ($st === false) {
					continue;
				}
				$name = $st['name'];
				$passt = false;
				foreach ($teile as $t) {
					if ($name === $t || (str_ends_with($t, '/') && str_starts_with($name, $t) && str_ends_with($name, '.xml'))) {
						$passt = true;
					}
				}
				if (!$passt) {
					continue;
				}
				$entpackt += $st['size'];
				if ($entpackt > self::MAX_ENTPACKT) {
					break;
				}
				$xml = $zip->getFromIndex($i);
				if (!is_string($xml)) {
					continue;
				}
				$xml = preg_replace('/<\/(w:p|text:p|a:p|si|text:h)>/', "\n", $xml) ?? $xml;
				$text .= ' ' . html_entity_decode(strip_tags(preg_replace('/<[^>]+>/', ' ', $xml) ?? ''), ENT_QUOTES | ENT_XML1, 'UTF-8');
				if (strlen($text) > self::MAX_TEXT) {
					break;
				}
			}
			$zip->close();
			return mb_scrub(substr($text, 0, self::MAX_TEXT), 'UTF-8');
		} finally {
			@unlink($tmp);
		}
	}
}
