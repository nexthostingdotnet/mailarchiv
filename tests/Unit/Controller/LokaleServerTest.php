<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Tests\Unit\Controller;

use OCA\MailArchiv\Controller\VerwaltungController;
use OCA\MailArchiv\Lizenz\Lizenz;
use OCA\MailArchiv\Notification\Melder;
use OCA\MailArchiv\Service\Konfig;
use OCA\MailArchiv\Service\PrueferService;
use OCA\MailArchiv\Service\ZugriffService;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * „Lokale Server erlauben“ öffnet den Weg ins interne Netz: nur volle Admins dürfen es umschalten, delegierte
 * Verwalter nicht. Standard ist aus.
 */
class LokaleServerTest extends TestCase {
	/** @var array<class-string, MockObject> */
	private array $m = [];

	private function controller(bool $admin, bool $erlaubtJetzt): VerwaltungController {
		$args = [];
		$ctor = (new \ReflectionClass(VerwaltungController::class))->getConstructor();
		$this->assertNotNull($ctor);
		foreach ($ctor->getParameters() as $p) {
			$typ = $p->getType();
			$this->assertInstanceOf(\ReflectionNamedType::class, $typ);
			/** @var class-string $name */
			$name = $typ->getName();
			$this->m[$name] = $this->createMock($name);
			$args[] = $this->m[$name];
		}
		$nutzer = $this->createMock(IUser::class);
		$nutzer->method('getUID')->willReturn('verwalter');
		$this->m[IUserSession::class]->method('getUser')->willReturn($nutzer);
		$this->m[IGroupManager::class]->method('isAdmin')->with('verwalter')->willReturn($admin);
		$this->m[Konfig::class]->method('lokaleServerErlaubt')->willReturn($erlaubtJetzt);
		$this->m[Konfig::class]->method('alle')->willReturn(['lokale_server' => $erlaubtJetzt, 'auto_loeschen' => true, 'revisor_gruppe' => 'revision',
			'siegel_empfaenger' => 'siegel@example.test, zweit@example.test']);
		$this->m[Lizenz::class]->method('hat')->willReturn(true);
		$this->m[ZugriffService::class]->method('gruppeGibtEs')->willReturn(true);
		return new VerwaltungController(...$args);
	}

	/**
	 * Sicherheit-2 Nr. 8 (Angriff): Ein delegierter Verwalter setzt die Revisionsgruppe auf seine eigene Gruppe (dann
	 * dürfte er Einsicht beantragen), schaltet automatisches Löschen an oder leitet die Tagessiegel an sich um.
	 *
	 * @return list<array{array<string, mixed>}>
	 */
	public static function schutzEinstellungen(): array {
		return [
			[['revisor_gruppe' => 'verwaltung']],
			[['auto_loeschen' => false]],
			[['siegel_empfaenger' => 'angreifer@example.test']],
		];
	}

	/** @param array<string, mixed> $e */
	#[DataProvider('schutzEinstellungen')]
	public function testDelegierterAendertSchutzEinstellungNicht(array $e): void {
		$c = $this->controller(false, false);
		$this->m[Konfig::class]->expects($this->never())->method('setzen');
		$r = $c->einstellungen($e);
		$this->assertSame(403, $r->getStatus());
		$this->assertSame(['fehler' => 'nur_admin'], $r->getData());
	}

	public function testUnveraenderteSchutzwerteInAndererSchreibweiseStoerenNicht(): void {
		$c = $this->controller(false, false);
		$this->m[Konfig::class]->expects($this->once())->method('setzen');
		$this->assertSame(200, $c->einstellungen(['revisor_gruppe' => ' revision ', 'siegel_empfaenger' => 'Siegel@example.test,zweit@example.test', 'tagesgrenze' => 1000])->getStatus());
	}

	/** Sicherheit-2 Nr. 8 (Angriff): Ein delegierter Verwalter legt sich einen Prüferzugang über das ganze Archiv an. */
	public function testDelegierterLegtKeinenPrueferAn(): void {
		$c = $this->controller(false, false);
		$this->m[PrueferService::class]->expects($this->never())->method('anlegen');
		$r = $c->prueferAnlegen('Ich selbst', 30, ['adressen' => ['chef@example.test']], true);
		$this->assertSame(403, $r->getStatus());
		$this->assertSame(['fehler' => 'nur_admin'], $r->getData());
	}

	public function testAdminLegtPrueferAnUndAndereAdminsErfahrenEs(): void {
		$c = $this->controller(true, false);
		$this->m[PrueferService::class]->method('anlegen')->willReturn(['id' => 7, 'passwort' => 'x', 'token' => 't']);
		$this->m[Melder::class]->expects($this->once())->method('prueferAngelegt')->with(7, 'verwalter');
		$this->assertSame(200, $c->prueferAnlegen('Betriebsprüfung', 30, ['adressen' => ['a@example.test']], false)->getStatus());
	}

	public function testDelegierterDarfNichtEinschalten(): void {
		$c = $this->controller(false, false);
		$this->m[Konfig::class]->expects($this->never())->method('setzen');
		$r = $c->einstellungen(['lokale_server' => true]);
		$this->assertSame(403, $r->getStatus());
		$this->assertSame(['fehler' => 'nur_admin'], $r->getData());
	}

	public function testDelegierterDarfNichtAusschalten(): void {
		$c = $this->controller(false, true);
		$this->m[Konfig::class]->expects($this->never())->method('setzen');
		$this->assertSame(403, $c->einstellungen(['lokale_server' => false])->getStatus());
	}

	public function testDelegierterDarfAndereEinstellungenMitUnveraendertemWert(): void {
		// Die Oberfläche schickt immer alle Felder; der unveränderte Wert darf nicht stören
		$c = $this->controller(false, false);
		$this->m[Konfig::class]->expects($this->once())->method('setzen');
		$this->assertSame(200, $c->einstellungen(['lokale_server' => false, 'auto_loeschen' => true])->getStatus());
	}

	public function testAdminDarfEinschalten(): void {
		$c = $this->controller(true, false);
		$this->m[Konfig::class]->expects($this->once())->method('setzen')->with(['lokale_server' => true]);
		$this->assertSame(200, $c->einstellungen(['lokale_server' => true])->getStatus());
	}
}
