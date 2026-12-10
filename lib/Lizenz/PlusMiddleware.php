<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later
// Lizenzpaket 1.0.0 – erzeugt aus pakete/lizenz/php/PlusMiddleware.php, nicht hier ändern (node ops/lizenz-kopieren.mjs)

namespace OCA\MailArchiv\Lizenz;

use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Middleware;
use OCP\AppFramework\OCSController;
use OCP\IRequest;

/**
 * Setzt #[Plus('…')] an Controller-Methoden serverseitig durch: Fehlt die Funktion, kommt der Controller gar nicht
 * erst dran. Registrierung in Application::register():
 *
 *   $context->registerMiddleware(\OCA\<App>\Lizenz\PlusMiddleware::class);
 *
 * Antwort mit HTTP 403 und den Daten {"fehler":"plus_noetig","funktion":"…"}:
 *  - normale Routen (Controller): als JSONResponse;
 *  - OCS-Routen (OCSController, #[ApiRoute]): als fertige OCS-Antwort im angefragten Format (json/xml), also
 *    {"ocs":{"meta":{…,"statuscode":403},"data":{"fehler":"plus_noetig","funktion":"…"}}}. Eine JSONResponse würde
 *    Nextclouds OCSMiddleware hier selbst umbauen und dabei an einem fehlenden „message“ scheitern (leere Seite statt
 *    403, gemeldet von Strang C). Das Format wird wie in Nextclouds OCSMiddleware bestimmt (sonst xml).
 *
 * @psalm-api
 */
class PlusMiddleware extends Middleware {
	public function __construct(
		private Lizenz $lizenz,
		private IRequest $request,
	) {
	}

	#[\Override]
	public function beforeController($controller, $methodName): void {
		$methode = new \ReflectionMethod($controller, $methodName);
		foreach ($methode->getAttributes(Plus::class) as $attribut) {
			$this->lizenz->verlange($attribut->newInstance()->funktion);
		}
	}

	#[\Override]
	public function afterException($controller, $methodName, \Exception $exception): Response {
		if (!$exception instanceof PlusNoetig) {
			throw $exception;
		}
		$daten = ['fehler' => 'plus_noetig', 'funktion' => $exception->funktion];
		if ($controller instanceof OCSController) {
			$format = $this->request->getFormat();
			if ($format === null || !$controller->isResponderRegistered($format)) {
				$format = 'xml';
			}
			return $controller->buildResponse(new DataResponse($daten, Http::STATUS_FORBIDDEN), $format);
		}
		return new JSONResponse($daten, Http::STATUS_FORBIDDEN);
	}
}
