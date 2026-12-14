<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Restic Mount contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ResticMount\Service;

use OCA\ResticMount\AppInfo\Application;
use OCP\IConfig;

/**
 * Configuration for automatic removal of inactive personal mounts.
 */
class ExpiryService {
	public const CONFIG_KEY = 'auto_unmount_minutes';
	public const MAX_MINUTES = 525600; // one year

	public function __construct(
		private readonly IConfig $config,
	) {
	}

	/**
	 * Zero disables automatic unmounting.
	 */
	public function getTimeoutMinutes(): int {
		return max(0, min(
			self::MAX_MINUTES,
			(int)$this->config->getAppValue(Application::APP_ID, self::CONFIG_KEY, '0')
		));
	}

	public function setTimeoutMinutes(int $minutes): void {
		$minutes = max(0, min(self::MAX_MINUTES, $minutes));
		$this->config->setAppValue(Application::APP_ID, self::CONFIG_KEY, (string)$minutes);
	}

	public function getCutoffTimestamp(int $now): ?int {
		$minutes = $this->getTimeoutMinutes();
		if ($minutes === 0) {
			return null;
		}

		return $now - ($minutes * 60);
	}
}
