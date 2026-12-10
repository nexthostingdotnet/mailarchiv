<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Controller;

use OCA\MailArchiv\Abholung\ImapFehler;
use OCA\MailArchiv\Lizenz\Lizenz;
use OCA\MailArchiv\OAuth\OAuthFehler;
use OCA\MailArchiv\Service\PlusNoetig;
use OCA\MailArchiv\Service\Verboten;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataResponse;

/**
 * Einheitliche Antworten der API:
 * - Plus fehlt → 403 {fehler: plus_noetig, funktion}; Paket voll (Plus an, Plätze belegt) → 403 {fehler: paket_voll}
 * - fremde oder unbekannte Mail → 404 (nie 403, damit die Existenz nicht verraten wird)
 * - falsche Eingabe → 400 {fehler: <code>}; Verbindungsfehler → 422 {fehler, server}
 * Fehlertexte enthalten nie Zugangsdaten (ImapFehler/OAuthFehler sind bereinigt).
 */
trait Antworten {
	abstract protected function lizenz(): Lizenz;

	/** Plus-Prüfung am Anfang jeder Plus-Route. null = erlaubt. */
	protected function ohnePlus(string $funktion): ?DataResponse {
		return $this->lizenz()->hat($funktion) ? null : self::plusNoetig($funktion);
	}

	protected static function plusNoetig(string $funktion): DataResponse {
		return new DataResponse(['fehler' => 'plus_noetig', 'funktion' => $funktion], Http::STATUS_FORBIDDEN);
	}

	protected static function nichtGefunden(): DataResponse {
		return new DataResponse(['fehler' => 'nicht_gefunden'], Http::STATUS_NOT_FOUND);
	}

	/** @param callable(): (DataResponse|array|null) $f */
	protected function ausfuehren(callable $f): DataResponse {
		try {
			$r = $f();
			if ($r instanceof DataResponse) {
				return $r;
			}
			return new DataResponse($r ?? ['ok' => true]);
		} catch (PlusNoetig $e) {
			if ($e->funktion === 'postfaecher' && $this->lizenz()->hat('postfaecher')) {
				return new DataResponse(['fehler' => 'paket_voll', 'funktion' => 'postfaecher'], Http::STATUS_FORBIDDEN);
			}
			return self::plusNoetig($e->funktion);
		} catch (Verboten $e) {
			return new DataResponse(['fehler' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		} catch (ImapFehler $e) {
			return new DataResponse(['fehler' => $e->getMessage(), 'server' => $e->serverText()], Http::STATUS_UNPROCESSABLE_ENTITY);
		} catch (OAuthFehler $e) {
			return new DataResponse(['fehler' => $e->getMessage(), 'server' => $e->anbieterCode], Http::STATUS_UNPROCESSABLE_ENTITY);
		} catch (\InvalidArgumentException $e) {
			$code = (string)preg_replace('/[^a-z0-9_]/', '', $e->getMessage());
			return new DataResponse(['fehler' => $code !== '' ? $code : 'eingabe'], Http::STATUS_BAD_REQUEST);
		}
	}
}
