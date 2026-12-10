<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\OAuth;

/**
 * JWT (RS256) für Google-Dienstkonten mit domainweiter Delegierung: iss = Dienstkonto, sub = Postfach,
 * aud = Token-Adresse, höchstens 1 Stunde gültig. Signiert mit openssl (kein eigenes Krypto).
 */
final class Jwt {
	public static function googleDienstkonto(string $dienstkonto, #[\SensitiveParameter] string $privaterSchluessel, string $postfach, string $scope, string $aud, int $jetzt): string {
		$kopf = self::b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
		$inhalt = self::b64(json_encode([
			'iss' => $dienstkonto,
			'sub' => $postfach,
			'scope' => $scope,
			'aud' => $aud,
			'iat' => $jetzt,
			'exp' => $jetzt + 3600,
		], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
		$schluessel = openssl_pkey_get_private($privaterSchluessel);
		if ($schluessel === false) {
			throw new OAuthFehler('dienstkonto_schluessel');
		}
		$signatur = '';
		if (!openssl_sign($kopf . '.' . $inhalt, $signatur, $schluessel, OPENSSL_ALGO_SHA256)) {
			throw new OAuthFehler('dienstkonto_signatur');
		}
		return $kopf . '.' . $inhalt . '.' . self::b64($signatur);
	}

	public static function b64(string $s): string {
		return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
	}
}
