<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.1.0 – erzeugt aus pakete/lizenz/tests/PlusRoutenTest.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Tests\Unit\Lizenz;

use OCA\MailArchiv\Lizenz\FunktionenQuelle;
use OCA\MailArchiv\Lizenz\Gratis;
use OCA\MailArchiv\Lizenz\Lizenz;
use OCA\MailArchiv\Lizenz\Plus;
use OCA\MailArchiv\Lizenz\PlusMiddleware;
use OCA\MailArchiv\Lizenz\PlusNoetig;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\OCSController;
use OCP\IL10N;
use OCP\IRequest;

/**
 * Prüfung LIZENZ-1, Befund 8: Plus wird serverseitig an der Aktion durchgesetzt, nicht nur in der Oberfläche.
 *  - Jede öffentliche Methode jedes Controllers der App trägt #[Plus('…')] oder #[Gratis] (sonst rot).
 *  - Jede in #[Plus] genannte Funktion ist eine echte Plus-Funktion der App: in der App-Kopie aus
 *    OCA\<App>\Plus\Funktionen::plusFunktionen(), nur in der Paketquelle (ohne diese Klasse) aus der Test-Quelle f1/f2/f3.
 *  - PlusMiddleware lässt ohne Funktion nichts durch und antwortet 403 {"fehler":"plus_noetig"}.
 */
class PlusRoutenTest extends LizenzTestCase {
	/** @return list<class-string> alle Controller der App (in der Paketquelle nur der LizenzController) */
	private function controller(): array {
		$ordner = is_dir(__DIR__ . '/../../../lib/Controller') ? __DIR__ . '/../../../lib/Controller' : __DIR__ . '/../php/Controller';
		$klassen = [];
		foreach (glob($ordner . '/*.php') ?: [] as $datei) {
			$klasse = 'OCA\\' . explode('\\', Lizenz::class)[1] . '\\Controller\\' . basename($datei, '.php');
			if (class_exists($klasse) && is_subclass_of($klasse, Controller::class)) {
				$klassen[] = $klasse;
			}
		}
		$this->assertNotEmpty($klassen, 'keine Controller gefunden in ' . $ordner);
		return $klassen;
	}

	/**
	 * Die echte Funktionen-Klasse der App (lib/Plus/Funktionen.php); in der Paketquelle gibt es sie nicht.
	 *
	 * @return class-string<FunktionenQuelle>|null
	 */
	private function funktionenKlasse(): ?string {
		$klasse = 'OCA\\' . explode('\\', Lizenz::class)[1] . '\\Plus\\Funktionen';
		return class_exists($klasse) && is_subclass_of($klasse, FunktionenQuelle::class) ? $klasse : null;
	}

	/**
	 * Plus-Namen aus einer FunktionenQuelle-Klasse. Abhängigkeiten im Konstruktor (z. B. IL10N) werden durch Attrappen
	 * ersetzt; gebraucht werden nur die Schlüssel von plusFunktionen(), die übersetzten Texte spielen keine Rolle.
	 *
	 * @param class-string<FunktionenQuelle> $klasse
	 * @return list<string>
	 */
	private function plusNamenAus(string $klasse): array {
		$r = new \ReflectionClass($klasse);
		$args = [];
		foreach ($r->getConstructor()?->getParameters() ?? [] as $p) {
			$typ = $p->getType();
			if ($p->isDefaultValueAvailable()) {
				$args[] = $p->getDefaultValue();
			} elseif ($typ instanceof \ReflectionNamedType && !$typ->isBuiltin()) {
				/** @var class-string $name */
				$name = $typ->getName();
				$args[] = $this->createMock($name);
			} else {
				$this->fail($klasse . ': Konstruktor-Parameter $' . $p->getName() . ' lässt sich im Test nicht ersetzen');
			}
		}
		$quelle = $r->newInstanceArgs($args);
		return array_map(static fn (int|string $n): string => (string)$n, array_keys($quelle->plusFunktionen()));
	}

	/**
	 * Fehler einer Liste von Controllern gegen die erlaubten Plus-Namen (leer = in Ordnung).
	 *
	 * @param list<class-string> $klassen
	 * @param list<string> $plusNamen
	 * @return list<string>
	 */
	private function routenFehler(array $klassen, array $plusNamen): array {
		$fehler = [];
		foreach ($klassen as $klasse) {
			foreach ((new \ReflectionClass($klasse))->getMethods(\ReflectionMethod::IS_PUBLIC) as $m) {
				if ($m->getDeclaringClass()->getName() !== $klasse || $m->isConstructor() || $m->isStatic()) {
					continue;
				}
				$plus = $m->getAttributes(Plus::class);
				$gratis = $m->getAttributes(Gratis::class);
				$name = $klasse . '::' . $m->getName();
				if (!($plus !== [] xor $gratis !== [])) {
					$fehler[] = "$name braucht genau eines von #[Plus('…')] oder #[Gratis]";
				}
				foreach ($plus as $a) {
					$f = $a->newInstance()->funktion;
					if (!in_array($f, $plusNamen, true)) {
						$fehler[] = "$name: #[Plus('$f')] ist keine Plus-Funktion der App";
					}
				}
			}
		}
		return $fehler;
	}

	public function testJedeAktionIstPlusOderGratis(): void {
		$funktionen = $this->funktionenKlasse();
		$plusNamen = $funktionen !== null
			? $this->plusNamenAus($funktionen)
			: array_keys($this->quelle()->plusFunktionen()); // nur Paketquelle: Test-Quelle f1/f2/f3
		$this->assertNotEmpty($plusNamen, 'keine Plus-Funktionen gefunden');
		$this->assertSame([], $this->routenFehler($this->controller(), $plusNamen));
	}

	/** Fehlerfall aus Strang A: Attrappen-App mit echtem #[Plus('x')] und eigener Funktionen-Klasse (mit IL10N). */
	public function testAttrappenAppMitEchtemPlus(): void {
		$funktionen = new class($this->createMock(IL10N::class)) implements FunktionenQuelle {
			public function __construct(
				private IL10N $l,
			) {
			}

			#[\Override]
			public function plusFunktionen(): array {
				return ['x' => $this->l->t('Funktion X')];
			}

			#[\Override]
			public function plaetzeAusStufe(string $stufe): ?int {
				return null;
			}

			#[\Override]
			public function plaetzeBezeichnung(): ?string {
				return null;
			}

			#[\Override]
			public function plaetzeGenutzt(): ?int {
				return null;
			}
		};
		$controller = new class($this->createMock(IRequest::class)) extends Controller {
			public function __construct(IRequest $r) {
				parent::__construct('attrappe', $r);
			}

			#[Plus('x')]
			public function mitX(): JSONResponse {
				return new JSONResponse([]);
			}

			#[Gratis]
			public function frei(): JSONResponse {
				return new JSONResponse([]);
			}
		};
		$namen = $this->plusNamenAus($funktionen::class);
		$this->assertSame(['x'], $namen);
		$this->assertSame([], $this->routenFehler([$controller::class], $namen));
		// Gegenprobe: gegen die Test-Quelle f1/f2/f3 (der alte Fehler) wäre genau dieser Fall rot
		$this->assertSame(
			[$controller::class . "::mitX: #[Plus('x')] ist keine Plus-Funktion der App"],
			$this->routenFehler([$controller::class], array_keys($this->quelle()->plusFunktionen())),
		);
	}

	public function testAktionOhneAttributIstRot(): void {
		$controller = new class($this->createMock(IRequest::class)) extends Controller {
			public function __construct(IRequest $r) {
				parent::__construct('attrappe', $r);
			}

			public function ohne(): JSONResponse {
				return new JSONResponse([]);
			}
		};
		$this->assertCount(1, $this->routenFehler([$controller::class], ['x']));
	}

	public function testMiddlewareSperrtOhneFunktion(): void {
		$controller = new class($this->createMock(IRequest::class)) extends Controller {
			public function __construct(IRequest $r) {
				parent::__construct('test', $r);
			}

			#[Plus('f1')]
			public function mitF1(): JSONResponse {
				return new JSONResponse([]);
			}

			#[Plus('gibtsnicht')]
			public function mitFremd(): JSONResponse {
				return new JSONResponse([]);
			}

			#[Gratis]
			public function frei(): JSONResponse {
				return new JSONResponse([]);
			}
		};
		// ohne Lizenz: alles mit #[Plus] gesperrt, #[Gratis] frei
		$mw = $this->middleware();
		$mw->beforeController($controller, 'frei');
		try {
			$mw->beforeController($controller, 'mitF1');
			$this->fail('ohne Lizenz durchgelassen');
		} catch (PlusNoetig $e) {
			$antwort = $mw->afterException($controller, 'mitF1', $e);
			$this->assertSame(403, $antwort->getStatus());
			$this->assertInstanceOf(JSONResponse::class, $antwort);
			$this->assertSame(['fehler' => 'plus_noetig', 'funktion' => 'f1'], $antwort->getData());
		}
		// mit Abo: f1 frei, eine nicht enthaltene Funktion weiter gesperrt
		[$dienst] = $this->dienst();
		$dienst->schluesselSetzen($this->kaufSchluessel());
		$mw = $this->middleware();
		$mw->beforeController($controller, 'mitF1');
		$this->expectException(PlusNoetig::class);
		$mw->beforeController($controller, 'mitFremd');
	}

	public function testAndereAusnahmenLaufenDurch(): void {
		$mw = $this->middleware();
		$controller = $this->createMock(Controller::class);
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('anders');
		$mw->afterException($controller, 'x', new \RuntimeException('anders'));
	}

	private function middleware(?string $format = null): PlusMiddleware {
		$request = $this->createMock(IRequest::class);
		$request->method('getFormat')->willReturn($format);
		return new PlusMiddleware($this->lizenz(), $request);
	}

	/** OCS-Controller, dessen buildResponse festhält, was die Middleware übergibt (die OC-Klassen V1/V2Response fehlen im Test). */
	private function ocsController(): OCSController {
		return new class('attrappe', $this->createMock(IRequest::class)) extends OCSController {
			/** @var list<array{0: mixed, 1: mixed}> */
			public array $gebaut = [];

			#[Plus('f1')]
			public function mitF1(): DataResponse {
				return new DataResponse([]);
			}

			#[\Override]
			public function buildResponse($response, $format = 'xml') {
				$this->gebaut[] = [$response, $format];
				return new DataResponse(['gebaut' => $format], Http::STATUS_FORBIDDEN);
			}
		};
	}

	/** Strang C: OCS-Routen bekommen eine echte OCS-Antwort (403, plus_noetig) statt einer JSONResponse. */
	public function testOcsRouteBekommtOcsAntwort(): void {
		foreach (['json' => 'json', 'xml' => 'xml', '' => 'xml', 'csv' => 'xml'] as $angefragt => $erwartet) {
			$controller = $this->ocsController();
			$mw = $this->middleware($angefragt === '' ? null : $angefragt);
			try {
				$mw->beforeController($controller, 'mitF1');
				$this->fail('ohne Lizenz durchgelassen');
			} catch (PlusNoetig $e) {
				$antwort = $mw->afterException($controller, 'mitF1', $e);
			}
			$this->assertNotInstanceOf(JSONResponse::class, $antwort);
			$this->assertCount(1, $controller->gebaut);
			[$daten, $format] = $controller->gebaut[0];
			$this->assertSame($erwartet, $format, "Format bei '$angefragt'");
			$this->assertInstanceOf(DataResponse::class, $daten);
			$this->assertSame(Http::STATUS_FORBIDDEN, $daten->getStatus());
			$this->assertSame(['fehler' => 'plus_noetig', 'funktion' => 'f1'], $daten->getData());
		}
	}

	public function testNormaleRouteBekommtJson(): void {
		$controller = new class($this->createMock(IRequest::class)) extends Controller {
			public function __construct(IRequest $r) {
				parent::__construct('attrappe', $r);
			}

			#[Plus('f2')]
			public function mitF2(): JSONResponse {
				return new JSONResponse([]);
			}
		};
		$antwort = $this->middleware('json')->afterException($controller, 'mitF2', new PlusNoetig('f2'));
		$this->assertInstanceOf(JSONResponse::class, $antwort);
		$this->assertSame(Http::STATUS_FORBIDDEN, $antwort->getStatus());
		$this->assertSame(['fehler' => 'plus_noetig', 'funktion' => 'f2'], $antwort->getData());
	}
}
