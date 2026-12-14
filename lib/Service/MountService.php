<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Restic Mount contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ResticMount\Service;

use OCA\Files_External\Lib\StorageConfig;
use OCA\Files_External\Service\BackendService;
use OCA\Files_External\Service\UserStoragesService;
use OCP\IUser;

/**
 * Creates and lists personal restic external storage mounts.
 */
class MountService {
	public function __construct(
		private readonly BackendService $backendService,
		private readonly UserStoragesService $userStoragesService,
		private readonly MountActivityService $activity,
	) {
	}

	/**
	 * @param array{binary?: string, cache_ttl?: int|string, cache_dir?: string, show_latest?: bool, writable?: bool} $options
	 */
	public function createPersonalMount(string $repo, string $mountPoint, string $password, array $options = [], ?IUser $user = null): StorageConfig {
		if ($user !== null) {
			$this->userStoragesService->setUser($user);
		}

		$backend = $this->backendService->getBackend('restic');
		$auth = $this->backendService->getAuthMechanism('null::null');

		if ($backend === null || $auth === null) {
			throw new \RuntimeException('The restic external storage backend is not available');
		}

		$config = new StorageConfig();
		$config->setMountPoint($mountPoint);
		$config->setBackend($backend);
		$config->setAuthMechanism($auth);
		$config->setBackendOptions([
			'repo' => $repo,
			'password' => $password,
			'binary' => (string)($options['binary'] ?? 'restic'),
			'cache_ttl' => (string)($options['cache_ttl'] ?? 60),
			'cache_dir' => (string)($options['cache_dir'] ?? ''),
			'show_latest' => (bool)($options['show_latest'] ?? true),
			'writable' => (bool)($options['writable'] ?? false),
		]);

		$storage = $this->userStoragesService->addStorage($config);
		$this->activity->mountCreated((int)$storage->getId());
		return $storage;
	}

	/**
	 * The restic mounts of the current user.
	 *
	 * @return list<array{id: int, mountPoint: string, repo: string, writable: bool, alreadyMounted: bool}>
	 */
	public function getResticMounts(): array {
		$mounts = [];

		foreach ($this->userStoragesService->getAllStorages() as $storage) {
			if ($storage->getBackend()->getIdentifier() !== 'restic') {
				continue;
			}
			$mounts[] = [
				'id' => (int)$storage->getId(),
				'mountPoint' => (string)$storage->getMountPoint(),
				'repo' => (string)$storage->getBackendOption('repo'),
				'writable' => filter_var($storage->getBackendOption('writable'), FILTER_VALIDATE_BOOLEAN),
				'alreadyMounted' => true,
			];
		}

		return $mounts;
	}

	/**
	 * Whether the given repository is already mounted by the current user.
	 */
	public function isMounted(string $repo): bool {
		foreach ($this->getResticMounts() as $mount) {
			if ($mount['repo'] === $repo) {
				return true;
			}
		}

		return false;
	}
}
