<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Restic Mount contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ResticMount\Repository;

use JsonException;
use OCP\Files\StorageNotAvailableException;
use OCP\ICache;
use OCP\ICacheFactory;
use OCP\IConfig;
use Psr\Log\LoggerInterface;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Thin, caching wrapper around the restic command line client.
 *
 * Only read-only restic commands are ever executed. Arguments are passed as an
 * array (never through a shell) and the repository password is written to a
 * short-lived 0600 password file instead of being exposed in the process list.
 */
class ResticRepository {
	private const LIST_TIMEOUT = 300;
	private const DUMP_TIMEOUT = 3600;

	private ?ICache $cache = null;
	private string $cacheScope;

	/** @var list<Snapshot>|null */
	private ?array $snapshots = null;

	/** @var array<string, Snapshot> */
	private array $snapshotByFolder = [];

	/** @var array<string, array<string, Node>> */
	private array $nodeCache = [];

	/** @var bool|null */
	private ?bool $cacheDirUsable = null;

	/**
	 * The restic executable. This is an administrator-only app setting: mount
	 * options are controlled by end users (personal mounts), so they must never
	 * be able to choose which program the web server runs.
	 */
	public static function configuredBinary(IConfig $config): string {
		$binary = trim($config->getAppValue('restic_mount', 'restic_binary', 'restic'));
		return $binary === '' ? 'restic' : $binary;
	}

	public function __construct(
		private readonly string $binary,
		private readonly string $repo,
		private readonly string $password,
		private readonly int $cacheTtl,
		private readonly ICacheFactory $cacheFactory,
		private readonly LoggerInterface $logger,
		private readonly ?string $cacheDir = null,
	) {
		$this->cacheScope = sha1($repo . "\0" . $binary . "\0" . $password);
		if ($cacheTtl > 0) {
			$this->cache = $cacheFactory->createLocal('restic_mount');
		}
	}

	/**
	 * @return list<Snapshot> newest first
	 */
	public function getSnapshots(bool $refresh = false): array {
		if ($refresh) {
			$this->snapshots = null;
			$this->snapshotByFolder = [];
		}

		if ($this->snapshots !== null) {
			return $this->snapshots;
		}

		$cacheKey = $this->cacheKey('snapshots');
		if (!$refresh && $this->cache !== null) {
			$cached = $this->cache->get($cacheKey);
			if (is_array($cached)) {
				$snapshots = $this->snapshotsFromCache($cached);
				if ($snapshots !== [] || $cached === []) {
					return $this->setSnapshots($snapshots);
				}
			}
		}

		$output = $this->run(['snapshots', '--json'], self::LIST_TIMEOUT, 'snapshots');
		try {
			$decoded = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
		} catch (JsonException $e) {
			throw new StorageNotAvailableException('restic returned invalid snapshot metadata', 0, $e);
		}

		if (!is_array($decoded)) {
			throw new StorageNotAvailableException('restic returned invalid snapshot metadata');
		}

		$snapshots = [];
		foreach ($decoded as $entry) {
			if (!is_array($entry)) {
				continue;
			}
			$snapshot = Snapshot::fromRestic($entry);
			if ($snapshot !== null) {
				$snapshots[$snapshot->id] = $snapshot;
			}
		}
		$snapshots = array_values($snapshots);
		usort($snapshots, static function (Snapshot $a, Snapshot $b): int {
			return [$b->timestamp, $a->id] <=> [$a->timestamp, $b->id];
		});

		if ($this->cache !== null) {
			$this->cache->set($cacheKey, array_map(static fn (Snapshot $s): array => $s->toArray(), $snapshots), $this->cacheTtl);
		}

		return $this->setSnapshots($snapshots);
	}

	/**
	 * @param list<Snapshot> $snapshots
	 * @return list<Snapshot>
	 */
	private function setSnapshots(array $snapshots): array {
		$this->snapshots = $snapshots;
		$this->snapshotByFolder = [];
		foreach ($snapshots as $snapshot) {
			$this->snapshotByFolder[$snapshot->folderName()] = $snapshot;
		}
		return $snapshots;
	}

	/**
	 * @param array<mixed> $cached
	 * @return list<Snapshot>
	 */
	private function snapshotsFromCache(array $cached): array {
		$snapshots = [];
		foreach ($cached as $entry) {
			if (!is_array($entry)) {
				continue;
			}
			$snapshot = Snapshot::fromArray($entry);
			if ($snapshot !== null) {
				$snapshots[] = $snapshot;
			}
		}
		usort($snapshots, static function (Snapshot $a, Snapshot $b): int {
			return [$b->timestamp, $a->id] <=> [$a->timestamp, $b->id];
		});
		return $snapshots;
	}

	public function getSnapshotByFolder(string $folder): ?Snapshot {
		$this->getSnapshots();
		return $this->snapshotByFolder[$folder] ?? null;
	}

	public function getLatest(): ?Snapshot {
		return $this->getSnapshots()[0] ?? null;
	}

	/**
	 * List the direct children of a directory inside a snapshot.
	 *
	 * @return array<string, Node> keyed by file name
	 */
	public function listNodes(Snapshot $snapshot, string $path): array {
		$path = $this->normalizePath($path);
		if ($path === null) {
			return [];
		}

		$memoryKey = $snapshot->id . "\0" . $path;
		if (isset($this->nodeCache[$memoryKey])) {
			return $this->nodeCache[$memoryKey];
		}

		$cacheKey = $this->cacheKey('nodes:' . $snapshot->id . ':' . $path);
		if ($this->cache !== null) {
			$cached = $this->cache->get($cacheKey);
			if (is_array($cached)) {
				$nodes = $this->nodesFromCache($cached);
				$this->nodeCache[$memoryKey] = $nodes;
				return $nodes;
			}
		}

		// `restic ls` walks the whole subtree under $path and emits every node.
		// For large repositories this can be huge, so stream it line by line
		// (never buffer the full output in memory) and index all direct-child
		// listings we see. One walk then serves the whole browsed tree from cache.
		$byParent = [];
		$this->runJsonLines(['ls', '--json', '--', $snapshot->id, $path], self::LIST_TIMEOUT, 'ls', function (array $entry) use (&$byParent, $snapshot): void {
			if (($entry['struct_type'] ?? null) !== 'node') {
				return;
			}
			$entryPath = $entry['path'] ?? null;
			if (!is_string($entryPath)) {
				return;
			}
			$normalized = $this->normalizePath($entryPath);
			if ($normalized === null) {
				return;
			}
			// Skip the listed path itself; we only want its descendants.
			if ($normalized === $path) {
				return;
			}
			$parent = $this->parentPath($normalized);
			$node = Node::fromRestic($entry);
			if ($node === null) {
				return;
			}
			if (!isset($byParent[$parent])) {
				$byParent[$parent] = [];
			}
			$byParent[$parent][$node->name] = $node;
		});

		if (!isset($byParent[$path])) {
				$byParent[$path] = [];
			}

		foreach ($byParent as $parent => $children) {
			ksort($children, SORT_NATURAL | SORT_FLAG_CASE);
			$byParent[$parent] = $children;
			$childMemoryKey = $snapshot->id . "\0" . $parent;
			$this->nodeCache[$childMemoryKey] = $children;
			if ($this->cache !== null) {
				$this->cache->set(
					$this->cacheKey('nodes:' . $snapshot->id . ':' . $parent),
					array_map(static fn (Node $node): array => $node->toArray(), $children),
					$this->cacheTtl
				);
			}
		}

		return $this->nodeCache[$memoryKey] ?? [];
	}

	/**
	 * @param array<mixed> $cached
	 * @return array<string, Node>
	 */
	private function nodesFromCache(array $cached): array {
		$nodes = [];
		foreach ($cached as $name => $entry) {
			if (!is_string($name) || !is_array($entry)) {
				continue;
			}
			$node = Node::fromArray($entry);
			if ($node !== null) {
				$nodes[$node->name] = $node;
			}
		}
		return $nodes;
	}

	/**
	 * Extract a single file to $target using restic dump, streaming stdout
	 * straight to disk so large files never have to fit into PHP memory.
	 */
	public function dump(Snapshot $snapshot, string $path, string $target): bool {
		$path = $this->normalizePath($path);
		if ($path === null || $path === '/') {
			return false;
		}

		[$command, $passwordFile] = $this->buildCommand(['dump', '--', $snapshot->id, $path]);
		$process = null;
		$stderrPipe = null;

		try {
			$descriptors = [
				0 => ['pipe', 'r'],
				1 => ['file', $target, 'w'],
				2 => ['pipe', 'w'],
			];
			$process = proc_open($command, $descriptors, $pipes, null, null, ['bypass_shell' => true]);
			if (!is_resource($process)) {
				throw new StorageNotAvailableException('Could not start restic');
			}

			fclose($pipes[0]);
			$stderrPipe = $pipes[2];
			stream_set_blocking($stderrPipe, false);

			$start = microtime(true);
			$stderr = '';
			$exitCode = -1;
			while (true) {
				$status = proc_get_status($process);
				$chunk = stream_get_contents($stderrPipe);
				if (is_string($chunk) && $chunk !== '') {
					$stderr = substr($stderr . $chunk, -65536);
				}
				if (!$status['running']) {
					$exitCode = (int)$status['exitcode'];
					break;
				}
				if ((microtime(true) - $start) > self::DUMP_TIMEOUT) {
					proc_terminate($process, 9);
					$stderr .= "\nrestic dump timed out";
					break;
				}
				usleep(50_000);
			}

			$chunk = stream_get_contents($stderrPipe);
			if (is_string($chunk) && $chunk !== '') {
				$stderr = substr($stderr . $chunk, -65536);
			}
			fclose($stderrPipe);
			$stderrPipe = null;
			proc_close($process);
			$process = null;

			if ($exitCode === 0) {
				return true;
			}
			if (in_array($exitCode, [10, 11, 12], true)) {
				throw new StorageNotAvailableException($this->describeExit($exitCode));
			}
			$this->logFailure('dump', $exitCode, $stderr);
			@unlink($target);
			return false;
		} catch (Throwable $e) {
			if ($stderrPipe !== null && is_resource($stderrPipe)) {
				fclose($stderrPipe);
			}
			if (is_resource($process)) {
				proc_terminate($process, 9);
				proc_close($process);
			}
			@unlink($target);
			throw $e instanceof StorageNotAvailableException
				? $e
				: new StorageNotAvailableException('restic dump failed', 0, $e);
		} finally {
			if ($passwordFile !== null) {
				@unlink($passwordFile);
			}
		}
	}

	/**
	 * Restore a snapshot into a local working directory.
	 *
	 * This writes only to the target directory; the repository is never changed.
	 */
	public function restore(Snapshot $snapshot, string $target): bool {
		$this->run(['restore', $snapshot->id, '--target', $target], self::DUMP_TIMEOUT, 'restore');
		return true;
	}

	public function test(): bool {
		try {
			$this->getSnapshots(true);
			return true;
		} catch (Throwable $e) {
			$this->logger->warning('Restic repository is not available: ' . $e->getMessage());
			return false;
		}
	}

	/**
	 * @param list<string> $args
	 */
	private function run(array $args, int $timeout, string $what): string {
		[$command, $passwordFile] = $this->buildCommand($args);
		try {
			$process = new Process($command, null, null, null, $timeout);
			$process->run();
		} catch (ProcessTimedOutException $e) {
			throw new StorageNotAvailableException('restic ' . $what . ' timed out', 0, $e);
		} catch (Throwable $e) {
			throw new StorageNotAvailableException('Could not run restic: ' . $e->getMessage(), 0, $e);
		} finally {
			if ($passwordFile !== null) {
				@unlink($passwordFile);
			}
		}

		if (!$process->isSuccessful()) {
			$exitCode = (int)$process->getExitCode();
			$this->logFailure($what, $exitCode, $process->getErrorOutput());
			throw new StorageNotAvailableException($this->describeExit($exitCode));
		}

		return $process->getOutput();
	}

	/**
	 * Run a restic command that emits one JSON object per line and stream each
	 * object to $onEntry. The full output is never buffered in memory.
	 *
	 * @param list<string> $args
	 * @param callable(array<string, mixed>): void $onEntry
	 */
	private function runJsonLines(array $args, int $timeout, string $what, callable $onEntry): void {
		[$command, $passwordFile] = $this->buildCommand($args);
		$process = null;
		$stdout = null;
		$stderrPipe = null;
		try {
			$descriptors = [
				0 => ['pipe', 'r'],
				1 => ['pipe', 'w'],
				2 => ['pipe', 'w'],
			];
			$process = proc_open($command, $descriptors, $pipes, null, null, ['bypass_shell' => true]);
			if (!is_resource($process)) {
				throw new StorageNotAvailableException('Could not start restic');
			}
			fclose($pipes[0]);
			$stdout = $pipes[1];
			$stderrPipe = $pipes[2];
			stream_set_blocking($stdout, false);
			stream_set_blocking($stderrPipe, false);

			$start = microtime(true);
			$buffer = '';
			$stderr = '';
			$exitCode = -1;
			while (true) {
				$status = proc_get_status($process);
				$chunk = stream_get_contents($stdout);
				if (is_string($chunk) && $chunk !== '') {
					$buffer .= $chunk;
					while (($nl = strpos($buffer, "\n")) !== false) {
						$line = trim(substr($buffer, 0, $nl));
						$buffer = substr($buffer, $nl + 1);
						if ($line === '') {
							continue;
						}
						try {
							$entry = json_decode($line, true, 64, JSON_THROW_ON_ERROR);
						} catch (JsonException) {
							$this->logger->warning('Ignoring malformed restic ' . $what . ' output');
							continue;
						}
						if (is_array($entry)) {
							$onEntry($entry);
						}
					}
				}
				$err = stream_get_contents($stderrPipe);
				if (is_string($err) && $err !== '') {
					$stderr = substr($stderr . $err, -65536);
				}
				if (!$status['running']) {
					$exitCode = (int)$status['exitcode'];
					break;
				}
				if ((microtime(true) - $start) > $timeout) {
					proc_terminate($process, 9);
					throw new StorageNotAvailableException('restic ' . $what . ' timed out');
				}
				usleep(50_000);
			}

			// drain remaining
			$chunk = stream_get_contents($stdout);
			if (is_string($chunk) && $chunk !== '') {
				$buffer .= $chunk;
			}
			foreach (preg_split('/\r?\n/', $buffer) ?: [] as $line) {
				$line = trim($line);
				if ($line === '') {
					continue;
				}
				try {
					$entry = json_decode($line, true, 64, JSON_THROW_ON_ERROR);
				} catch (JsonException) {
					continue;
				}
				if (is_array($entry)) {
					$onEntry($entry);
				}
			}
			$err = stream_get_contents($stderrPipe);
			if (is_string($err) && $err !== '') {
				$stderr = substr($stderr . $err, -65536);
			}
			fclose($stdout); $stdout = null;
			fclose($stderrPipe); $stderrPipe = null;
			proc_close($process); $process = null;

			if ($exitCode !== 0) {
				$this->logFailure($what, $exitCode, $stderr);
				throw new StorageNotAvailableException($this->describeExit($exitCode));
			}
		} catch (StorageNotAvailableException $e) {
			if ($stdout !== null && is_resource($stdout)) { fclose($stdout); }
			if ($stderrPipe !== null && is_resource($stderrPipe)) { fclose($stderrPipe); }
			if (is_resource($process)) { proc_terminate($process, 9); proc_close($process); }
			throw $e;
		} catch (Throwable $e) {
			if ($stdout !== null && is_resource($stdout)) { fclose($stdout); }
			if ($stderrPipe !== null && is_resource($stderrPipe)) { fclose($stderrPipe); }
			if (is_resource($process)) { proc_terminate($process, 9); proc_close($process); }
			throw new StorageNotAvailableException('restic ' . $what . ' failed', 0, $e);
		} finally {
			if ($passwordFile !== null) {
				@unlink($passwordFile);
			}
		}
	}

	/**
	 * @param list<string> $args
	 * @return array{0: list<string>, 1: ?string}
	 */
	private function buildCommand(array $args): array {
		$command = [
			$this->binary,
			'--repo', $this->repo,
			'--no-lock',
		];

		$cacheDir = $this->getCacheDir();
		if ($cacheDir !== null) {
			$command[] = '--cache-dir';
			$command[] = $cacheDir;
		} else {
			// restic needs a writable cache directory; without one it refuses to
			// run, so fall back to not caching at all.
			$command[] = '--no-cache';
		}

		$passwordFile = null;

		if ($this->password !== '') {
			$passwordFile = tempnam(sys_get_temp_dir(), 'restic-nc-');
			if ($passwordFile === false || file_put_contents($passwordFile, $this->password) === false) {
				if (is_string($passwordFile)) {
					@unlink($passwordFile);
				}
				throw new StorageNotAvailableException('Could not create restic password file');
			}
			@chmod($passwordFile, 0600);
			$command[] = '--password-file';
			$command[] = $passwordFile;
		} else {
			$command[] = '--insecure-no-password';
		}

		return [array_merge($command, $args), $passwordFile];
	}

	private function getCacheDir(): ?string {
		if ($this->cacheDirUsable !== null) {
			return $this->cacheDirUsable ? trim((string)$this->cacheDir) : null;
		}

		$dir = trim((string)$this->cacheDir);
		if ($dir === '') {
			$this->cacheDirUsable = false;
			return null;
		}

		if (!is_dir($dir)) {
			@mkdir($dir, 0700, true);
		}

		$this->cacheDirUsable = is_dir($dir) && is_writable($dir);
		if (!$this->cacheDirUsable) {
			$this->logger->warning('Restic cache directory is not writable, disabling the restic cache', [
				'cacheDir' => $dir,
			]);
			return null;
		}

		return $dir;
	}

	private function describeExit(int $exitCode): string {
		return match ($exitCode) {
			10 => 'restic repository does not exist',
			11 => 'restic repository is locked',
			12 => 'restic repository password is incorrect',
			default => 'restic command failed (exit code ' . $exitCode . ')',
		};
	}

	private function logFailure(string $what, int $exitCode, string $stderr): void {
		$this->logger->error('restic command failed', [
			'command' => $what,
			'exitCode' => $exitCode,
			'stderr' => substr(trim($stderr), -2000),
		]);
	}

	private function cacheKey(string $suffix): string {
		return 'restic_' . sha1($this->cacheScope . "\0" . $suffix);
	}

	private function normalizePath(string $path): ?string {
		if ($path === '' || $path === '/') {
			return '/';
		}
		if ($path[0] !== '/') {
			$path = '/' . $path;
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
		return '/' . implode('/', $parts);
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
}
