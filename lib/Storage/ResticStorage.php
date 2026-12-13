<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Restic Mount contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ResticMount\Storage;

use Icewind\Streams\CallbackWrapper;
use Icewind\Streams\IteratorDirectory;
use OC\Files\Storage\Common;
use OCA\ResticMount\Repository\Node;
use OCA\ResticMount\Repository\ResticRepository;
use OCA\ResticMount\Repository\Snapshot;
use OCP\Constants;
use OCP\Files\FileInfo;
use OCP\Files\StorageNotAvailableException;
use OCP\ICacheFactory;
use OCP\ITempManager;
use OCP\Server;
use Psr\Log\LoggerInterface;

/**
 * Read-only external storage that exposes restic snapshots.
 *
 * Root layout:
 *   <YYYY-MM-DD_HH-MM-SS_shortid>/...   one folder per snapshot, mirroring the
 *                                       absolute paths stored in the snapshot
 *   Latest/...                          optional shortcut to the newest snapshot
 */
class ResticStorage extends Common {
	private readonly ResticRepository $repository;
	private readonly string $storageId;
	private readonly bool $showLatest;

	public function __construct(array $parameters) {
		parent::__construct($parameters);

		$repo = trim((string)($parameters['repo'] ?? ''));
		if ($repo === '') {
			throw new \InvalidArgumentException('Restic storage requires a repository');
		}

		$binary = trim((string)($parameters['binary'] ?? ''));
		if ($binary === '') {
			$binary = 'restic';
		}

		$password = (string)($parameters['password'] ?? '');
		$cacheTtl = (int)($parameters['cache_ttl'] ?? 60);
		$cacheTtl = max(0, min(86400, $cacheTtl));
		$cacheDir = trim((string)($parameters['cache_dir'] ?? ''));
		$this->showLatest = filter_var($parameters['show_latest'] ?? true, FILTER_VALIDATE_BOOLEAN);

		$this->repository = new ResticRepository(
			$binary,
			$repo,
			$password,
			$cacheTtl,
			Server::get(ICacheFactory::class),
			Server::get(LoggerInterface::class),
			$cacheDir === '' ? null : $cacheDir,
		);
		$this->storageId = 'restic::' . sha1($repo . "\0" . $binary . "\0" . ($this->showLatest ? '1' : '0'));
	}

	public function getId(): string {
		return $this->storageId;
	}

	public function test(): bool {
		return $this->repository->test();
	}

	public function file_exists(string $path): bool {
		return $this->findNode($path) !== null;
	}

	public function is_dir(string $path): bool {
		return $this->filetype($path) === 'dir';
	}

	public function is_file(string $path): bool {
		return $this->filetype($path) === 'file';
	}

	public function filetype(string $path): string|false {
		$node = $this->findNode($path);
		if ($node === null) {
			return false;
		}
		return $node->isDir() ? 'dir' : 'file';
	}

	public function stat(string $path): array|false {
		$node = $this->findNode($path);
		if ($node === null) {
			return false;
		}
		return [
			'mtime' => $node->mtime,
			'size' => $node->isDir() ? 0 : $node->size,
		];
	}

	public function filesize(string $path): false|int|float {
		$node = $this->findNode($path);
		if ($node === null) {
			return false;
		}
		return $node->isDir() ? 0 : $node->size;
	}

	public function filemtime(string $path): int|false {
		$node = $this->findNode($path);
		if ($node === null) {
			return false;
		}
		return $node->mtime;
	}

	public function opendir(string $path) {
		if (!$this->is_dir($path)) {
			return false;
		}
		return IteratorDirectory::wrap(array_keys($this->getChildren($path)));
	}

	public function fopen(string $path, string $mode) {
		if (!$this->isReadMode($mode)) {
			return false;
		}

		$path = $this->normalizeInternalPath($path);
		if ($path === null || $path === '') {
			return false;
		}
		$resolved = $this->resolve($path);
		$node = $this->findNode($path);
		if ($resolved === null || $node === null || $node->isDir()) {
			return false;
		}

		[$snapshot, $resticPath] = $resolved;

		if ($node->isSymlink()) {
			// The Nextcloud storage API has no symlink type. Present the entry as
			// an empty file instead of failing the whole directory listing.
			Server::get(LoggerInterface::class)->debug('Restic symlinks are exposed as empty files', [
				'path' => $path,
			]);
			return fopen('php://temp', 'w+b');
		}

		$tempFile = Server::get(ITempManager::class)->getTemporaryFile();
		if ($tempFile === false) {
			return false;
		}

		try {
			if (!$this->repository->dump($snapshot, $resticPath, $tempFile)) {
				@unlink($tempFile);
				return false;
			}
		} catch (StorageNotAvailableException $e) {
			@unlink($tempFile);
			throw $e;
		}

		$handle = fopen($tempFile, 'rb');
		if ($handle === false) {
			@unlink($tempFile);
			return false;
		}

		return CallbackWrapper::wrap($handle, null, null, static function () use ($tempFile): void {
			@unlink($tempFile);
		});
	}

	public function getPermissions(string $path): int {
		if (!$this->file_exists($path)) {
			return 0;
		}
		return Constants::PERMISSION_READ | Constants::PERMISSION_SHARE;
	}

	public function isCreatable(string $path): bool {
		return false;
	}

	public function isUpdatable(string $path): bool {
		return false;
	}

	public function isDeletable(string $path): bool {
		return false;
	}

	public function isSharable(string $path): bool {
		return $this->file_exists($path);
	}

	public function mkdir(string $path): bool {
		return false;
	}

	public function rmdir(string $path): bool {
		return false;
	}

	public function unlink(string $path): bool {
		return false;
	}

	public function rename(string $source, string $target): bool {
		return false;
	}

	public function copy(string $source, string $target): bool {
		return false;
	}

	public function touch(string $path, ?int $mtime = null): bool {
		return false;
	}

	public function file_put_contents(string $path, mixed $data): int|float|false {
		return false;
	}

	public function free_space(string $path): int|float|false {
		return FileInfo::SPACE_UNKNOWN;
	}

	public function getETag(string $path): string|false {
		$path = $this->normalizeInternalPath($path);
		if ($path === null) {
			return false;
		}
		if ($path === '') {
			$ids = array_map(static fn (Snapshot $snapshot): string => $snapshot->id, $this->repository->getSnapshots());
			return md5('root|' . ($this->showLatest ? '1' : '0') . '|' . implode(',', $ids));
		}
		$resolved = $this->resolve($path);
		$node = $this->findNode($path);
		if ($resolved === null || $node === null) {
			return false;
		}
		return md5($resolved[0]->id . '|' . $path . '|' . $node->type . '|' . $node->size . '|' . $node->mtime);
	}

	public function hasUpdated(string $path, int $time): bool {
		$path = $this->normalizeInternalPath($path);
		if ($path === null) {
			return false;
		}
		if ($path === '' || ($this->showLatest && ($path === 'Latest' || str_starts_with($path, 'Latest/')))) {
			$latest = $this->repository->getLatest();
			return $latest !== null && $latest->timestamp > $time;
		}
		return false;
	}

	/**
	 * @return array<string, Node>
	 */
	private function getChildren(string $path): array {
		$path = $this->normalizeInternalPath($path);
		if ($path === null) {
			return [];
		}

		if ($path === '') {
			$children = [];
			if ($this->showLatest) {
				$latest = $this->repository->getLatest();
				if ($latest !== null) {
					$children['Latest'] = new Node('Latest', Node::TYPE_DIR, 0, $latest->timestamp);
				}
			}
			foreach ($this->repository->getSnapshots() as $snapshot) {
				$name = $snapshot->folderName();
				$children[$name] = new Node($name, Node::TYPE_DIR, 0, $snapshot->timestamp);
			}
			ksort($children, SORT_NATURAL | SORT_FLAG_CASE);
			return $children;
		}

		$resolved = $this->resolve($path);
		if ($resolved === null) {
			return [];
		}
		[$snapshot, $resticPath] = $resolved;
		return $this->repository->listNodes($snapshot, $resticPath);
	}

	private function findNode(string $path): ?Node {
		$path = $this->normalizeInternalPath($path);
		if ($path === null) {
			return null;
		}

		if ($path === '') {
			return new Node('', Node::TYPE_DIR, 0, $this->rootMtime());
		}

		$resolved = $this->resolve($path);
		if ($resolved === null) {
			return null;
		}
		[$snapshot, $resticPath] = $resolved;

		if ($resticPath === '/') {
			return new Node(basename($path), Node::TYPE_DIR, 0, $snapshot->timestamp);
		}

		$parent = $this->parentPath($resticPath);
		$name = basename($resticPath);
		$children = $this->repository->listNodes($snapshot, $parent);
		return $children[$name] ?? null;
	}

	/**
	 * @return array{0: Snapshot, 1: string}|null
	 */
	private function resolve(string $path): ?array {
		$path = $this->normalizeInternalPath($path);
		if ($path === null || $path === '') {
			return null;
		}

		$segments = explode('/', $path);
		$folder = array_shift($segments);

		if ($folder === 'Latest' && $this->showLatest) {
			$snapshot = $this->repository->getLatest();
		} else {
			$snapshot = $this->repository->getSnapshotByFolder($folder);
		}
		if ($snapshot === null) {
			return null;
		}

		return [$snapshot, '/' . implode('/', $segments)];
	}

	private function rootMtime(): int {
		return $this->repository->getLatest()?->timestamp ?? 0;
	}

	private function normalizeInternalPath(string $path): ?string {
		if (str_contains($path, "\0")) {
			return null;
		}
		if ($path === '' || $path === '/') {
			return '';
		}

		$parts = [];
		foreach (explode('/', $path) as $part) {
			if ($part === '' || $part === '.') {
				continue;
			}
			if ($part === '..') {
				return null;
			}
			$parts[] = $part;
		}
		return implode('/', $parts);
	}

	private function parentPath(string $path): string {
		$path = rtrim($path, '/');
		if ($path === '') {
			return '/';
		}
		$position = strrpos($path, '/');
		if ($position === false || $position === 0) {
			return '/';
		}
		return substr($path, 0, $position);
	}

	private function isReadMode(string $mode): bool {
		return $mode === 'r' || $mode === 'rb' || $mode === 'rt';
	}
}
