<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Service;

/**
 * Eine Aktion, die diese Person nicht ausführen darf (z. B. sich selbst Zugriff geben, Vier-Augen-Regel).
 * Controller antworten mit 403 und dem Code als „fehler“.
 */
class Verboten extends \RuntimeException {
}
