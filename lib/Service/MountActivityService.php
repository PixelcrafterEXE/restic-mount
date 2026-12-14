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
 * Tracks the last time a restic mount was browsed or downloaded from.
 */
class MountActivityService {
	private const KEY_PREFIX = 'last_used_';
	private const WRITE_INTERVAL = 300;

	public function __construct(
		private readonly IConfig $config,
	) {
	}

	public function mountCreated(int $mountId): void {
		$this->touch($mountId, true);
	}

	/**
	 * Record mount activity, writing at most once every five minutes.
	 */
	public function touch(int $mountId, bool $force = false): void {
		if ($mountId <= 0) {
			return;
		}

		$now = time();
		$previous = $this->getLastUsed($mountId) ?? 0;
		if (!$force && $previous > 0 && ($now - $previous) < self::WRITE_INTERVAL) {
			return;
		}

		$this->config->setAppValue(
			Application::APP_ID,
			self::KEY_PREFIX . $mountId,
			(string)$now
		);
	}

	public function getLastUsed(int $mountId): ?int {
		$value = (int)$this->config->getAppValue(
			Application::APP_ID,
			self::KEY_PREFIX . $mountId,
			'0'
		);

		return $value > 0 ? $value : null;
	}

	public function forget(int $mountId): void {
		$this->config->deleteAppKey(Application::APP_ID, self::KEY_PREFIX . $mountId);
	}
}
