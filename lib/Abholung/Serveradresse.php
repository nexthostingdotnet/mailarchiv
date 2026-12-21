<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Abholung;

/**
 * Schutz vor Anfragen an interne Netze (SSRF) beim Verbinden mit einem IMAP-Server.
 *
 * Der Name wird hier einmal aufgelöst; ist auch nur eine der Adressen privat, lokal oder Link-Local, wird abgelehnt.
 * Verbunden wird danach genau mit der geprüften IP (der Name dient nur noch für SNI und die Zertifikatsprüfung).
 * So kann ein DNS-Eintrag zwischen Prüfung und Verbindung nicht auf eine interne Adresse umspringen (DNS-Rebinding).
 * Admins können lokale Server ausdrücklich erlauben (Einstellung „lokale Server erlauben“, Standard aus).
 */
class Serveradresse {
	/** Gesperrte Netze (IPv4 und IPv6), Präfixlänge in Bit. @var list<array{string, int<0, 128>}> */
	public const GESPERRT = [
		['0.0.0.0', 8],
		['10.0.0.0', 8],
		['100.64.0.0', 10],      // Carrier-Grade-NAT
		['127.0.0.0', 8],
		['169.254.0.0', 16],
		['172.16.0.0', 12],
		['192.0.0.0', 24],       // IETF-Protokollzuweisungen
		['192.0.2.0', 24],       // Dokumentation
		['192.168.0.0', 16],
		['198.18.0.0', 15],      // Messnetze
		['198.51.100.0', 24],    // Dokumentation
		['203.0.113.0', 24],     // Dokumentation
		['192.88.99.0', 24],     // 6to4-Relay (veraltet)
		['224.0.0.0', 4],        // Multicast
		['240.0.0.0', 4],        // reserviert, samt 255.255.255.255
		['::', 96],              // ::, ::1 und die veralteten IPv4-kompatiblen Adressen ::a.b.c.d
		['64:ff9b:1::', 48],     // NAT64 für lokale Netze (Ziel-IPv4 nicht sicher ablesbar)
		['100::', 64],           // Verwerfen
		['2001::', 32],          // Teredo (Ziel-IPv4 nicht prüfbar)
		['2001:db8::', 32],      // Dokumentation
		['fc00::', 7],
		['fe80::', 10],
		['fec0::', 10],          // Site-Local (veraltet)
		['ff00::', 8],           // Multicast
	];

	/** @var \Closure(string): list<string> */
	private \Closure $aufloeser;

	/** @param (callable(string): list<string>)|null $aufloeser Name → IP-Adressen (für Tests austauschbar) */
	public function __construct(?callable $aufloeser = null) {
		$this->aufloeser = $aufloeser !== null ? \Closure::fromCallable($aufloeser) : self::dnsAufloesen(...);
	}

	/**
	 * Name prüfen und auflösen.
	 *
	 * @return string die IP, mit der verbunden werden muss
	 * @throws ImapFehler host (ungültiger Name), aufloesung (kein Eintrag), lokal (gesperrte Adresse)
	 */
	public function pruefen(string $host, bool $lokalErlaubt): string {
		$host = strtolower(trim($host));
		if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
			$host = substr($host, 1, -1);
		}
		if ($host === '' || strlen($host) > 253) {
			throw new ImapFehler('host');
		}
		$ips = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : ($this->aufloeser)($host);
		$ips = array_values(array_filter($ips, fn (string $ip): bool => filter_var($ip, FILTER_VALIDATE_IP) !== false));
		if ($ips === []) {
			throw new ImapFehler('aufloesung');
		}
		if (!$lokalErlaubt) {
			foreach ($ips as $ip) {
				if (self::gesperrt($ip)) {
					throw new ImapFehler('lokal');
				}
			}
		}
		// IPv4 zuerst (am verlässlichsten erreichbar), sonst die erste IPv6
		foreach ($ips as $ip) {
			if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
				return $ip;
			}
		}
		return $ips[0];
	}

	/** Liegt die IP in einem gesperrten Netz? IPv4-gemappte IPv6-Adressen (::ffff:a.b.c.d) zählen als IPv4. */
	public static function gesperrt(string $ip): bool {
		$bin = @inet_pton($ip);
		if ($bin === false) {
			return true;
		}
		if (strlen($bin) === 16 && str_starts_with($bin, str_repeat("\0", 10) . "\xff\xff")) {
			$bin = substr($bin, 12);
		} elseif (strlen($bin) === 16 && str_starts_with($bin, "\x00\x64\xff\x9b" . str_repeat("\0", 8))) {
			// NAT64 (64:ff9b::/96): die eingebettete IPv4-Adresse zählt
			$bin = substr($bin, 12);
		} elseif (strlen($bin) === 16 && str_starts_with($bin, "\x20\x02")) {
			// 6to4 (2002::/16): die eingebettete IPv4-Adresse zählt
			$bin = substr($bin, 2, 4);
		}
		foreach (self::GESPERRT as [$netz, $bits]) {
			$nb = inet_pton($netz);
			if ($nb === false || strlen($nb) !== strlen($bin)) {
				continue;
			}
			if (self::imNetz($bin, $nb, $bits)) {
				return true;
			}
		}
		return false;
	}

	/** @param int<0, 128> $bits */
	private static function imNetz(string $ip, string $netz, int $bits): bool {
		$ganz = intdiv($bits, 8);
		if (substr($ip, 0, $ganz) !== substr($netz, 0, $ganz)) {
			return false;
		}
		$rest = $bits % 8;
		if ($rest === 0) {
			return true;
		}
		$maske = (0xff << (8 - $rest)) & 0xff;
		return (ord($ip[$ganz]) & $maske) === (ord($netz[$ganz]) & $maske);
	}

	/** Ziel für stream_socket_client: IPv6 in eckigen Klammern. */
	public static function ziel(string $ip): string {
		return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? '[' . $ip . ']' : $ip;
	}

	/** @return list<string> A- und AAAA-Einträge; /etc/hosts wird über gethostbynamel mitgelesen. */
	private static function dnsAufloesen(string $host): array {
		$ips = [];
		$v4 = @gethostbynamel($host);
		if (is_array($v4)) {
			$ips = $v4;
		}
		$v6 = @dns_get_record($host, DNS_AAAA);
		if (is_array($v6)) {
			foreach ($v6 as $r) {
				if (isset($r['ipv6']) && is_string($r['ipv6'])) {
					$ips[] = $r['ipv6'];
				}
			}
		}
		return array_values(array_unique($ips));
	}
}
