<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Tests\Unit\Abholung;

use OCA\MailArchiv\Abholung\ImapLeser;
use PHPUnit\Framework\TestCase;

/**
 * IMAP-Antwortparser: Atome, Zeichenketten, Literale {n}, Klammerlisten, NIL, Statusantworten und FETCH-Paare.
 * Der Parser arbeitet auf fertigen Antworttexten, daher reichen hier Zeichenketten statt Sockets.
 */
class ImapLeserTest extends TestCase {
	/** Literal mit passender Länge bauen. */
	private static function literal(string $inhalt, bool $plus = false): string {
		return '{' . strlen($inhalt) . ($plus ? '+' : '') . "}\r\n" . $inhalt;
	}

	public function testStatusMitUidValidity(): void {
		$this->assertSame(
			['*', 'OK', '[UIDVALIDITY 3857529045]', 'UIDs', 'valid'],
			ImapLeser::zerlegen("* OK [UIDVALIDITY 3857529045] UIDs valid\r\n"),
		);
	}

	public function testExists(): void {
		$this->assertSame(['*', '172', 'EXISTS'], ImapLeser::zerlegen('* 172 EXISTS'));
	}

	public function testTaggedAntwortMitCode(): void {
		$this->assertSame(['A0003', 'OK', '[READ-ONLY]', 'EXAMINE', 'completed'], ImapLeser::zerlegen('A0003 OK [READ-ONLY] EXAMINE completed'));
	}

	public function testList(): void {
		$this->assertSame(
			['*', 'LIST', ['\\HasNoChildren', '\\Sent'], '/', 'Gesendete Elemente'],
			ImapLeser::zerlegen('* LIST (\\HasNoChildren \\Sent) "/" "Gesendete Elemente"'),
		);
		$this->assertSame(['*', 'LIST', [], null, 'INBOX'], ImapLeser::zerlegen('* LIST () NIL INBOX'));
	}

	public function testZeichenketteMitEscapes(): void {
		$this->assertSame(['a "b" c\\d', ''], ImapLeser::zerlegen('"a \\"b\\" c\\\\d" ""'));
	}

	public function testNilInJederSchreibweise(): void {
		$this->assertSame([null, null, 'NILS'], ImapLeser::zerlegen('NIL nil NILS'));
		$this->assertSame(['NIL'], ImapLeser::zerlegen('"NIL"'), 'in Anführungszeichen ist NIL Text');
	}

	public function testVerschachtelteListen(): void {
		$this->assertSame([[['a', ['b']], 'c'], 'd'], ImapLeser::zerlegen('((a (b)) c) d'));
	}

	public function testFetchMitLiteral(): void {
		$kopf = "Message-ID: <abc.123@example.test>\r\nSubject: (Klammern) \"Zitat\" {5}\r\n\r\n";
		$antwort = '* 12 FETCH (UID 4827 RFC822.SIZE 44827 FLAGS (\\Seen $Junk) INTERNALDATE "17-Jul-1996 02:44:25 -0700" '
			. 'BODY[HEADER.FIELDS (MESSAGE-ID SUBJECT)] ' . self::literal($kopf) . ")\r\n";
		$t = ImapLeser::zerlegen($antwort);
		$this->assertSame(['*', '12', 'FETCH'], array_slice($t, 0, 3));
		$this->assertCount(4, $t);
		$p = ImapLeser::paare($t[3]);
		$this->assertSame('4827', $p['UID']);
		$this->assertSame('44827', $p['RFC822.SIZE']);
		$this->assertSame(['\\Seen', '$Junk'], $p['FLAGS']);
		$this->assertSame($kopf, $p['BODY[HEADER.FIELDS (MESSAGE-ID SUBJECT)]'], 'Literal bleibt Byte für Byte erhalten');
		$this->assertSame(gmmktime(9, 44, 25, 7, 17, 1996), ImapLeser::datum($p['INTERNALDATE']));
	}

	public function testLiteralPlusUndBinaer(): void {
		$bytes = "\x00\xff)\r\n(\"";
		$t = ImapLeser::zerlegen('* 1 FETCH (BODY[] ' . self::literal($bytes, true) . ' UID 9)');
		$p = ImapLeser::paare($t[3]);
		$this->assertSame($bytes, $p['BODY[]']);
		$this->assertSame('9', $p['UID']);
	}

	public function testLeeresLiteral(): void {
		$t = ImapLeser::zerlegen("* 1 FETCH (BODY[] {0}\r\n UID 3)");
		$this->assertSame(['BODY[]' => '', 'UID' => '3'], ImapLeser::paare($t[3]));
	}

	public function testMehrereFetchZeilen(): void {
		$t = ImapLeser::zerlegen("* 1 FETCH (UID 10)\r\n* 2 FETCH (UID 11)\r\n");
		$this->assertSame(['*', '1', 'FETCH', ['UID', '10'], '*', '2', 'FETCH', ['UID', '11']], $t);
	}

	public function testUidSearch(): void {
		$this->assertSame(['*', 'SEARCH', '2', '84', '882'], ImapLeser::zerlegen('* SEARCH 2 84 882'));
	}

	public function testKaputteAntwortenWerfenNicht(): void {
		// abgeschnittenes Literal, offene Zeichenkette, offene Klammer, fehlende Länge
		$this->assertSame(['*', '1', 'FETCH', ['BODY[]', 'kurz']], ImapLeser::zerlegen("* 1 FETCH (BODY[] {100}\r\nkurz"));
		$this->assertSame(['offen'], ImapLeser::zerlegen('"offen'));
		$this->assertSame([['a', ['b']]], ImapLeser::zerlegen('(a (b'));
		$this->assertSame(['{abc}', 'x'], ImapLeser::zerlegen('{abc} x'));
		$this->assertSame(['a', 'b'], ImapLeser::zerlegen('a ) ) b'));
		$this->assertSame(['[offen bis zum Ende'], ImapLeser::zerlegen('[offen bis zum Ende'));
		$this->assertSame([], ImapLeser::zerlegen(''));
	}

	public function testRiesigeLiteralLaengeIstHarmlos(): void {
		$this->assertSame(['x'], ImapLeser::zerlegen("{99999999999999}\r\nx"));
	}

	public function testPaare(): void {
		$this->assertSame(['UID' => '5', 'FLAGS' => []], ImapLeser::paare(['uid', '5', 'FLAGS', [], 'ungerade']));
		$this->assertSame([], ImapLeser::paare([]));
		$this->assertSame(['B' => 'c'], ImapLeser::paare([['a'], 'x', 'b', 'c']));
	}

	public function testDatum(): void {
		$this->assertSame(gmmktime(23, 59, 0, 12, 31, 2026), ImapLeser::datum(' 1-Jan-2027 00:59:00 +0100'));
		$this->assertSame(gmmktime(8, 0, 0, 12, 1, 2026), ImapLeser::datum('Tue, 1 Dec 2026 09:00:00 +0100'), 'anderes Format über strtotime');
		$this->assertNull(ImapLeser::datum('kein datum'));
		$this->assertNull(ImapLeser::datum(null));
		$this->assertNull(ImapLeser::datum(['17-Jul-1996']));
	}

	public function testOrdnerAnzeige(): void {
		$this->assertSame('INBOX', ImapLeser::ordnerAnzeige('INBOX'));
		$this->assertSame('Entwürfe', ImapLeser::ordnerAnzeige('Entw&APw-rfe'));
		$this->assertSame('Gelöschte Elemente', ImapLeser::ordnerAnzeige('Gel&APY-schte Elemente'));
		$this->assertSame('A&B', ImapLeser::ordnerAnzeige('A&-B'));
	}
}
