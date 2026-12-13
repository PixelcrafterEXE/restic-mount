<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Restic Mount contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ResticMount\Repository;

use OCA\Files_External\Service\GlobalStoragesService;
use OCP\IConfig;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Finds restic repositories on the server.
 *
 * A directory is considered a restic repository when it contains the restic
 * layout markers (`config` file plus `keys` and `data` directories). Detection
 * never needs the repository password, so it also works for repositories the
 * administrator cannot open yet.
 *
 * The scan is deliberately conservative: only a few well-known directories are
 * searched, the recursion depth and the runtime are bounded and symlinks are
 * not followed.
 */
class RepositoryDiscovery {
	public const DEFAULT_SCAN_PATHS = [
		'/var/backups',
		'/srv/backup',
		'/srv/backups',
		'/backup',
		'/backups',
		'/mnt',
		'/media',
		'/opt/backups',
		'/data',
		'/home',
	];

	private const MAX_DEPTH = 3;
	private const TIME_BUDGET_SECONDS = 5.0;
	private const MAX_REPOSITORY_FILE_BYTES = 4096;

	/** @var list<string> */
	private const SKIPPED_DIRECTORIES = [
		'/proc',
		'/sys',
		'/dev',
		'/run',
		'/snap',
		'/usr',
		'/etc',
		'/var/lib/docker',
		'/var/lib/snapd',
		'/var/cache',
		'/var/tmp',
	];

	public function __construct(
		private readonly IConfig $config,
		private readonly GlobalStoragesService $storagesService,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * @return list<string>
	 */
	public function getScanPaths(): array {
		$paths = [];

		$configured = trim((string)$this->config->getAppValue('restic_mount', 'scan_paths', ''));
		if ($configured !== '') {
			foreach (explode(',', $configured) as $path) {
				$path = trim($path);
				if ($path !== '') {
					$paths[] = rtrim($path, '/');
				}
			}
		}

		foreach (self::DEFAULT_SCAN_PATHS as $path) {
			$paths[] = $path;
		}

		$environment = trim((string)getenv('RESTIC_REPOSITORY'));
		if ($environment !== '') {
			$paths[] = $environment;
		}

		return array_values(array_unique($paths));
	}

	/**
	 * @return list<DetectedRepository>
	 */
	public function discover(): array {
		$mounted = $this->getMountedRepositories();
		$found = [];
		$deadline = microtime(true) + self::TIME_BUDGET_SECONDS;

		foreach ($this->getScanPaths() as $root) {
			if ($this->isRepository($root)) {
				$found[$root] = $this->buildDetected($root, DetectedRepository::TYPE_DIRECTORY, $mounted);
				continue;
			}

			if (!is_dir($root) || !is_readable($root)) {
				continue;
			}

			$this->scanDirectory($root, 0, $deadline, $found, $mounted);
		}

		// Repositories that are already configured are always listed, even when
		// they live outside of the scanned directories.
		foreach ($mounted as $path) {
			if (!isset($found[$path])) {
				$found[$path] = $this->buildDetected(
					$path,
					$this->isDirectory($path) ? DetectedRepository::TYPE_DIRECTORY : DetectedRepository::TYPE_CONFIGURED,
					$mounted
				);
			}
		}

		$repositories = array_values($found);
		usort($repositories, static fn (DetectedRepository $a, DetectedRepository $b): int => strcmp($a->path, $b->path));

		return $repositories;
	}

	/**
	 * @param array<string, DetectedRepository> $found
	 * @param list<string> $mounted
	 */
	private function scanDirectory(string $directory, int $depth, float $deadline, array &$found, array $mounted): void {
		if ($depth > self::MAX_DEPTH || microtime(true) > $deadline) {
			return;
		}

		$entries = @scandir($directory);
		if ($entries === false) {
			return;
		}

		foreach ($entries as $entry) {
			if ($entry === '.' || $entry === '..') {
				continue;
			}
			if (microtime(true) > $deadline) {
				return;
			}

			$path = $directory . '/' . $entry;
			if (is_link($path)) {
				continue;
			}

			if (is_dir($path)) {
				if ($this->isSkipped($path)) {
					continue;
				}
				if ($this->isRepository($path)) {
					$found[$path] = $this->buildDetected($path, DetectedRepository::TYPE_DIRECTORY, $mounted);
					continue;
				}
				$this->scanDirectory($path, $depth + 1, $deadline, $found, $mounted);
				continue;
			}

			if (!is_file($path) || !$this->isRepositoryFileName($entry)) {
				continue;
			}

			$target = $this->readRepositoryFile($path);
			if ($target === null) {
				continue;
			}

			$found[$target] = $this->buildDetected($target, DetectedRepository::TYPE_REPOSITORY_FILE, $mounted, $path);
		}
	}

	private function isSkipped(string $path): bool {
		foreach (self::SKIPPED_DIRECTORIES as $skipped) {
			if ($path === $skipped || str_starts_with($path, $skipped . '/')) {
				return true;
			}
		}
		return false;
	}

	public function isRepository(string $path): bool {
		if ($path === '' || !is_dir($path)) {
			return false;
		}
		return is_file($path . '/config') && is_dir($path . '/keys') && is_dir($path . '/data');
	}

	private function isDirectory(string $path): bool {
		return $path !== '' && is_dir($path);
	}

	private function isRepositoryFileName(string $name): bool {
		if ($name === 'repository' || $name === 'repositories') {
			return true;
		}
		return str_ends_with($name, '.restic') || str_ends_with($name, '.resticrepo');
	}

	/**
	 * Read a restic "repository file": a small text file that contains the
	 * location of the actual repository.
	 */
	private function readRepositoryFile(string $path): ?string {
		$size = @filesize($path);
		if ($size === false || $size > self::MAX_REPOSITORY_FILE_BYTES || $size === 0) {
			return null;
		}

		$content = @file_get_contents($path);
		if ($content === false) {
			return null;
		}

		$content = trim($content);
		if (str_starts_with($content, 'RESTIC_REPOSITORY=')) {
			$content = trim(substr($content, strlen('RESTIC_REPOSITORY=')));
		}
		if ($content === '' || str_contains($content, "\n")) {
			return null;
		}

		if (!str_starts_with($content, '/') && !str_contains($content, ':')) {
			return null;
		}

		return $this->isRepository($content) ? $content : null;
	}

	/**
	 * @param list<string> $mounted
	 */
	private function buildDetected(string $path, string $type, array $mounted, string $source = ''): DetectedRepository {
		return new DetectedRepository(
			$path,
			$type,
			$this->countSnapshots($path),
			$this->lastModified($path),
			in_array($path, $mounted, true),
			$source,
		);
	}

	private function countSnapshots(string $path): int {
		$snapshots = $path . '/snapshots';
		if (!is_dir($snapshots)) {
			return 0;
		}
		$entries = @scandir($snapshots);
		if ($entries === false) {
			return 0;
		}
		$count = 0;
		foreach ($entries as $entry) {
			if ($entry !== '.' && $entry !== '..' && is_file($snapshots . '/' . $entry)) {
				$count++;
			}
		}
		return $count;
	}

	private function lastModified(string $path): int {
		$modified = 0;
		foreach ([$path . '/config', $path . '/snapshots'] as $candidate) {
			$time = @filemtime($candidate);
			if ($time !== false && $time > $modified) {
				$modified = $time;
			}
		}
		return $modified;
	}

	/**
	 * Repositories that are already mounted through the external storage
	 * backend.
	 *
	 * @return list<string>
	 */
	public function getMountedRepositories(): array {
		$repositories = [];

		try {
			foreach ($this->storagesService->getAllStorages() as $storage) {
				if ($storage->getBackend()->getIdentifier() !== 'restic') {
					continue;
				}
				$repo = trim((string)$storage->getBackendOption('repo'));
				if ($repo !== '') {
					$repositories[] = $repo;
				}
			}
		} catch (Throwable $e) {
			$this->logger->debug('Could not read configured external storages: ' . $e->getMessage());
		}

		return array_values(array_unique($repositories));
	}
}
