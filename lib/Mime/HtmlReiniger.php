<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Mime;

/**
 * Bereinigt HTML-Mails für die Anzeige (Positivliste für Elemente und Attribute). Erste von drei Schutzschichten:
 * danach zeigt die Oberfläche das Ergebnis in einem <iframe sandbox> ohne Skripte, und das Dokument trägt eine eigene
 * CSP (default-src 'none'; Bilder nur data:). Externe Inhalte (Bilder, Schriften, Stylesheets, Zählpixel) werden nie
 * geladen; eingebettete Bilder (cid:) werden als data:-Adresse eingesetzt, wenn die Mail sie mitbringt.
 */
final class HtmlReiniger {
	private const ELEMENTE = ['a', 'abbr', 'address', 'b', 'big', 'blockquote', 'br', 'caption', 'center', 'cite', 'code', 'col', 'colgroup',
		'dd', 'del', 'div', 'dl', 'dt', 'em', 'font', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'hr', 'i', 'img', 'ins', 'kbd', 'li', 'mark', 'ol', 'p',
		'pre', 'q', 's', 'samp', 'small', 'span', 'strike', 'strong', 'sub', 'sup', 'table', 'tbody', 'td', 'tfoot', 'th', 'thead', 'tr', 'tt',
		'u', 'ul', 'style', 'section', 'article', 'header', 'footer', 'main', 'figure', 'figcaption'];
	/** Elemente, die samt Inhalt verschwinden */
	private const WEG = ['script', 'noscript', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'form', 'input', 'button', 'select',
		'textarea', 'link', 'meta', 'base', 'svg', 'math', 'title', 'head', 'template', 'audio', 'video', 'source', 'track', 'canvas', 'portal',
		'xml', 'param', 'dialog'];
	/** HTML5-Leerelemente aus WEG, die der HTML-4-Parser von libxml nicht als leer kennt */
	private const LEER5 = ['embed', 'source', 'track'];
	private const ATTRIBUTE = ['align', 'alt', 'bgcolor', 'border', 'cellpadding', 'cellspacing', 'color', 'colspan', 'dir', 'face', 'height',
		'href', 'lang', 'rowspan', 'size', 'src', 'style', 'title', 'valign', 'width', 'class', 'start', 'type', 'span', 'nowrap'];

	public const CSP = "default-src 'none'; style-src 'unsafe-inline'; img-src data:; font-src data:; form-action 'none'; base-uri 'none'";

	/**
	 * @param callable(string): ?string $cidAufloesen Content-ID → data:-Adresse oder null
	 * @return array{html: string, blockiert: int}
	 */
	public static function reinigen(string $html, callable $cidAufloesen): array {
		$blockiert = 0;
		if (trim($html) === '') {
			return ['html' => self::dokument(''), 'blockiert' => 0];
		}
		$doc = new \DOMDocument();
		$alt = libxml_use_internal_errors(true);
		$doc->loadHTML('<?xml encoding="UTF-8"><html><body>' . self::nurKoerper($html) . '</body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_HTML_NODEFDTD | LIBXML_COMPACT);
		libxml_clear_errors();
		libxml_use_internal_errors($alt);
		$body = $doc->getElementsByTagName('body')->item(0);
		if ($body === null) {
			return ['html' => self::dokument(htmlspecialchars(self::nurText($html))), 'blockiert' => 0];
		}
		self::knoten($body, $cidAufloesen, $blockiert);
		$innen = '';
		foreach (iterator_to_array($body->childNodes) as $k) {
			$innen .= (string)$doc->saveHTML($k);
		}
		return ['html' => self::dokument($innen), 'blockiert' => $blockiert];
	}

	private static function nurKoerper(string $html): string {
		// Kopfbereich (mit <style>) behalten, aber in den Körper ziehen; DOCTYPE/Kommentare weg
		$html = preg_replace('/<!DOCTYPE[^>]*>/i', '', $html) ?? $html;
		$html = preg_replace('/<\?xml[^>]*>/i', '', $html) ?? $html;
		return $html;
	}

	/** @param callable(string): ?string $cid */
	private static function knoten(\DOMNode $n, callable $cid, int &$blockiert): void {
		/** @var list<\DOMNode> $kinder */
		$kinder = iterator_to_array($n->childNodes);
		foreach ($kinder as $k) {
			if ($k instanceof \DOMComment || $k instanceof \DOMProcessingInstruction || $k instanceof \DOMCdataSection) {
				$n->removeChild($k);
				continue;
			}
			if (!$k instanceof \DOMElement) {
				continue;
			}
			$tag = strtolower($k->tagName);
			if (in_array($tag, self::WEG, true)) {
				if ($tag === 'link' || $tag === 'iframe' || $tag === 'object' || $tag === 'embed' || $tag === 'video' || $tag === 'audio') {
					$blockiert++;
				}
				if (in_array($tag, self::LEER5, true)) {
					// libxml kennt diese HTML5-Leerelemente nicht und hängt den folgenden Mailtext als Kinder an:
					// den Text bereinigt behalten, nur das Element entfernen
					self::knoten($k, $cid, $blockiert);
					while ($k->firstChild !== null) {
						$n->insertBefore($k->firstChild, $k);
					}
				}
				$n->removeChild($k);
				continue;
			}
			if (!in_array($tag, self::ELEMENTE, true)) {
				// unbekanntes Element (html, body, o:p, …): Inhalt behalten, Hülle weg
				self::knoten($k, $cid, $blockiert);
				while ($k->firstChild !== null) {
					$n->insertBefore($k->firstChild, $k);
				}
				$n->removeChild($k);
				continue;
			}
			if ($tag === 'style') {
				$css = self::css($k->textContent, $blockiert);
				while ($k->firstChild !== null) {
					$k->removeChild($k->firstChild);
				}
				$k->appendChild(new \DOMText($css));
				foreach (self::attributListe($k) as $a) {
					$k->removeAttributeNode($a);
				}
				continue;
			}
			self::attribute($k, $tag, $cid, $blockiert);
			self::knoten($k, $cid, $blockiert);
		}
	}

	/** @return list<\DOMAttr> */
	private static function attributListe(\DOMElement $e): array {
		$aus = [];
		foreach ($e->attributes ?? [] as $a) {
			if ($a instanceof \DOMAttr) {
				$aus[] = $a;
			}
		}
		return $aus;
	}

	/** @param callable(string): ?string $cid */
	private static function attribute(\DOMElement $e, string $tag, callable $cid, int &$blockiert): void {
		foreach (self::attributListe($e) as $a) {
			$name = strtolower($a->name);
			$wert = $a->value;
			if (!in_array($name, self::ATTRIBUTE, true)) {
				$e->removeAttributeNode($a);
				continue;
			}
			if ($name === 'style') {
				$e->setAttribute('style', self::css($wert, $blockiert));
			} elseif ($name === 'href') {
				$w = trim($wert);
				if (preg_match('#^(https?:|mailto:)#i', $w) !== 1) {
					$e->removeAttribute('href');
				}
			} elseif ($name === 'src') {
				$w = trim($wert);
				$neu = null;
				if ($tag === 'img' && preg_match('#^cid:(.+)$#i', $w, $m) === 1) {
					$neu = $cid(trim(rawurldecode($m[1]), '<>'));
				} elseif ($tag === 'img' && preg_match('#^data:image/(png|gif|jpe?g|webp|bmp);base64,[A-Za-z0-9+/=\s]+$#i', $w) === 1) {
					$neu = $w;
				}
				if ($neu === null) {
					$blockiert++;
					$e->removeAttribute('src');
					if ($tag === 'img') {
						$e->setAttribute('alt', '[' . ($e->getAttribute('alt') !== '' ? mb_substr($e->getAttribute('alt'), 0, 80) . ' – ' : '') . 'external image blocked]');
						$e->setAttribute('data-blockiert', '1');
					}
				} else {
					$e->setAttribute('src', $neu);
				}
			} elseif (in_array($name, ['bgcolor', 'color'], true) && preg_match('/^#?[0-9a-z]{1,20}$/i', trim($wert)) !== 1) {
				$e->removeAttribute($name);
			}
		}
		if ($e->hasAttribute('background')) {
			$e->removeAttribute('background');
		}
		// Erst nach der Schleife: ein target/rel der Mail hinter href würde sonst samt unserem Wert wieder entfernt
		if ($e->hasAttribute('href')) {
			// Links sind sichtbar, öffnen sich aber nicht (Rahmen ohne allow-popups); Ziel als Titel zeigen
			$e->setAttribute('title', mb_substr(trim($e->getAttribute('href')), 0, 500));
			$e->setAttribute('rel', 'noopener noreferrer nofollow');
			$e->setAttribute('target', '_blank');
		}
	}

	/** CSS entschärfen: keine externen Adressen, kein @import, keine Ausdrücke, kein festes Überlagern der Seite. */
	public static function css(string $css, int &$blockiert): string {
		$vorher = $css;
		$css = preg_replace('#/\*.*?\*/#s', '', $css) ?? '';
		// CSS-Escapes auflösen, sonst gehen u\rl( oder \75 rl( an den Prüfungen unten vorbei
		$css = preg_replace_callback('/\\\\(?:([0-9a-fA-F]{1,6})[ \t\r\n\f]?|(.))/s', static function (array $m): string {
			if (isset($m[2]) && $m[2] !== '') {
				return $m[2];
			}
			$c = (int)hexdec($m[1]);
			return ($c === 0 || $c > 0x10FFFF || ($c >= 0xD800 && $c <= 0xDFFF)) ? "\u{FFFD}" : (string)mb_chr($c, 'UTF-8');
		}, $css) ?? '';
		// image-set() lädt auch Adressen in bloßen Anführungszeichen (ohne url())
		$css = preg_replace_callback('/(?:-webkit-)?image-set\s*\((?:[^()]|\([^()]*\))*\)?/i', static function () use (&$blockiert): string {
			$blockiert++;
			return 'none';
		}, $css) ?? '';
		// Bis nichts mehr zu entfernen ist: „@im@import a;port …“ ergäbe nach einem Durchgang wieder @import (Sicherheit-6
		// Nr. 151). Jeder Durchgang kürzt den Text, die Schleife endet also.
		do {
			$vorDurchgang = $css;
			$css = preg_replace('/@import[^;]*;?/i', '', $css) ?? '';
			$css = preg_replace('/@font-face\s*\{[^}]*\}/i', '', $css) ?? '';
		} while ($css !== $vorDurchgang);
		$css = preg_replace_callback('/url\s*\(([^)]*)\)/i', static function (array $m) use (&$blockiert): string {
			$ziel = trim($m[1], " \t\"'");
			if (preg_match('#^data:image/(png|gif|jpe?g|webp);base64,#i', $ziel) === 1) {
				return 'url("' . $ziel . '")';
			}
			$blockiert++;
			return 'none';
		}, $css) ?? '';
		$css = preg_replace('/(expression|behavior|-moz-binding|javascript:|vbscript:)/i', 'x', $css) ?? '';
		$css = preg_replace('/position\s*:\s*(fixed|sticky)/i', 'position: static', $css) ?? '';
		$css = str_replace(['<', '>'], '', $css);
		return $vorher === '' ? '' : $css;
	}

	public static function dokument(string $koerper): string {
		return '<!DOCTYPE html><html><head><meta charset="utf-8">'
			. '<meta http-equiv="Content-Security-Policy" content="' . htmlspecialchars(self::CSP) . '">'
			. '<style>body{margin:8px;font-family:sans-serif;word-wrap:break-word;overflow-wrap:anywhere}img{max-width:100%;height:auto}'
			. 'img[data-blockiert]{display:inline-block;border:1px dashed #888;padding:2px 4px;font-size:12px;color:#666}</style>'
			. '</head><body>' . $koerper . '</body></html>';
	}

	/** Reiner Text aus HTML (für Index und als Ersatz, wenn die Mail keinen Textteil hat). */
	public static function nurText(string $html): string {
		$html = preg_replace('#<(script|style|head|title)\b[^>]*>.*?</\1>#is', ' ', $html) ?? '';
		$html = preg_replace('#<br\s*/?>|</p>|</div>|</tr>|</li>|</h[1-6]>#i', "\n", $html) ?? '';
		$text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$text = preg_replace("/[ \t\x{00A0}]+/u", ' ', $text) ?? $text;
		$text = preg_replace("/\n\s*\n+/", "\n\n", $text) ?? $text;
		return trim($text);
	}
}
