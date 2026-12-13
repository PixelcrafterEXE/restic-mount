<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Restic Mount contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ResticMount\Service;

use OCA\Files_External\Lib\StorageConfig;
use OCA\Files_External\Service\BackendService;
use OCA\Files_External\Service\GlobalStoragesService;
use OCA\Files_External\Service\StoragesService;
use OCA\Files_External\Service\UserStoragesService;
use OCP\IUser;

/**
 * Creates and lists restic external storage mounts.
 *
 * Mounts created through the Files context menu are personal external
 * storages: they belong to the user who mounted the repository and are only
 * visible for that user. Global mounts can still be created from the command
 * line by an administrator.
 */
class MountService {
	public function __construct(
		private readonly BackendService $backendService,
		private readonly UserStoragesService $userStoragesService,
		private readonly GlobalStoragesService $globalStoragesService,
	) {
	}

	/**
	 * @param array{binary?: string, cache_ttl?: int|string, cache_dir?: string, show_latest?: bool} $options
	 */
	public function createPersonalMount(string $repo, string $mountPoint, string $password, array $options = [], ?IUser $user = null): StorageConfig {
		if ($user !== null) {
			$this->userStoragesService->setUser($user);
		}

		return $this->create($this->userStoragesService, $repo, $mountPoint, $password, $options);
	}

	/**
	 * @param array{binary?: string, cache_ttl?: int|string, cache_dir?: string, show_latest?: bool} $options
	 */
	public function createGlobalMount(string $repo, string $mountPoint, string $password, array $options = []): StorageConfig {
		return $this->create($this->globalStoragesService, $repo, $mountPoint, $password, $options);
	}

	/**
	 * @param array{binary?: string, cache_ttl?: int|string, cache_dir?: string, show_latest?: bool} $options
	 */
	private function create(StoragesService $storagesService, string $repo, string $mountPoint, string $password, array $options): StorageConfig {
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
		]);

		return $storagesService->addStorage($config);
	}

	/**
	 * The restic mounts of the current user.
	 *
	 * @return list<array{id: int, mountPoint: string, repo: string, alreadyMounted: bool}>
	 */
	public function getResticMounts(): array {
		return $this->collectMounts($this->userStoragesService->getAllStorages());
	}

	/**
	 * The global restic mounts.
	 *
	 * @return list<array{id: int, mountPoint: string, repo: string, alreadyMounted: bool}>
	 */
	public function getGlobalResticMounts(): array {
		return $this->collectMounts($this->globalStoragesService->getAllStorages());
	}

	/**
	 * @param iterable<StorageConfig> $storages
	 * @return list<array{id: int, mountPoint: string, repo: string, alreadyMounted: bool}>
	 */
	private function collectMounts(iterable $storages): array {
		$mounts = [];

		foreach ($storages as $storage) {
			if ($storage->getBackend()->getIdentifier() !== 'restic') {
				continue;
			}
			$mounts[] = [
				'id' => (int)$storage->getId(),
				'mountPoint' => (string)$storage->getMountPoint(),
				'repo' => (string)$storage->getBackendOption('repo'),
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
