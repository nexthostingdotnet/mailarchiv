<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Datei;

/**
 * Fester Fehlercode des Dateiarchivs als Meldung: plus_noetig, kontingent, zu_gross, leer, nicht_lesbar, speicher,
 * belegt. Nie ein Pfad oder Inhalt in der Meldung.
 */
final class DateiFehler extends \RuntimeException {
}
