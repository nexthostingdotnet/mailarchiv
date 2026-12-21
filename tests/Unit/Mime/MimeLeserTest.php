<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Tests\Unit\Mime;

use OCA\MailArchiv\Mime\MailInhalt;
use OCA\MailArchiv\Mime\MimeLeser;
use OCA\MailArchiv\Mime\MimeTeil;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * MIME-Zerlegung (MimeLeser, MimeTeil) und lesbare Sicht (MailInhalt) mit erfundenen Mails.
 */
class MimeLeserTest extends TestCase {
	/** Zeilen mit CRLF verbinden. */
	private static function mail(string ...$zeilen): string {
		return implode("\r\n", $zeilen);
	}

	private static function inhalt(string $roh, bool $journalPostfach = false): MailInhalt {
		return MailInhalt::aus(MimeLeser::lesen($roh), $journalPostfach);
	}

	public function testEinfacheMail(): void {
		$m = self::inhalt(self::mail(
			'From: "Erika Muster" <Erika@Example.test>',
			'To: Max Beispiel <max@example.test>, buchhaltung@example.test',
			'Cc: team@example.test',
			'Subject: Rechnung 4711',
			'Date: Tue, 01 Dec 2026 10:15:00 +0100',
			'Message-ID: <abc.123@example.test>',
			'Content-Type: text/plain; charset=utf-8',
			'',
			'Hallo Max,',
			'anbei die Zahlen.',
		));
		$this->assertSame('Rechnung 4711', $m->betreff);
		$this->assertSame(['name' => 'Erika Muster', 'adresse' => 'erika@example.test'], $m->von);
		$this->assertSame(['max@example.test', 'buchhaltung@example.test'], array_column($m->an, 'adresse'));
		$this->assertSame(['team@example.test'], array_column($m->cc, 'adresse'));
		$this->assertSame('<abc.123@example.test>', $m->messageId);
		$this->assertSame(gmmktime(9, 15, 0, 12, 1, 2026), $m->datum);
		$this->assertSame("Hallo Max,\r\nanbei die Zahlen.", $m->text);
		$this->assertNull($m->html);
		$this->assertSame([], $m->anhaenge);
		$this->assertFalse($m->journal);
		$this->assertSame('max@example.test, buchhaltung@example.test, team@example.test', $m->empfaengerKurz());
		$this->assertSame(
			['von:erika@example.test', 'an:max@example.test', 'an:buchhaltung@example.test', 'cc:team@example.test'],
			$m->adressenNachArt(),
		);
	}

	public function testOhneContentTypeIstText(): void {
		$t = MimeLeser::lesen(self::mail('Subject: kurz', '', 'Text'));
		$this->assertSame('text/plain', $t->typ);
		$this->assertSame('Text', $t->text());
	}

	public function testGefalteteKopfzeilenUndMehrfacheEmpfaenger(): void {
		$m = self::inhalt(self::mail(
			'From: a@example.test',
			'To: b@example.test,',
			' c@example.test',
			'To: d@example.test',
			'Subject: Lange',
			' Zeile',
			'',
			'x',
		));
		$this->assertSame('Lange Zeile', $m->betreff);
		$this->assertSame(['b@example.test', 'c@example.test', 'd@example.test'], array_column($m->an, 'adresse'));
	}

	public function testNurTextOhneKopf(): void {
		$t = MimeLeser::lesen("Nur ein Satz ohne Kopfzeilen.\nZweite Zeile.");
		$this->assertSame([], $t->kopf);
		$this->assertSame("Nur ein Satz ohne Kopfzeilen.\nZweite Zeile.", $t->koerper);
	}

	public function testNurKopfOhneKoerper(): void {
		$t = MimeLeser::lesen('Subject: abgeschnitten');
		$this->assertSame('abgeschnitten', $t->kopfText('subject'));
		$this->assertSame('', $t->koerper);
		$this->assertSame('abgeschnitten', MimeLeser::nurKopf("Subject: abgeschnitten\r\n\r\nKörper")->kopfText('Subject'));
	}

	public function testLeereEingabe(): void {
		$m = self::inhalt('');
		$this->assertSame('', $m->betreff);
		$this->assertNull($m->von);
		$this->assertNull($m->datum);
		$this->assertSame('', $m->text);
	}

	public function testMultipartAlternative(): void {
		$m = self::inhalt(self::mail(
			'From: a@example.test',
			'Subject: Alternative',
			'MIME-Version: 1.0',
			'Content-Type: multipart/alternative; boundary="=_grenze_1"',
			'',
			'Vorspann, der ignoriert wird',
			'--=_grenze_1',
			'Content-Type: text/plain; charset=utf-8',
			'',
			'Reiner Text',
			'--=_grenze_1',
			'Content-Type: text/html; charset=utf-8',
			'',
			'<p>HTML <b>Text</b></p>',
			'--=_grenze_1--',
			'Nachspann',
		));
		$this->assertSame('Reiner Text', $m->text);
		$this->assertSame('<p>HTML <b>Text</b></p>', $m->html);
		$this->assertSame([], $m->anhaenge);
		$this->assertCount(2, $m->wurzel->teile);
	}

	public function testNurHtmlErgibtTextAusHtml(): void {
		$m = self::inhalt(self::mail(
			'Content-Type: text/html; charset=utf-8',
			'',
			'<p>Erste&nbsp;Zeile</p><p>Zweite &amp; letzte</p><script>boese()</script>',
		));
		$this->assertSame("Erste Zeile\nZweite & letzte", $m->text);
	}

	public function testMultipartMixedMitAnhang(): void {
		$daten = random_bytes(3000) . "\x00\xff";
		$m = self::inhalt(self::mail(
			'From: a@example.test',
			'Subject: Mit Anhang',
			'Content-Type: multipart/mixed; boundary=XYZ',
			'',
			'--XYZ',
			'Content-Type: text/plain; charset=utf-8',
			'',
			'Siehe Anhang.',
			'--XYZ',
			'Content-Type: application/pdf; name="Rechnung.pdf"',
			'Content-Transfer-Encoding: base64',
			'Content-Disposition: attachment; filename="Rechnung.pdf"',
			'',
			chunk_split(base64_encode($daten), 76, "\r\n"),
			'--XYZ--',
		));
		$this->assertSame('Siehe Anhang.', $m->text);
		$this->assertCount(1, $m->anhaenge);
		$a = $m->anhaenge[0];
		$this->assertSame(1, $a['nr']);
		$this->assertSame('Rechnung.pdf', $a['name']);
		$this->assertSame('application/pdf', $a['typ']);
		$this->assertSame(strlen($daten), $a['groesse']);
		$this->assertSame($daten, $a['teil']->inhalt());
		$this->assertTrue($a['teil']->istAnhang());
	}

	public function testAnhangOhneNameBekommtNummer(): void {
		$m = self::inhalt(self::mail(
			'Content-Type: multipart/mixed; boundary=b',
			'',
			'--b',
			'Content-Type: text/plain',
			'',
			'Text',
			'--b',
			'Content-Type: application/octet-stream',
			'',
			'binär',
			'--b',
			'Content-Type: text/plain',
			'Content-Disposition: attachment',
			'',
			'als Anhang',
			'--b--',
		));
		$this->assertSame(['anhang-1', 'anhang-2'], array_column($m->anhaenge, 'name'));
		$this->assertSame('Text', $m->text);
	}

	public function testBase64MitZeilenumbruechenUndMuell(): void {
		$t = MimeLeser::lesen(self::mail(
			'Content-Type: text/plain; charset=utf-8',
			'Content-Transfer-Encoding: BASE64',
			'',
			// Zeilenumbrüche, Leerzeichen und fremde Zeichen im base64 werden überlesen
			implode("\r\n ", str_split(base64_encode('Grüße aus Köln!'), 7)) . '!!',
		));
		$this->assertSame('Grüße aus Köln!', $t->text());
	}

	public function testQuotedPrintableUtf8(): void {
		$t = MimeLeser::lesen(self::mail(
			'Content-Type: text/plain; charset="UTF-8"',
			'Content-Transfer-Encoding: quoted-printable',
			'',
			'Gr=C3=BC=C3=9Fe aus K=C3=B6ln, eine sehr lange Zeile, die weich umbrochen w=',
			'urde. 1+1=3D2',
		));
		$this->assertSame('Grüße aus Köln, eine sehr lange Zeile, die weich umbrochen wurde. 1+1=2', $t->text());
	}

	public function testQuotedPrintableLatin1(): void {
		$t = MimeLeser::lesen(self::mail(
			'Content-Type: text/plain; charset=iso-8859-1',
			'Content-Transfer-Encoding: quoted-printable',
			'',
			'Gr=FC=DFe =80 5',
		));
		// ISO-8859-1 wird als Windows-1252 gelesen (0x80 = Euro)
		$this->assertSame('Grüße € 5', $t->text());
	}

	/** @return array<string, array{0: string, 1: string}> */
	public static function betreffs(): array {
		return [
			'UTF-8 base64' => ['=?UTF-8?B?UHLDvGZ1bmcg4pyT?=', 'Prüfung ✓'],
			'UTF-8 Q' => ['=?utf-8?Q?Gr=C3=BC=C3=9Fe_aus_K=C3=B6ln?=', 'Grüße aus Köln'],
			'ISO-8859-1 Q' => ['=?ISO-8859-1?Q?Gr=FC=DFe_aus_K=F6ln?=', 'Grüße aus Köln'],
			'ISO-8859-1 B' => ['=?iso-8859-1?b?R3L832U=?=', 'Grüße'],
			'zwei Wörter, Leerraum dazwischen fällt weg' => ["=?UTF-8?Q?Gr=C3=BC?=\r\n =?UTF-8?Q?=C3=9Fe?=", 'Grüße'],
			'gemischt mit Klartext' => ['AW: =?UTF-8?Q?Pr=C3=BCfung?= Nr. 5', 'AW: Prüfung Nr. 5'],
			'Sprachangabe RFC 2231' => ['=?UTF-8*de?Q?K=C3=B6ln?=', 'Köln'],
			'unbekannter Zeichensatz' => ['=?x-unbekannt?Q?abc?=', 'abc'],
			'kaputtes Wort bleibt stehen' => ['=?UTF-8?Q?offen', '=?UTF-8?Q?offen'],
			'roh Latin-1 ohne Kodierung' => ["Gr\xfc\xdfe", 'Grüße'],
		];
	}

	#[DataProvider('betreffs')]
	public function testKodierteBetreffs(string $roh, string $erwartet): void {
		$m = self::inhalt("Subject: $roh\r\n\r\nx");
		$this->assertSame($erwartet, $m->betreff);
		$this->assertTrue(mb_check_encoding($m->betreff, 'UTF-8'));
	}

	public function testFehlendeSchlussgrenze(): void {
		$t = MimeLeser::lesen(self::mail(
			'Content-Type: multipart/mixed; boundary=offen',
			'',
			'--offen',
			'Content-Type: text/plain',
			'',
			'erster Teil',
			'--offen',
			'Content-Type: text/plain',
			'',
			'zweiter Teil, abgeschnitt',
		));
		$this->assertCount(2, $t->teile);
		$this->assertSame('erster Teil', $t->teile[0]->text());
		$this->assertSame('zweiter Teil, abgeschnitt', $t->teile[1]->text());
	}

	public function testGrenzeKommtNieVor(): void {
		$roh = self::mail(
			'Content-Type: multipart/mixed; boundary=fehlt',
			'',
			'Hier steht kein einziger Teil.',
		);
		$t = MimeLeser::lesen($roh);
		$this->assertSame([], $t->teile);
		$this->assertSame('Hier steht kein einziger Teil.', $t->koerper);
		$m = MailInhalt::aus($t);
		// Als Text gezeigt und damit auffindbar (Suche, Legal Hold), statt eine leere Mail vorzutäuschen
		$this->assertSame('Hier steht kein einziger Teil.', $m->text);
		$this->assertSame([], $m->anhaenge);
	}

	public function testMultipartOhneGrenzeWirdAlsTextGefunden(): void {
		$m = self::inhalt(self::mail('Content-Type: multipart/alternative', '', '--x', 'Content-Type: text/plain', '', 'geheimer Plan', '--x--'));
		$this->assertStringContainsString('geheimer Plan', $m->text);
	}

	public function testNullbytesFallenWeg(): void {
		// PostgreSQL schneidet Werte am Nullbyte ab; Zeile und Datei wichen dann beim Löschen immer voneinander ab
		$m = self::inhalt(self::mail('Subject: =?utf-8?Q?A=00B?=', '', "x\0y"));
		$this->assertSame('AB', $m->betreff);
		$this->assertSame('xy', $m->text);
	}

	public function testTeilOhneKopfzeilenHatKeineFuehrendeLeerzeile(): void {
		// RFC 2046: Grenze, leerer Kopf, CRLF, Inhalt – der Inhalt beginnt erst nach der Leerzeile
		$m = self::inhalt(self::mail(
			'Content-Type: multipart/mixed; boundary=k',
			'',
			'--k',
			'',
			'Text ohne Kopf',
			'--k',
			'Content-Type: application/octet-stream',
			'Content-Disposition: attachment; filename=a.bin',
			'',
			'abc',
			'--k--',
		));
		$this->assertSame('Text ohne Kopf', $m->text);
		$this->assertSame(3, $m->anhaenge[0]['groesse']);
	}

	public function testMultipartOhneBoundaryParameter(): void {
		$t = MimeLeser::lesen(self::mail('Content-Type: multipart/mixed', '', '--x', '', 'a', '--x--'));
		$this->assertSame([], $t->teile);
		$this->assertSame("--x\r\n\r\na\r\n--x--", $t->koerper);
	}

	public function testGrenzeMittenInDerZeileZaehltNicht(): void {
		$t = MimeLeser::lesen(self::mail(
			'Content-Type: multipart/mixed; boundary=gz',
			'',
			'--gz',
			'',
			'Text mit --gz mittendrin und --gzweiter',
			'--gzweiter',
			'--gz--',
		));
		$this->assertCount(1, $t->teile);
		$this->assertSame("Text mit --gz mittendrin und --gzweiter\r\n--gzweiter", $t->teile[0]->koerper);
	}

	public function testUngueltigerTypWirdOctetStream(): void {
		$t = MimeLeser::lesen(self::mail('Content-Type: text/<script>', '', 'x'));
		$this->assertSame('application/octet-stream', $t->typ);
	}

	public function testSehrTiefeVerschachtelungIstBegrenzt(): void {
		$ebenen = 500;
		$roh = '';
		for ($i = $ebenen; $i >= 1; $i--) {
			$innen = $roh === '' ? "Content-Type: text/plain\r\n\r\nganz innen" : $roh;
			$roh = "Content-Type: multipart/mixed; boundary=g$i\r\n\r\n--g$i\r\n" . $innen . "\r\n--g$i--";
		}
		$t = MimeLeser::lesen($roh);
		$tiefe = 0;
		while ($t->teile !== []) {
			$t = $t->teile[0];
			$tiefe++;
		}
		$this->assertSame(MimeLeser::MAX_TIEFE, $tiefe);
		// Die unterste erreichte Ebene behält ihren Rest als Rohtext, es gibt keinen Absturz
		$this->assertStringStartsWith('--g', $t->koerper);
		MailInhalt::aus(MimeLeser::lesen($roh));
	}

	public function testTiefVerschachtelteWeitergeleiteteMails(): void {
		$roh = "Subject: innen\r\n\r\nText";
		for ($i = 0; $i < 100; $i++) {
			$roh = "Subject: Fw $i\r\nContent-Type: message/rfc822\r\n\r\n" . $roh;
		}
		$t = MimeLeser::lesen($roh);
		$tiefe = 0;
		while ($t->nachricht !== null) {
			$t = $t->nachricht;
			$tiefe++;
		}
		$this->assertSame(MimeLeser::MAX_TIEFE, $tiefe);
	}

	public function testHoechstzahlDerTeile(): void {
		$roh = "Content-Type: multipart/mixed; boundary=t\r\n\r\n";
		for ($i = 0; $i < 3000; $i++) {
			$roh .= "--t\r\n\r\n$i\r\n";
		}
		$roh .= '--t--';
		$t = MimeLeser::lesen($roh);
		// die Wurzel zählt mit
		$this->assertSame(MimeLeser::MAX_TEILE - 1, count($t->teile));
	}

	/** @return array<string, array{0: string}> */
	public static function boeseDateinamen(): array {
		return [
			'Unix-Pfad' => ['filename="../../etc/passwd"'],
			'Windows-Pfad' => ['filename="..\\\\..\\\\windows\\\\win.ini"'],
			'absolut' => ['filename="/etc/cron.d/job"'],
			'RFC 2231 kodiert' => ["filename*=UTF-8''..%2F..%2Fboese.sh"],
			'RFC 2047 kodiert' => ['filename="=?UTF-8?B?Li4vLi4vYm9lc2Uuc2g=?="'],
			'nur Punkte' => ['filename=".."'],
			'Steuerzeichen' => ["filename*=UTF-8''a%00b%0Ac%1B.txt"],
		];
	}

	#[DataProvider('boeseDateinamen')]
	public function testDateinamenMitPfadanteilenWerdenEntschaerft(string $param): void {
		$m = self::inhalt(self::mail(
			'Content-Type: multipart/mixed; boundary=b',
			'',
			'--b',
			'Content-Type: application/octet-stream',
			'Content-Disposition: attachment; ' . $param,
			'',
			'x',
			'--b--',
		));
		$this->assertCount(1, $m->anhaenge);
		$name = $m->anhaenge[0]['name'];
		$this->assertStringNotContainsString('/', $name);
		$this->assertStringNotContainsString('\\', $name);
		$this->assertStringNotContainsString("\0", $name);
		$this->assertDoesNotMatchRegularExpression('/[\x00-\x1f\x7f]/', $name);
		$this->assertStringStartsNotWith('.', $name);
		$this->assertNotSame('', $name);
	}

	public function testDateinameDirekt(): void {
		$this->assertSame('_.._etc_passwd', MimeLeser::dateiname('../../etc/passwd'));
		$this->assertSame('anhang', MimeLeser::dateiname(' .. '));
		$this->assertSame('Rechnung März.pdf', MimeLeser::dateiname('Rechnung März.pdf'));
		$this->assertSame(200, mb_strlen(MimeLeser::dateiname(str_repeat('ä', 300))));
	}

	public function testDateinameAusNameParameterUndRfc2231Fortsetzung(): void {
		$t = MimeLeser::lesen(self::mail(
			'Content-Type: application/pdf; name="vorgabe.pdf"',
			"Content-Disposition: attachment; filename*0*=UTF-8''Rechnung%20M; filename*1*=%C3%A4rz; filename*2=.pdf",
			'',
			'x',
		));
		$this->assertSame('Rechnung März.pdf', $t->dateiname);
		$t = MimeLeser::lesen(self::mail('Content-Type: application/pdf; name="vorgabe.pdf"', '', 'x'));
		$this->assertSame('vorgabe.pdf', $t->dateiname);
	}

	public function testEingebettetesBildMitContentId(): void {
		$png = base64_encode("\x89PNG\r\n\x1a\nkein echtes Bild");
		$m = self::inhalt(self::mail(
			'Content-Type: multipart/related; boundary=r',
			'',
			'--r',
			'Content-Type: text/html; charset=utf-8',
			'',
			'<img src="cid:logo@example.test">',
			'--r',
			'Content-Type: image/png',
			'Content-ID: <logo@example.test>',
			'Content-Transfer-Encoding: base64',
			'',
			$png,
			'--r--',
		));
		$this->assertArrayHasKey('logo@example.test', $m->cid);
		$this->assertSame([], $m->anhaenge, 'eingebettete Bilder sind keine Anhänge');
	}

	public function testWeitergeleiteteMailAlsAnhang(): void {
		$m = self::inhalt(self::mail(
			'Content-Type: multipart/mixed; boundary=w',
			'',
			'--w',
			'Content-Type: text/plain',
			'',
			'Weiterleitung',
			'--w',
			'Content-Type: message/rfc822',
			'',
			'Subject: =?UTF-8?Q?Urspr=C3=BCnglich?=',
			'From: c@example.test',
			'',
			'alter Text',
			'--w--',
		));
		$this->assertCount(1, $m->anhaenge);
		$this->assertSame('Ursprünglich.eml', $m->anhaenge[0]['name']);
		$this->assertSame('message/rfc822', $m->anhaenge[0]['typ']);
		$this->assertSame('alter Text', $m->anhaenge[0]['teil']->nachricht?->text());
	}

	private static function journalbericht(): string {
		return self::mail(
			'From: journal@example.test',
			'To: archiv@example.test',
			'Subject: Journalbericht',
			'X-MS-Exchange-Organization-Journal-Report: 1',
			'Delivered-To: archiv@example.test',
			'Content-Type: multipart/mixed; boundary=j',
			'',
			'--j',
			'Content-Type: text/plain',
			'',
			'Sender: erika@example.test',
			'Subject: Angebot',
			'Recipient: max@example.test, Expanded: vertrieb@example.test',
			'Recipient: geheim@example.test',
			'--j',
			'Content-Type: message/rfc822',
			'',
			'From: Erika <erika@example.test>',
			'To: vertrieb@example.test',
			'Subject: Angebot',
			'',
			'Original',
			'--j--',
		);
	}

	public function testExchangeJournalbericht(): void {
		$m = self::inhalt(self::journalbericht(), true);
		$this->assertTrue($m->journal);
		$this->assertSame('Angebot', $m->betreff);
		$this->assertSame('erika@example.test', $m->von['adresse'] ?? null);
		$this->assertSame('Original', $m->text);
		$this->assertSame(
			['archiv@example.test', 'erika@example.test', 'max@example.test', 'vertrieb@example.test', 'geheim@example.test'],
			$m->umschlag,
		);
	}

	/**
	 * Sicherheit-2 Nr. 23 (Angriff): Jemand schickt an ein normales Postfach eine Mail mit Journal-Kopf und eingebetteter
	 * Mail „von der Geschäftsführung“. Außerhalb von Journal-Postfächern wird nichts ausgepackt: angezeigt wird die
	 * äußere Mail, so wie sie wirklich ankam.
	 */
	public function testJournalKopfInNormalemPostfachWirdNichtAusgepackt(): void {
		$m = self::inhalt(self::journalbericht(), false);
		$this->assertFalse($m->journal);
		$this->assertSame('Journalbericht', $m->betreff);
		$this->assertSame('journal@example.test', $m->von['adresse'] ?? null);
		$this->assertNotContains('geheim@example.test', $m->umschlag);
	}

	public function testJournalKopfOhneEingebetteteMail(): void {
		$m = self::inhalt(self::mail('X-MS-Exchange-Organization-Journal-Report: 1', 'Subject: leer', '', 'x'), true);
		$this->assertFalse($m->journal);
		$this->assertSame('leer', $m->betreff);
	}

	public function testDatumMitKommentarUndUngueltig(): void {
		$this->assertSame(gmmktime(8, 0, 0, 12, 1, 2026), MailInhalt::datum('Tue, 1 Dec 2026 09:00:00 +0100 (CET)'));
		$this->assertNull(MailInhalt::datum('kein Datum'));
		$this->assertNull(MailInhalt::datum(null));
	}

	public function testBetreffWirdGekuerzt(): void {
		$m = self::inhalt('Subject: ' . str_repeat('ü', 800) . "\r\n\r\nx");
		$this->assertSame(500, mb_strlen($m->betreff));
	}

	public function testMimeTeilIstAnhang(): void {
		$t = new MimeTeil();
		$this->assertFalse($t->istAnhang(), 'text/plain ohne Namen');
		$t->typ = 'image/png';
		$this->assertTrue($t->istAnhang());
		$t->typ = 'text/plain';
		$t->disposition = 'attachment';
		$this->assertTrue($t->istAnhang());
		$t = new MimeTeil();
		$t->typ = 'multipart/mixed';
		$this->assertFalse($t->istAnhang());
		$t->teile = [new MimeTeil()];
		$this->assertFalse($t->istAnhang());
	}

	public function testContentIdOhneWinkel(): void {
		$t = MimeLeser::lesen("Content-ID:  <bild1@example.test> \r\n\r\nx");
		$this->assertSame('bild1@example.test', $t->contentId());
	}

	public function testKopfzeilenSindBegrenzt(): void {
		$roh = '';
		for ($i = 0; $i < 1500; $i++) {
			$roh .= "X-Feld: $i\r\n";
		}
		$t = MimeLeser::lesen($roh . "\r\nx");
		$this->assertCount(1000, $t->kopf['x-feld']);
	}

	/**
	 * Sicherheit-3 (Klasse von Nr. 71): ein Teil aus 30 MB kurzer Zeilen ohne Leerzeile ist ganz Kopf. Zerlegt wird
	 * nur das erste MB, der Speicher bleibt klein.
	 */
	public function testRiesigerKopfOhneLeerzeileSprengtDenSpeicherNicht(): void {
		$roh = str_repeat("a:b\n", 30 * 1024 * 1024 / 4);
		$vorher = memory_get_peak_usage();
		$t = MimeLeser::lesen($roh);
		$this->assertLessThan(64 * 1024 * 1024, memory_get_peak_usage() - $vorher);
		$this->assertLessThanOrEqual(1000, count($t->kopf['a'] ?? []));
	}
}
