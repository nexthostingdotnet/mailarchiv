<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Tests\Unit\Controller;

use OCA\MailArchiv\Controller\ArchivApiController;
use OCA\MailArchiv\Lizenz\Lizenz;
use OCA\MailArchiv\Service\EinsichtService;
use OCA\MailArchiv\Service\GespeicherteSuche;
use OCA\MailArchiv\Service\LoeschService;
use OCA\MailArchiv\Service\MailService;
use OCA\MailArchiv\Service\PostfachService;
use OCA\MailArchiv\Service\RegelService;
use OCA\MailArchiv\Service\SucheService;
use OCA\MailArchiv\Service\Umfang;
use OCA\MailArchiv\Service\ZugriffService;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;

/**
 * Start-Endpunkt: Verwalter bekommen die Anzahl aller angebundenen Postfächer (für das Leerbild „angebunden, aber dir
 * nicht freigegeben“), alle anderen nicht – und niemand bekommt darüber Namen oder Adressen fremder Postfächer.
 */
class StartZaehlerTest extends TestCase {
	/** @return array<string, mixed> */
	private function start(bool $verwalter, int $gesamt, array $eigene): array {
		$nutzer = $this->createMock(IUser::class);
		$nutzer->method('getUID')->willReturn('kim');
		$sitzung = $this->createMock(IUserSession::class);
		$sitzung->method('getUser')->willReturn($nutzer);
		$zugriff = $this->createMock(ZugriffService::class);
		$zugriff->method('nutzerUmfang')->willReturn(new Umfang('kim', array_column($eigene, 'id')));
		$zugriff->method('istVerwalter')->willReturn($verwalter);
		$zugriff->method('istRevisor')->willReturn(false);
		$postfaecher = $this->createMock(PostfachService::class);
		$postfaecher->expects($verwalter ? $this->once() : $this->never())->method('anzahl')->willReturn($gesamt);
		$postfaecher->method('fuerNutzer')->willReturn($eigene);
		$einsicht = $this->createMock(EinsichtService::class);
		$einsicht->method('liste')->willReturn([]);
		$regeln = $this->createMock(RegelService::class);
		$regeln->method('klassen')->willReturn([]);
		$gespeichert = $this->createMock(GespeicherteSuche::class);
		$gespeichert->method('liste')->willReturn([]);
		$c = new ArchivApiController($this->createMock(IRequest::class), $sitzung, $zugriff, $this->createMock(SucheService::class),
			$this->createMock(MailService::class), $postfaecher, $regeln, $gespeichert, $einsicht,
			$this->createMock(LoeschService::class), $this->createMock(Lizenz::class));
		$d = $c->start()->getData();
		$this->assertIsArray($d);
		return $d;
	}

	public function testVerwalterOhneFreigabeSiehtNurDieZahl(): void {
		$d = $this->start(true, 2, []);
		$this->assertSame(2, $d['postfaecher_gesamt']);
		$this->assertSame([], $d['postfaecher']);
		$this->assertTrue($d['verwalter']);
	}

	public function testVerwalterOhnePostfach(): void {
		$this->assertSame(0, $this->start(true, 0, [])['postfaecher_gesamt']);
	}

	public function testNichtVerwalterBekommtKeineZahl(): void {
		$eigene = [['id' => 3, 'name' => 'Vertrieb', 'ordner' => []]];
		$d = $this->start(false, 5, $eigene);
		$this->assertNull($d['postfaecher_gesamt']);
		$this->assertSame($eigene, $d['postfaecher']);
	}
}
