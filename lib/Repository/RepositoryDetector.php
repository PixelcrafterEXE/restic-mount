<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Restic Mount contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ResticMount\Repository;

use OC\Files\Storage\Local;
use OC\Files\Storage\Wrapper\Wrapper;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\IUserSession;
use Throwable;

/**
 * Detects restic repositories inside a user's own files.
 *
 * A folder is a restic repository when it contains the restic layout markers
 * (`config` file plus `keys/` and `data/` directories) and the config file
 * contains a restic repository configuration.
 *
 * The repository has to be reachable through the file system for the restic
 * binary, so only folders that are backed by a local storage can be mounted.
 */
class RepositoryDetector {
	public const MAX_CONFIG_BYTES = 65536;

	/** @var array<string, bool> */
	private array $cache = [];

	public function __construct(
		private readonly IRootFolder $rootFolder,
		private readonly IUserSession $userSession,
	) {
	}

	public function getUserFolder(): ?Folder {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return null;
		}

		try {
			return $this->rootFolder->getUserFolder($user->getUID());
		} catch (Throwable) {
			return null;
		}
	}

	/**
	 * Normalize a path inside the user's files.
	 *
	 * Returns null for paths that are not valid or not allowed.
	 */
	public function normalizePath(string $path): ?string {
		$path = trim(str_replace('\\', '/', $path));
		if ($path === '') {
			return null;
		}

		// Reject control characters and traversal attempts.
		if (preg_match('#[\x00-\x1F]#', $path) === 1) {
			return null;
		}

		$path = '/' . ltrim($path, '/');
		$segments = [];
		foreach (explode('/', $path) as $segment) {
			if ($segment === '' || $segment === '.') {
				continue;
			}
			if ($segment === '..') {
				return null;
			}
			$segments[] = $segment;
		}

		if ($segments === []) {
			return null;
		}

		return '/' . implode('/', $segments);
	}

	/**
	 * Inspect a folder of the current user.
	 *
	 * @return array{
	 *   isRepository: bool,
	 *   path: string,
	 *   repo: string,
	 *   mountPoint: string,
	 *   reason: string
	 * }
	 */
	public function inspect(string $path): array {
		$normalized = $this->normalizePath($path);
		if ($normalized === null) {
			return $this->result(false, $path, '', '', 'The path is not valid.');
		}

		$userFolder = $this->getUserFolder();
		if ($userFolder === null) {
			return $this->result(false, $normalized, '', '', 'No user is logged in.');
		}

		try {
			$node = $userFolder->get($normalized);
		} catch (Throwable) {
			return $this->result(false, $normalized, '', '', 'The folder does not exist.');
		}

		if (!($node instanceof Folder)) {
			return $this->result(false, $normalized, '', '', 'Only folders can be mounted.');
		}

		$localPath = $this->getLocalPath($node);
		if ($localPath === null) {
			return $this->result(
				false,
				$normalized,
				'',
				$this->suggestMountPoint($normalized),
				'The folder is not stored on the local file system and can therefore not be opened by restic.'
			);
		}

		if (!$this->isRepositoryDirectory($localPath)) {
			return $this->result(
				false,
				$normalized,
				'',
				$this->suggestMountPoint($normalized),
				'The folder is not a restic repository.'
			);
		}

		return $this->result(
			true,
			$normalized,
			$localPath,
			$this->suggestMountPoint($normalized),
			''
		);
	}

	/**
	 * Whether the given node is a folder that contains a restic repository.
	 */
	public function isRepositoryNode(Node $node): bool {
		if (!($node instanceof Folder)) {
			return false;
		}

		$localPath = $this->getLocalPath($node);
		if ($localPath === null) {
			return false;
		}

		return $this->isRepositoryDirectory($localPath);
	}

	/**
	 * The absolute path of a node on the local file system.
	 */
	public function getLocalPath(Node $node): ?string {
		try {
			$storage = $node->getStorage();
			// Home storages are commonly wrapped by trashbin, encryption and
			// other apps. Unwrap them to find the underlying local storage.
			$depth = 0;
			while ($storage instanceof Wrapper && $depth < 10) {
				$storage = $storage->getWrapperStorage();
				$depth++;
			}
			if (!($storage instanceof Local)) {
				return null;
			}

			$path = $storage->getSourcePath($node->getInternalPath());
		} catch (Throwable) {
			return null;
		}

		return rtrim($path, '/');
	}

	/**
	 * Check the restic repository layout of a local directory.
	 */
	public function isRepositoryDirectory(string $localPath): bool {
		if ($localPath === '' || !is_dir($localPath)) {
			return false;
		}

		if (isset($this->cache[$localPath])) {
			return $this->cache[$localPath];
		}

		$isRepository = false;
		$config = $localPath . '/config';

		if (is_file($config) && is_readable($config) && is_dir($localPath . '/keys') && is_dir($localPath . '/data')) {
			// The restic config file is encrypted, so its contents cannot be
			// inspected without the repository password. The layout markers are
			// sufficient for detection; restic validates the repository on mount.
			$size = @filesize($config);
			$isRepository = $size !== false && $size > 0 && $size <= self::MAX_CONFIG_BYTES;
		}

		$this->cache[$localPath] = $isRepository;

		return $isRepository;
	}

	/**
	 * Suggest a mount point next to the repository folder.
	 *
	 * `/Backups/repo` becomes `/Backups/repo (restic)`.
	 */
	public function suggestMountPoint(string $path): string {
		$normalized = $this->normalizePath($path) ?? '/';
		$parent = dirname($normalized);
		$name = basename($normalized);

		$mountName = $name . ' (restic)';
		if ($parent === '/' || $parent === '.') {
			return '/' . $mountName;
		}

		return $parent . '/' . $mountName;
	}

	/**
	 * @return array{isRepository: bool, path: string, repo: string, mountPoint: string, reason: string}
	 */
	private function result(bool $isRepository, string $path, string $repo, string $mountPoint, string $reason): array {
		return [
			'isRepository' => $isRepository,
			'path' => $path,
			'repo' => $repo,
			'mountPoint' => $mountPoint,
			'reason' => $reason,
		];
	}
}
