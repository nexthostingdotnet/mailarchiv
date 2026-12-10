<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Tests\Unit\Mime;

use OCA\MailArchiv\Mime\HtmlReiniger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Sicherheit der HTML-Anzeige (erste Schutzschicht): Positivliste für Elemente/Attribute, keine Skripte, keine aktiven
 * Adressen, keine externen Inhalte (Zählpixel), entschärftes CSS. Geprüft wird, was Klassenkommentar und Code versprechen.
 */
class HtmlReinigerTest extends TestCase {
	/** @return array{html: string, blockiert: int} */
	private static function reinigen(string $html, ?callable $cid = null): array {
		return HtmlReiniger::reinigen($html, $cid ?? static fn (string $id): ?string => null);
	}

	/** Nur der Körper des erzeugten Dokuments. */
	private static function koerper(string $html, ?callable $cid = null): string {
		$doc = self::reinigen($html, $cid)['html'];
		$a = strpos($doc, '<body>');
		$b = strrpos($doc, '</body>');
		self::assertNotFalse($a);
		self::assertNotFalse($b);
		return substr($doc, $a + 6, $b - $a - 6);
	}

	/** Alle Elemente und Attribute des Ergebnisses (über DOM, damit Schreibweisen keine Rolle spielen). */
	private static function dom(string $koerper): \DOMXPath {
		$d = new \DOMDocument();
		$alt = libxml_use_internal_errors(true);
		$d->loadHTML('<?xml encoding="UTF-8"><html><body>' . $koerper . '</body></html>', LIBXML_NONET);
		libxml_clear_errors();
		libxml_use_internal_errors($alt);
		return new \DOMXPath($d);
	}

	public function testLeerErgibtDokumentMitCsp(): void {
		$r = self::reinigen("  \n");
		$this->assertSame(0, $r['blockiert']);
		$this->assertStringContainsString('Content-Security-Policy', $r['html']);
		$this->assertStringContainsString(htmlspecialchars(HtmlReiniger::CSP), $r['html']);
		$this->assertStringContainsString("default-src 'none'", HtmlReiniger::CSP);
		$this->assertStringContainsString('img-src data:', HtmlReiniger::CSP);
	}

	public function testErlaubtesBleibt(): void {
		$k = self::koerper('<p align="center">Hallo <b>fett</b> <i>kursiv</i></p><table border="1"><tr><td colspan="2">Zelle</td></tr></table>');
		$this->assertStringContainsString('<b>fett</b>', $k);
		$this->assertStringContainsString('align="center"', $k);
		$this->assertStringContainsString('colspan="2"', $k);
		$this->assertStringContainsString('Zelle', $k);
	}

	public function testUmlauteBleibenErhalten(): void {
		$this->assertStringContainsString('Grüße aus Köln – €', html_entity_decode(self::koerper('<p>Grüße aus Köln – €</p>'), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
	}

	/** @return array<string, array{0: string}> */
	public static function skripte(): array {
		return [
			'script' => ['<p>a</p><script>alert(1)</script><p>b</p>'],
			'SCRIPT groß' => ['<SCRIPT SRC="https://boese.example.test/x.js"></SCRIPT>'],
			'script im head' => ['<html><head><script>alert(1)</script><title>t</title></head><body>x</body></html>'],
			'noscript' => ['<noscript><img src="https://t.example.test/p.gif"></noscript>'],
			'svg mit script' => ['<svg><script>alert(1)</script><a xlink:href="javascript:alert(1)">x</a></svg>'],
			'math' => ['<math><mtext><script>alert(1)</script></mtext></math>'],
			'template' => ['<template><script>alert(1)</script></template>'],
			'unbekannte Hülle' => ['<custom-el><script>alert(1)</script></custom-el>'],
			'namespace' => ['<o:p><script>alert(1)</script></o:p>'],
		];
	}

	#[DataProvider('skripte')]
	public function testKeineSkripte(string $html): void {
		$k = self::koerper($html);
		$x = self::dom($k);
		$this->assertSame(0, $x->query('//script|//svg|//math|//template|//noscript')->length, $k);
		$this->assertStringNotContainsStringIgnoringCase('alert(1)</', $k);
		$this->assertStringNotContainsStringIgnoringCase('javascript:', $k);
	}

	public function testEventAttributeFallenWeg(): void {
		$k = self::koerper('<p onclick="alert(1)" ONMOUSEOVER="alert(2)">x</p><img src="data:image/png;base64,AAAA" onerror="alert(3)"><body onload="alert(4)"><div style="color:red" onfocus="x()" tabindex="1" autofocus>y</div>');
		$x = self::dom($k);
		foreach ($x->query('//@*') as $a) {
			$this->assertStringStartsNotWith('on', strtolower($a->nodeName), $k);
		}
		$this->assertSame(0, $x->query('//@autofocus|//@tabindex')->length);
		$this->assertStringNotContainsString('alert(', $k);
	}

	/** @return array<string, array{0: string}> */
	public static function boeseLinks(): array {
		return [
			'javascript' => ['javascript:alert(1)'],
			'gemischte Schreibweise' => ['JaVaScRiPt:alert(1)'],
			'Leerraum davor' => ["  \tjavascript:alert(1)"],
			'Tab im Schema' => ["java\tscript:alert(1)"],
			'Entität' => ['&#106;avascript:alert(1)'],
			'hex-Entität' => ['javascript&#x3A;alert(1)'],
			'vbscript' => ['vbscript:msgbox(1)'],
			'data' => ['data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg=='],
			'file' => ['file:///etc/passwd'],
			'relativ' => ['/pfad/auf/dem/server'],
		];
	}

	#[DataProvider('boeseLinks')]
	public function testBoeseHrefWirdEntfernt(string $ziel): void {
		$k = self::koerper('<a href="' . $ziel . '">Link</a>');
		$x = self::dom($k);
		$this->assertSame(0, $x->query('//@href')->length, $k);
		$this->assertStringContainsString('Link', $k);
	}

	public function testGuteLinksBleibenAberOeffnenSichNicht(): void {
		$k = self::koerper('<a href="https://www.example.test/seite?a=1&amp;b=2" target="_top">Web</a> <a href="mailto:info@example.test">Mail</a>');
		$x = self::dom($k);
		$hrefs = [];
		foreach ($x->query('//a/@href') as $a) {
			$hrefs[] = $a->nodeValue;
		}
		$this->assertSame(['https://www.example.test/seite?a=1&b=2', 'mailto:info@example.test'], $hrefs);
		foreach ($x->query('//a') as $a) {
			/** @var \DOMElement $a */
			$this->assertSame('_blank', $a->getAttribute('target'));
			$this->assertSame('noopener noreferrer nofollow', $a->getAttribute('rel'));
			$this->assertSame($a->getAttribute('href'), $a->getAttribute('title'));
		}
	}

	/** @return array<string, array{0: string}> */
	public static function boeseQuellen(): array {
		return [
			'http' => ['http://tracker.example.test/pixel.gif?id=erika'],
			'https' => ['https://tracker.example.test/pixel.gif'],
			'protokollrelativ' => ['//tracker.example.test/p.gif'],
			'javascript' => ['javascript:alert(1)'],
			'data svg' => ['data:image/svg+xml;base64,PHN2Zy8+'],
			'data html' => ['data:text/html,<script>alert(1)</script>'],
			'data png mit Nutzlast danach' => ['data:image/png;base64,AAAA" onerror="alert(1)'],
		];
	}

	#[DataProvider('boeseQuellen')]
	public function testExterneUndAktiveBilderWerdenBlockiert(string $src): void {
		$r = self::reinigen('<p>Text<img src="' . htmlspecialchars($src) . '" alt="Logo"></p>');
		$k = $r['html'];
		$x = self::dom(self::koerper('<p>Text<img src="' . htmlspecialchars($src) . '" alt="Logo"></p>'));
		$this->assertSame(1, $r['blockiert']);
		$this->assertSame(0, $x->query('//img/@src')->length);
		$img = $x->query('//img')->item(0);
		$this->assertInstanceOf(\DOMElement::class, $img);
		$this->assertSame('1', $img->getAttribute('data-blockiert'));
		$this->assertSame('[Logo – external image blocked]', $img->getAttribute('alt'));
		$this->assertStringNotContainsString('tracker.example.test', $k);
	}

	public function testDataBildBleibt(): void {
		$r = self::reinigen('<img src="data:image/png;base64,iVBORw0KGgo=">');
		$this->assertSame(0, $r['blockiert']);
		$this->assertStringContainsString('src="data:image/png;base64,iVBORw0KGgo="', $r['html']);
	}

	public function testCidWirdAufgeloest(): void {
		$gefragt = [];
		$cid = static function (string $id) use (&$gefragt): ?string {
			$gefragt[] = $id;
			return $id === 'logo@example.test' ? 'data:image/png;base64,iVBORw0KGgo=' : null;
		};
		$r = HtmlReiniger::reinigen('<img src="cid:logo@example.test"><img src="CID:%3Cfehlt@example.test%3E">', $cid);
		$this->assertSame(['logo@example.test', 'fehlt@example.test'], $gefragt);
		$this->assertSame(1, $r['blockiert']);
		$this->assertStringContainsString('src="data:image/png;base64,iVBORw0KGgo="', $r['html']);
	}

	public function testSrcAnAnderenElementenWirdEntfernt(): void {
		$r = self::reinigen('<p src="https://t.example.test/x">a</p>');
		$this->assertSame(1, $r['blockiert']);
		$this->assertStringNotContainsString('t.example.test', $r['html']);
	}

	/** @return array<string, array{0: string, 1: bool}> */
	public static function einbettungen(): array {
		return [
			'iframe' => ['<iframe src="https://boese.example.test/"></iframe>', true],
			'frameset' => ['<frameset><frame src="https://boese.example.test/"></frameset>', false],
			'object' => ['<object data="https://boese.example.test/x.swf"><param name="a" value="b"></object>', true],
			'embed' => ['<embed src="https://boese.example.test/x.swf">', true],
			'applet' => ['<applet code="X.class"></applet>', false],
			'form' => ['<form action="https://boese.example.test/login" method="post"><input name="pw" type="password"><button>Senden</button></form>', false],
			'link' => ['<link rel="stylesheet" href="https://boese.example.test/a.css">', true],
			'meta refresh' => ['<meta http-equiv="refresh" content="0;url=https://boese.example.test/">', false],
			'base' => ['<base href="https://boese.example.test/">', false],
			'video' => ['<video src="https://boese.example.test/v.mp4" poster="https://boese.example.test/p.jpg"></video>', true],
			'audio' => ['<audio src="https://boese.example.test/a.mp3"></audio>', true],
			'portal' => ['<portal src="https://boese.example.test/"></portal>', false],
		];
	}

	#[DataProvider('einbettungen')]
	public function testEinbettungenUndFormulareVerschwinden(string $html, bool $zaehlt): void {
		$r = self::reinigen('<p>vorher</p>' . $html . '<p>nachher</p>');
		$this->assertStringNotContainsString('boese.example.test', $r['html']);
		$this->assertStringNotContainsString('Senden', $r['html'], 'Inhalt verschwindet mit');
		$x = self::dom(self::koerper('<p>vorher</p>' . $html . '<p>nachher</p>'));
		$this->assertSame(0, $x->query('//iframe|//frame|//frameset|//object|//embed|//applet|//form|//input|//button|//link|//meta|//base|//video|//audio|//portal|//param')->length);
		$this->assertSame(2, $x->query('//p')->length);
		$this->assertSame($zaehlt ? 1 : 0, $r['blockiert']);
	}

	public function testTargetDerMailUeberschreibtUnserenWertNicht(): void {
		// target/rel stehen hinter href: früher wurden sie samt unserem _blank wieder entfernt, der Link hätte den Rahmen selbst navigiert
		foreach (['<a href="https://www.example.test/" target="_top" rel="opener">x</a>', '<a target="_self" href="https://www.example.test/">x</a>'] as $html) {
			$a = self::dom(self::koerper($html))->query('//a')->item(0);
			$this->assertInstanceOf(\DOMElement::class, $a);
			$this->assertSame('_blank', $a->getAttribute('target'), $html);
			$this->assertSame('noopener noreferrer nofollow', $a->getAttribute('rel'), $html);
		}
	}

	public function testOhneHrefKeinTarget(): void {
		$a = self::dom(self::koerper('<a href="javascript:x()" target="_top">x</a>'))->query('//a')->item(0);
		$this->assertInstanceOf(\DOMElement::class, $a);
		$this->assertFalse($a->hasAttribute('target'));
	}

	public function testTextNachEmbedBleibtBereinigtErhalten(): void {
		// libxml (HTML 4) hängt alles nach <embed> als Kinder an – der Mailtext darf dadurch nicht verschwinden
		$r = self::reinigen('<p>vorher</p><embed src="https://boese.example.test/x"><p onclick="alert(1)">nachher</p><script>alert(2)</script><img src="https://t.example.test/p.gif"><source src="https://t.example.test/s.mp4"><p>ende</p>');
		$this->assertStringContainsString('nachher', $r['html']);
		$this->assertStringContainsString('ende', $r['html']);
		$this->assertStringNotContainsString('alert', $r['html']);
		$this->assertStringNotContainsString('example.test', $r['html']);
		$this->assertSame(2, $r['blockiert'], 'embed und das externe Bild');
	}

	public function testImageSetZaehltAlsBlockiert(): void {
		$b = 0;
		$this->assertSame('background-image: none; color: red', HtmlReiniger::css('background-image: image-set("https://t.example.test/a.png" 1x, url(https://t.example.test/b.png) 2x); color: red', $b));
		$this->assertSame(1, $b);
	}

	public function testCssEscapesInHarmlosemText(): void {
		$b = 0;
		$this->assertSame("p::before{content:\"\u{201C}\"}", HtmlReiniger::css('p::before{content:"\\201C"}', $b));
		$this->assertSame('a:"', HtmlReiniger::css('a:\\"', $b));
		$this->assertSame(0, $b);
		// Escape auf spitze Klammern: wird aufgelöst und dann entfernt
		$this->assertSame('/style', HtmlReiniger::css('\\3c /style\\3e ', $b));
	}

	public function testHintergrundAttributWirdEntfernt(): void {
		$r = self::reinigen('<table background="https://t.example.test/bg.png"><tr><td background="https://t.example.test/c.png">x</td></tr></table>');
		$this->assertStringNotContainsString('t.example.test', $r['html']);
	}

	public function testSrcsetUndPingWerdenEntfernt(): void {
		$r = self::reinigen('<img srcset="https://t.example.test/a.png 1x"><a href="https://www.example.test/" ping="https://t.example.test/ping">x</a>');
		$this->assertStringNotContainsString('t.example.test', $r['html']);
	}

	public function testFarbattributeNurWennHarmlos(): void {
		$k = self::koerper('<td bgcolor="#ff0000">a</td><font color="red">b</font><td bgcolor="url(https://t.example.test/x)">c</td>');
		$this->assertStringContainsString('bgcolor="#ff0000"', $k);
		$this->assertStringContainsString('color="red"', $k);
		$this->assertStringNotContainsString('t.example.test', $k);
	}

	public function testKommentareUndBedingteKommentareFallenWeg(): void {
		$k = self::koerper('<p>a<!-- geheim --><!--[if mso]><script>alert(1)</script><![endif]--></p>');
		$this->assertStringNotContainsString('geheim', $k);
		$this->assertStringNotContainsString('<!--', $k);
		$this->assertStringNotContainsString('alert', $k);
	}

	/** @return array<string, array{0: string, 1: string}> */
	public static function boesesCss(): array {
		return [
			'expression' => ['width: expression(alert(1))', 'expression'],
			'expression mit Kommentar' => ['width: expr/**/ession(alert(1))', 'expression'],
			'behavior' => ['behavior: url(x.htc)', 'behavior'],
			'moz-binding' => ['-moz-binding: url(https://t.example.test/x.xml#x)', 'binding'],
			'javascript in url' => ['background: url(javascript:alert(1))', 'javascript'],
			'externes Bild' => ['background-image: url("https://t.example.test/p.gif")', 't.example.test'],
			'url mit Leerraum' => ['background: URL ( \'https://t.example.test/p.gif\' )', 't.example.test'],
			'import' => ['@import url(https://t.example.test/a.css); color: red', 't.example.test'],
			'escape im url-Namen' => ['background: u\\rl(https://t.example.test/p.gif)', 't.example.test'],
			'hex-escape im url-Namen' => ['background: \\75 rl(https://t.example.test/p.gif)', 't.example.test'],
			'image-set mit Zeichenkette' => ['background-image: image-set("https://t.example.test/p.gif" 1x)', 't.example.test'],
			'webkit-image-set' => ['background-image: -webkit-image-set("https://t.example.test/p.gif" 1x)', 't.example.test'],
		];
	}

	#[DataProvider('boesesCss')]
	public function testCssWirdEntschaerft(string $css, string $verboten): void {
		$b = 0;
		$aus = HtmlReiniger::css($css, $b);
		$this->assertStringNotContainsStringIgnoringCase($verboten, $aus, $aus);
		// auch über das style-Attribut
		$k = self::koerper('<div style="' . htmlspecialchars($css) . '">x</div>');
		$this->assertStringNotContainsStringIgnoringCase($verboten, html_entity_decode($k), $k);
	}

	public function testExternesCssZaehltAlsBlockiert(): void {
		$b = 0;
		HtmlReiniger::css('background:url(https://t.example.test/a.gif); list-style-image:url(https://t.example.test/b.gif)', $b);
		$this->assertSame(2, $b);
	}

	public function testDataBildImCssBleibt(): void {
		$b = 0;
		$aus = HtmlReiniger::css("background: url('data:image/png;base64,iVBORw0KGgo=')", $b);
		$this->assertSame('background: url("data:image/png;base64,iVBORw0KGgo=")', $aus);
		$this->assertSame(0, $b);
	}

	public function testFesteLageWirdStatisch(): void {
		$b = 0;
		$this->assertSame('position: static; top:0', HtmlReiniger::css('position: fixed; top:0', $b));
		$this->assertSame('position: static', HtmlReiniger::css('POSITION:sticky', $b));
	}

	public function testFontFaceFaelltWeg(): void {
		$b = 0;
		$aus = HtmlReiniger::css('@font-face { font-family: X; src: url(https://t.example.test/f.woff) } p { color: red }', $b);
		$this->assertStringNotContainsString('font-face', $aus);
		$this->assertStringContainsString('color: red', $aus);
	}

	public function testStyleElementKannNichtAusbrechen(): void {
		$k = self::koerper('<style>p{color:red}</style><p>x</p><style>a{}</style ><img src=x onerror=alert(1)></style>');
		$x = self::dom($k);
		$this->assertSame(0, $x->query('//@onerror')->length);
		$this->assertStringNotContainsString('alert(1)', preg_replace('#<style>.*?</style>#s', '', $k) ?? '');
		// Im Stilblock selbst gibt es keine spitzen Klammern mehr
		preg_match_all('#<style>(.*?)</style>#s', $k, $m);
		foreach ($m[1] as $css) {
			$this->assertStringNotContainsString('<', $css);
		}
	}

	public function testStyleElementOhneAttribute(): void {
		$k = self::koerper('<style media="all" onload="alert(1)">p{color:red}</style>');
		$this->assertStringContainsString('<style>p{color:red}</style>', $k);
	}

	public function testStyleImKopfWirdUebernommen(): void {
		$k = self::koerper('<!DOCTYPE html><html><head><style>.a{color:red;background:url(https://t.example.test/x.png)}</style><title>Titel</title></head><body><p class="a">x</p></body></html>');
		$this->assertStringContainsString('.a{color:red;background:none}', $k);
		$this->assertStringNotContainsString('Titel', $k);
		$this->assertStringNotContainsString('DOCTYPE', $k);
	}

	public function testNurText(): void {
		$this->assertSame(
			"Titelzeile\nErster Absatz\nZweiter & dritter\n\nEnde",
			HtmlReiniger::nurText('<html><head><title>T</title><style>p{}</style></head><body><h1>Titelzeile</h1><p>Erster&nbsp;&nbsp;Absatz</p>Zweiter &amp; dritter<br><br><br>Ende<script>x()</script></body></html>'),
		);
	}

	public function testKaputtesHtmlWirftNicht(): void {
		$r = self::reinigen("<p><b>offen <i>verschachtelt</p></b><table><td>\x00\xff kaputt");
		$this->assertStringContainsString('verschachtelt', $r['html']);
		$this->assertStringContainsString('<body>', $r['html']);
	}
}
