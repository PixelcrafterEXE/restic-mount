<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Restic Mount contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ResticMount\BackgroundJob;

use OCA\Files_External\Service\DBConfigService;
use OCA\Files_External\Service\UserStoragesService;
use OCA\ResticMount\Service\ExpiryService;
use OCA\ResticMount\Service\MountActivityService;
use OCA\ResticMount\Storage\ResticWorkspace;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use OCP\IConfig;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Removes personal restic mounts after a configurable period of inactivity.
 * Global mounts are deliberately never touched.
 */
class ExpireMounts extends TimedJob {
	public function __construct(
		private readonly DBConfigService $dbConfig,
		private readonly UserStoragesService $userStoragesService,
		private readonly IUserManager $userManager,
		private readonly ExpiryService $expiry,
		private readonly MountActivityService $activity,
		private readonly IConfig $config,
		private readonly LoggerInterface $logger,
		ITimeFactory $time,
	) {
		parent::__construct($time);
		$this->setInterval(15 * 60);
	}

	#[\Override]
	protected function run($argument): void {
		$cutoff = $this->expiry->getCutoffTimestamp(time());
		if ($cutoff === null) {
			return;
		}

		foreach ($this->dbConfig->getAllMounts() as $mount) {
			$mountId = (int)$mount['mount_id'];
			if ((int)$mount['type'] !== DBConfigService::MOUNT_TYPE_PERSONAL || $mount['storage_backend'] !== 'restic') {
				continue;
			}

			$lastUsed = $this->activity->getLastUsed($mountId);
			if ($lastUsed === null) {
				// Mounts created before activity tracking get one full timeout
				// period before they can expire.
				$this->activity->touch($mountId, true);
				continue;
			}
			if ($lastUsed >= $cutoff) {
				continue;
			}

			$this->removeMount($mountId, $mount);
		}
	}

	/**
	 * @param array<string, mixed> $mount
	 */
	private function removeMount(int $mountId, array $mount): void {
		$userId = null;
		foreach ($mount['applicable'] as $applicable) {
			if ((int)$applicable['type'] === DBConfigService::APPLICABLE_TYPE_USER) {
				$userId = (string)$applicable['value'];
				break;
			}
		}

		try {
			$user = $userId !== null ? $this->userManager->get($userId) : null;
			if ($user !== null) {
				$this->userStoragesService->setUser($user);
				$this->userStoragesService->removeStorage($mountId);
			} else {
				// Remove orphaned personal mounts without a valid owner.
				$this->dbConfig->removeMount($mountId);
			}

			ResticWorkspace::deleteForMount($this->config, $mountId);
			$this->activity->forget($mountId);
			$this->logger->info('Removed inactive personal restic mount', [
				'mountId' => $mountId,
				'mountPoint' => $mount['mount_point'],
				'user' => $userId,
			]);
		} catch (Throwable $e) {
			$this->logger->warning('Could not remove inactive personal restic mount ' . $mountId . ': ' . $e->getMessage(), [
				'exception' => $e,
			]);
		}
	}
}
