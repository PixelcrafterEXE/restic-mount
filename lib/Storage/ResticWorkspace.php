<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Restic Mount contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ResticMount\Storage;

use FilesystemIterator;
use OCA\ResticMount\Repository\Node;
use OCA\ResticMount\Repository\ResticRepository;
use OCP\Files\StorageNotAvailableException;
use OCP\IConfig;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * A writable, restored working tree for one personal restic mount.
 *
 * Restic snapshots are immutable. This workspace is restored from the newest
 * snapshot on first access and is stored outside the user's visible files in
 * Nextcloud's appdata directory. It never writes back to the repository.
 */
class ResticWorkspace {
	private ?string $root = null;

	public function __construct(
		private readonly int $mountId,
		private readonly ResticRepository $repository,
		private readonly IConfig $config,
	) {
	}

	public function node(string $relative): ?Node {
		$path = $this->securePath($relative);
		if ($path === null) {
			return null;
		}
		return $this->describe(basename($path), $path);
	}

	/**
	 * @return array<string, Node>
	 */
	public function children(string $relative): array {
		$path = $this->securePath($relative);
		if ($path === null || is_link($path) || !is_dir($path)) {
			return [];
		}

		$entries = @scandir($path);
		if ($entries === false) {
			return [];
		}

		$children = [];
		foreach ($entries as $entry) {
			if ($entry === '.' || $entry === '..') {
				continue;
			}
			$node = $this->describe($entry, $path . '/' . $entry);
			if ($node !== null) {
				$children[$entry] = $node;
			}
		}
		ksort($children, SORT_NATURAL | SORT_FLAG_CASE);
		return $children;
	}

	/**
	 * @return list<string>
	 */
	public function entryNames(string $relative): array {
		return array_keys($this->children($relative));
	}

	public function fopen(string $relative, string $mode) {
		$path = $this->securePath($relative);
		if ($path === null || is_dir($path)) {
			return false;
		}
		if (is_link($path)) {
			if (!in_array($mode, ['r', 'rb', 'rt'], true)) {
				return false;
			}
			return fopen('php://temp', 'w+b');
		}
		return @fopen($path, $mode);
	}

	public function mkdir(string $relative): bool {
		$path = $this->securePath($relative);
		if ($path === null || $relative === '' || file_exists($path)) {
			return false;
		}
		return @mkdir($path, 0750);
	}

	public function rmdir(string $relative): bool {
		$path = $this->securePath($relative);
		if ($path === null || $relative === '' || is_link($path) || !is_dir($path)) {
			return false;
		}
		return @rmdir($path);
	}

	public function unlink(string $relative): bool {
		$path = $this->securePath($relative);
		if ($path === null || $relative === '') {
			return false;
		}
		if (is_link($path)) {
			return @unlink($path);
		}
		if (!is_file($path)) {
			return false;
		}
		return @unlink($path);
	}

	public function rename(string $source, string $target): bool {
		$sourcePath = $this->securePath($source);
		$targetPath = $this->securePath($target);
		if ($sourcePath === null || $targetPath === null || $source === '' || $target === '') {
			return false;
		}
		if (!file_exists($sourcePath) || !is_dir(dirname($targetPath))) {
			return false;
		}
		return @rename($sourcePath, $targetPath);
	}

	public function copy(string $source, string $target): bool {
		$sourcePath = $this->securePath($source);
		$targetPath = $this->securePath($target);
		if ($sourcePath === null || $targetPath === null || is_link($sourcePath) || is_link($targetPath) || !is_file($sourcePath) || !is_dir(dirname($targetPath))) {
			return false;
		}
		return @copy($sourcePath, $targetPath);
	}

	public function touch(string $relative, ?int $mtime = null): bool {
		$path = $this->securePath($relative);
		if ($path === null || $relative === '' || is_link($path)) {
			return false;
		}
		return @touch($path, $mtime ?? time());
	}

	public function write(string $relative, mixed $data): int|float|false {
		$path = $this->securePath($relative);
		if ($path === null || is_link($path) || is_dir($path)) {
			return false;
		}
		return @file_put_contents($path, $data, LOCK_EX);
	}

	public function freeSpace(string $relative): int|float|false {
		$path = $this->securePath($relative);
		return $path === null || is_link($path) ? false : @disk_free_space($path);
	}

	public function etag(string $relative): string|false {
		$path = $this->securePath($relative);
		if ($path === null) {
			return false;
		}
		$node = $this->describe(basename($path), $path);
		if ($node === null) {
			return false;
		}
		return md5($this->mountId . '|' . $relative . '|' . $node->type . '|' . $node->size . '|' . $node->mtime);
	}

	public function hasUpdated(string $relative, int $time): bool {
		$node = $this->node($relative);
		return $node !== null && $node->mtime > $time;
	}

	/**
	 * Delete the restored working tree after its mount is removed.
	 */
	public static function deleteForMount(IConfig $config, int $mountId): void {
		$base = self::basePath($config, $mountId);
		if (!is_dir($base)) {
			return;
		}

		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ($iterator as $item) {
			if ($item->isLink() || $item->isFile()) {
				@unlink($item->getPathname());
			} else {
				@rmdir($item->getPathname());
			}
		}
		@rmdir($base);
	}

	private function describe(string $name, string $path): ?Node {
		clearstatcache(false, $path);
		if (is_link($path)) {
			return new Node($name, Node::TYPE_SYMLINK, 0, (int)(@filemtime($path) ?: 0), @readlink($path) ?: null);
		}
		if (is_dir($path)) {
			return new Node($name, Node::TYPE_DIR, 0, (int)(@filemtime($path) ?: 0));
		}
		if (is_file($path)) {
			return new Node($name, Node::TYPE_FILE, (int)(@filesize($path) ?: 0), (int)(@filemtime($path) ?: 0));
		}
		return null;
	}

	/**
	 * Resolve a path without following symlinks outside the working tree.
	 */
	private function securePath(string $relative): ?string {
		$root = $this->root();
		if ($root === null) {
			return null;
		}

		if (preg_match('#[\x00-\x1F]#', $relative) === 1) {
			return null;
		}

		$segments = array_values(array_filter(
			explode('/', $relative),
			static fn (string $segment): bool => $segment !== '' && $segment !== '.'
		));
		if (in_array('..', $segments, true)) {
			return null;
		}

		$path = $root;
		$last = count($segments) - 1;
		foreach ($segments as $index => $segment) {
			$path .= '/' . $segment;
			// A final symlink is safe to describe as a zero-byte file. Symlink
			// directory components are always rejected to prevent traversal.
			if ($index < $last && is_link($path)) {
				return null;
			}
		}

		return $path;
	}

	private function root(): ?string {
		if ($this->root !== null) {
			return $this->root;
		}

		$base = self::basePath($this->config, $this->mountId);
		$tree = $base . '/tree';
		if (!is_dir($tree) && !@mkdir($tree, 0750, true)) {
			return null;
		}

		$lock = @fopen($base . '/restore.lock', 'c');
		if ($lock === false) {
			return null;
		}

		try {
			if (!flock($lock, LOCK_EX)) {
				return null;
			}

			$marker = $base . '/restored.json';
			if (!is_file($marker)) {
				$snapshot = $this->repository->getLatest();
				if ($snapshot !== null && !$this->repository->restore($snapshot, $tree)) {
					return null;
				}
				$metadata = json_encode([
					'snapshot' => $snapshot?->id,
					'restoredAt' => time(),
				], JSON_THROW_ON_ERROR);
				if (@file_put_contents($marker, $metadata, LOCK_EX) === false) {
					return null;
				}
			}

			flock($lock, LOCK_UN);
		} finally {
			fclose($lock);
		}

		$root = realpath($tree);
		if ($root === false || !is_dir($root)) {
			return null;
		}
		$this->root = $root;
		return $this->root;
	}

	private static function basePath(IConfig $config, int $mountId): string {
		$dataDirectory = rtrim((string)$config->getSystemValue('datadirectory', ''), '/');
		$instanceId = (string)$config->getSystemValue('instanceid', '');
		if ($dataDirectory === '' || $instanceId === '') {
			throw new StorageNotAvailableException('Nextcloud appdata directory is not configured');
		}

		return $dataDirectory . '/appdata_' . $instanceId . '/restic_mount/workspaces/' . $mountId;
	}
}
