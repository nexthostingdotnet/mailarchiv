<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Http;

use OCP\AppFramework\Http;
use OCP\AppFramework\Http\ICallbackResponse;
use OCP\AppFramework\Http\IOutput;
use OCP\AppFramework\Http\Response;

/**
 * Antwort, die ihren Inhalt erst beim Senden erzeugt (ZIP-Export als Datenstrom, ohne Zwischendatei).
 *
 * @template-extends Response<Http::STATUS_*, array<string, mixed>>
 */
class StromAntwort extends Response implements ICallbackResponse {
	/** @var callable(callable(string): void): void */
	private $erzeuger;

	/** @param callable(callable(string): void): void $erzeuger */
	public function __construct(callable $erzeuger, string $dateiname, string $typ) {
		parent::__construct();
		$this->erzeuger = $erzeuger;
		$this->addHeader('Content-Type', $typ);
		$this->addHeader('Content-Disposition', 'attachment; filename="' . rawurlencode($dateiname) . '"; filename*=UTF-8\'\'' . rawurlencode($dateiname));
		$this->addHeader('X-Accel-Buffering', 'no');
		$this->cacheFor(0);
	}

	#[\Override]
	public function callback(IOutput $output): void {
		if (function_exists('set_time_limit')) {
			@set_time_limit(0);
		}
		while (ob_get_level() > 0) {
			ob_end_clean();
		}
		($this->erzeuger)(function (string $d) use ($output): void {
			$output->setOutput($d);
			flush();
		});
	}
}
