<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Friedl & Friedl GbR (Nexthosting)
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\MailArchiv\Repair;

use OCA\MailArchiv\AppInfo\Application;
use OCP\App\IAppManager;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\IJobList;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Removes the background jobs of this app on uninstall, so that no orphaned jobs stay in the job list.
 * Nextcloud registers them again from info.xml when the app is installed or enabled.
 *
 * @psalm-api
 */
class HintergrundJobsEntfernen implements IRepairStep {
	public function __construct(
		private IAppManager $appManager,
		private IJobList $jobList,
	) {
	}

	#[\Override]
	public function getName(): string {
		return 'Remove background jobs of ' . Application::APP_ID;
	}

	#[\Override]
	public function run(IOutput $output): void {
		$info = $this->appManager->getAppInfo(Application::APP_ID) ?? [];
		/** @var mixed $jobs */
		$jobs = $info['background-jobs'] ?? [];
		if (is_array($jobs) && isset($jobs['job'])) {
			/** @var mixed $jobs */
			$jobs = $jobs['job'];
		}
		if (!is_array($jobs)) {
			$jobs = [$jobs];
		}
		$anzahl = 0;
		/** @var mixed $klasse */
		foreach ($jobs as $klasse) {
			if (is_string($klasse) && is_a($klasse, IJob::class, true) && str_starts_with($klasse, 'OCA\\MailArchiv\\')) {
				$this->jobList->remove($klasse);
				$anzahl++;
			}
		}
		$output->info($anzahl . ' background jobs removed.');
	}
}
