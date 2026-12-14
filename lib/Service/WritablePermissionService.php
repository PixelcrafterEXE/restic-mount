<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Restic Mount contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ResticMount\Service;

use OCA\ResticMount\AppInfo\Application;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IUser;

/**
 * Controls which users may enable a writable restored workspace.
 */
class WritablePermissionService {
	public const CONFIG_KEY = 'writable_groups';

	public function __construct(
		private readonly IConfig $config,
		private readonly IGroupManager $groupManager,
	) {
	}

	public function canWrite(?IUser $user): bool {
		if ($user === null) {
			return false;
		}

		$uid = $user->getUID();
		if ($this->groupManager->isInGroup($uid, 'admin')) {
			return true;
		}

		foreach ($this->getAllowedGroups() as $groupId) {
			if ($this->groupManager->isInGroup($uid, $groupId)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @return list<string>
	 */
	public function getAllowedGroups(): array {
		$json = $this->config->getAppValue(Application::APP_ID, self::CONFIG_KEY, '[]');
		$decoded = json_decode($json, true);
		if (!is_array($decoded)) {
			return [];
		}

		return array_values(array_filter(
			$decoded,
			static fn ($group): bool => is_string($group) && $group !== '' && $group !== 'admin'
		));
	}

	/**
	 * @param list<string> $groups
	 */
	public function setAllowedGroups(array $groups): void {
		$groups = array_values(array_unique(array_filter(
			$groups,
			static fn ($group): bool => is_string($group) && $group !== '' && $group !== 'admin'
		)));
		$this->config->setAppValue(
			Application::APP_ID,
			self::CONFIG_KEY,
			(string)json_encode($groups, JSON_THROW_ON_ERROR)
		);
	}
}
