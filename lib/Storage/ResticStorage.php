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
use OCA\ResticMount\Service\MountActivityService;
use OCP\Constants;
use OCP\Files\FileInfo;
use OCP\Files\StorageNotAvailableException;
use OCP\ICacheFactory;
use OCP\IConfig;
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
	private readonly int $mountId;
	private readonly bool $writable;
	private readonly ?ResticWorkspace $workspace;
	private bool $activityRecorded = false;

	public function __construct(array $parameters) {
		parent::__construct($parameters);

		$repo = trim((string)($parameters['repo'] ?? ''));
		if ($repo === '') {
			throw new \InvalidArgumentException('Restic storage requires a repository');
		}

		// The executable is an administrator-only setting. Mount options are
		// controlled by end users (personal mounts), so they must never be able
		// to choose which program the web server runs.
		$binary = trim((string)Server::get(IConfig::class)->getAppValue('restic_mount', 'restic_binary', 'restic'));
		if ($binary === '') {
			$binary = 'restic';
		}

		$password = (string)($parameters['password'] ?? '');
		$cacheTtl = (int)($parameters['cache_ttl'] ?? 60);
		$cacheTtl = max(0, min(86400, $cacheTtl));
		$cacheDir = trim((string)($parameters['cache_dir'] ?? ''));
		$this->showLatest = filter_var($parameters['show_latest'] ?? true, FILTER_VALIDATE_BOOLEAN);
		$this->mountId = max(0, (int)($parameters['mount_id'] ?? 0));
		$this->writable = $this->mountId > 0 && filter_var($parameters['writable'] ?? false, FILTER_VALIDATE_BOOLEAN);

		$this->repository = new ResticRepository(
			$binary,
			$repo,
			$password,
			$cacheTtl,
			Server::get(ICacheFactory::class),
			Server::get(LoggerInterface::class),
			$cacheDir === '' ? null : $cacheDir,
		);
		$this->storageId = 'restic::' . sha1($repo . "\0" . $binary . "\0" . $this->mountId . "\0" . ($this->showLatest ? '1' : '0') . "\0" . ($this->writable ? '1' : '0'));
		$this->workspace = $this->writable
			? new ResticWorkspace($this->mountId, $this->repository, Server::get(IConfig::class))
			: null;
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
		$workspacePath = $this->workspacePath($path);
		if ($workspacePath !== null) {
			return IteratorDirectory::wrap($this->workspace->entryNames($workspacePath));
		}
		if (!$this->is_dir($path)) {
			return false;
		}
		return IteratorDirectory::wrap(array_keys($this->getChildren($path)));
	}

	public function fopen(string $path, string $mode) {
		$workspacePath = $this->workspacePath($path);
		if ($workspacePath !== null) {
			return $this->workspace->fopen($workspacePath, $mode);
		}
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
		if ($this->workspacePath($path) !== null) {
			return Constants::PERMISSION_READ | Constants::PERMISSION_CREATE | Constants::PERMISSION_UPDATE | Constants::PERMISSION_DELETE | Constants::PERMISSION_SHARE;
		}
		if (!$this->file_exists($path)) {
			return 0;
		}
		return Constants::PERMISSION_READ | Constants::PERMISSION_SHARE;
	}

	public function isCreatable(string $path): bool {
		return $this->workspacePath($path) !== null;
	}

	public function isUpdatable(string $path): bool {
		return $this->workspacePath($path) !== null;
	}

	public function isDeletable(string $path): bool {
		return $this->workspacePath($path) !== null;
	}

	public function isSharable(string $path): bool {
		return $this->file_exists($path);
	}

	public function mkdir(string $path): bool {
		$workspacePath = $this->workspacePath($path);
		return $workspacePath !== null && $this->workspace->mkdir($workspacePath);
	}

	public function rmdir(string $path): bool {
		$workspacePath = $this->workspacePath($path);
		return $workspacePath !== null && $this->workspace->rmdir($workspacePath);
	}

	public function unlink(string $path): bool {
		$workspacePath = $this->workspacePath($path);
		return $workspacePath !== null && $this->workspace->unlink($workspacePath);
	}

	public function rename(string $source, string $target): bool {
		$workspaceSource = $this->workspacePath($source);
		$workspaceTarget = $this->workspacePath($target);
		if ($workspaceSource !== null || $workspaceTarget !== null) {
			return $workspaceSource !== null && $workspaceTarget !== null
				&& $this->workspace->rename($workspaceSource, $workspaceTarget);
		}
		return false;
	}

	public function copy(string $source, string $target): bool {
		$workspaceSource = $this->workspacePath($source);
		$workspaceTarget = $this->workspacePath($target);
		if ($workspaceSource !== null || $workspaceTarget !== null) {
			return $workspaceSource !== null && $workspaceTarget !== null
				&& $this->workspace->copy($workspaceSource, $workspaceTarget);
		}
		return false;
	}

	public function touch(string $path, ?int $mtime = null): bool {
		$workspacePath = $this->workspacePath($path);
		return $workspacePath !== null && $this->workspace->touch($workspacePath, $mtime);
	}

	public function file_put_contents(string $path, mixed $data): int|float|false {
		$workspacePath = $this->workspacePath($path);
		return $workspacePath !== null ? $this->workspace->write($workspacePath, $data) : false;
	}

	public function free_space(string $path): int|float|false {
		$workspacePath = $this->workspacePath($path);
		return $workspacePath !== null ? $this->workspace->freeSpace($workspacePath) : FileInfo::SPACE_UNKNOWN;
	}

	public function getETag(string $path): string|false {
		$workspacePath = $this->workspacePath($path);
		if ($workspacePath !== null) {
			return $this->workspace->etag($workspacePath);
		}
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
		$workspacePath = $this->workspacePath($path);
		if ($workspacePath !== null) {
			return $this->workspace->hasUpdated($workspacePath, $time);
		}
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
		$workspacePath = $this->workspacePath($path);
		if ($workspacePath !== null) {
			return $this->workspace->children($workspacePath);
		}
		$this->markActivity();
		$path = $this->normalizeInternalPath($path);
		if ($path === null) {
			return [];
		}

		if ($path === '') {
			$children = [];
			if ($this->writable) {
				$children['Writable'] = new Node('Writable', Node::TYPE_DIR, 0, time());
			}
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
		$workspacePath = $this->workspacePath($path);
		if ($workspacePath !== null) {
			return $this->workspace->node($workspacePath);
		}
		$this->markActivity();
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

	/**
	 * Return the path relative to the writable workspace, or null for archived
	 * snapshot paths and when writable mode is disabled.
	 */
	private function workspacePath(string $path): ?string {
		if (!$this->writable || $this->workspace === null) {
			return null;
		}

		$path = $this->normalizeInternalPath($path);
		if ($path === 'Writable') {
			$this->markActivity();
			return '';
		}
		if ($path !== null && str_starts_with($path, 'Writable/')) {
			$this->markActivity();
			return substr($path, strlen('Writable/'));
		}

		return null;
	}

	private function markActivity(): void {
		if ($this->activityRecorded || $this->mountId <= 0) {
			return;
		}
		$this->activityRecorded = true;
		Server::get(MountActivityService::class)->touch($this->mountId);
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
