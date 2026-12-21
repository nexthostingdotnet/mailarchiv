<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Zeitstempel;

/**
 * Eingebaute Zeitstempelstelle: timestamp.nexthosting.net mit eigener Wurzel „Nexthosting Timestamp Root CA 2026“.
 * Die Wurzel kommt aus dem Dienst-Repo (dienste/zeitstempel/) und wird nur mit einem App-Update getauscht. Solange sie
 * hier leer ist, ist die eingebaute Stelle nicht nutzbar (eine eigene Stelle geht trotzdem).
 * SHA-256 (DER): 30:82:7B:48:98:AE:26:96:1E:FA:9B:F1:2F:F1:DA:08:FA:4D:56:26:F1:8B:12:0D:71:3B:76:AC:83:A0:2E:55
 */
final class Wurzel {
	public const URL = 'https://timestamp.nexthosting.net/';
	public const NAME = 'timestamp.nexthosting.net';
	public const NEXTHOSTING = <<<'PEM'
-----BEGIN CERTIFICATE-----
MIIFvDCCA6SgAwIBAgIQDGrzLrbVNoLDNac18mQgYzANBgkqhkiG9w0BAQsFADBm
MQswCQYDVQQGEwJERTEqMCgGA1UECgwhRnJpZWRsICYgRnJpZWRsIEdiUiAoTmV4
dGhvc3RpbmcpMSswKQYDVQQDDCJOZXh0aG9zdGluZyBUaW1lc3RhbXAgUm9vdCBD
QSAyMDI2MB4XDTI2MTIyMTIwMDMzM1oXDTQ2MTIyMTIwMDMzM1owZjELMAkGA1UE
BhMCREUxKjAoBgNVBAoMIUZyaWVkbCAmIEZyaWVkbCBHYlIgKE5leHRob3N0aW5n
KTErMCkGA1UEAwwiTmV4dGhvc3RpbmcgVGltZXN0YW1wIFJvb3QgQ0EgMjAyNjCC
AiIwDQYJKoZIhvcNAQEBBQADggIPADCCAgoCggIBALIwBLta7+y5ppSwh+b/5Uok
tcESFv1UCkM6tmDhxOz84mCt+o/QBM7zR7sMfgLTcDBhwJSmW3aUWDpiInRs/qLM
ATyBIJ2u4fpVGkfkG0inl8FCBvUj+TfrPYTTSYfMCBBBjfqwmsUTCBD2968gTZIO
fSzPWDzdLPkegp4YP6Au6k7tOdaYccZuqz1Y+nZSK06H4UOk/mN/YtoZ04w7uNdR
pBV94hrUDnAuJeU+o9qSeP3/3ixIGLXh+NCRd6KUuN6tKCCjqieWaC/xnY629Zbl
oYNXfonxgfWY8dMAMoDs5ASMZzyI/RUUvJbQ/7QpnTRpnOrhPFKExqh7hFHZrbzX
U8bnsHnNI4MI+iGhcEJ14BwJTvVKnPu8d4RvHiHgcFwWP4CaUKIlq5+IU8GlWM2s
NPUD9bEOiZjQFf334RMk2uD1+sK8Km4oDL16qUkA5aiYLscXVUEfGO8/cN6u10vh
Kx/zWK4mq3cRd46HYIsVueubJ0LtDLfcVlaTW3ztYG/QPKVQ7jRPWe9u+hxa2End
Bk7P80fUeF0m0PBFK/5oe5U3sC1lFUbQPS2w0Q9S1eUOPQC+yrzfwBiKlAf93OUi
REGTDCZrAjmaG5GljY/Zv+eQShykWQtKRtIgvOgld79JVTle6cmcGHo28++m/V6X
5Pq61AqFFU2EUhR9omhPAgMBAAGjZjBkMB0GA1UdDgQWBBQ89Q69/dU9D4oZcVCv
DXXhGKGk2jAfBgNVHSMEGDAWgBQ89Q69/dU9D4oZcVCvDXXhGKGk2jASBgNVHRMB
Af8ECDAGAQH/AgEAMA4GA1UdDwEB/wQEAwIBBjANBgkqhkiG9w0BAQsFAAOCAgEA
OnIm4eY0/m6y1RT6zL+fqx7WzST/LC3SJ4OJ8SgaoDOYYKYpL08qpIkY/LnFZaeo
1QG0mYgR1BoplNsdA97FGW8HdoXSQF80UwR0VIqtn89dmE6bSeEf4V1FQdf98QuA
mazu5Q714BOVgj0BwneSKZRZD+AQF5uVy7Qa9W9wbxlUl607WNpKXTqMmNXEfcZw
NO4cRAVDmWOROuJ4LUotktq9BZHpuFj51nYFKzm5/Pg8vURf+SOfwmlMLDI63Qrm
Mzhd0oyVJGAwpfliSMVxGRvrZ0boLcbeKpzMImbOMgcFIvydpORA8loXgvRh2Gdy
Hf7FRHXAMfBalV6PMO8aXQ1phi5Shm5MWVCX13o/hNLD33Rm735mxJK/R4F1vmW1
WwfuOsGY26fwVnxUMe3JFJAyRRb4Lq6diDndqizwPQfDbKK4lMdKCWI601JNCF79
hqXD6ZgwugPBC0yn3+ooX72qiqYyguB5ootJY/SqAdyw+UyNSNST2+Vb5suxIXjl
Io6qq7zDIYSgefBPiT13a58YP0MbTQIwtxsQGBX2SwSO9HH6EilGFiKbwzgM8I54
arvHbHVQKj6UYhs57f0pVmuMHvneSJ45shN8drv+6eWKbI9REWlnYRgPVdhM8ZOF
+TK5stIdsw9EXO/igbthGvgwB5XRwbnJsbbbhtYh08k=
-----END CERTIFICATE-----
PEM;
}
