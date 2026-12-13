<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Restic Mount contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ResticMount\Repository;

final class Node {
	public const TYPE_DIR = 'dir';
	public const TYPE_FILE = 'file';
	public const TYPE_SYMLINK = 'symlink';

	public function __construct(
		public readonly string $name,
		public readonly string $type,
		public readonly int $size,
		public readonly int $mtime,
		public readonly ?string $linkTarget = null,
	) {
	}

	public function isDir(): bool {
		return $this->type === self::TYPE_DIR;
	}

	public function isSymlink(): bool {
		return $this->type === self::TYPE_SYMLINK;
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public static function fromRestic(array $data): ?self {
		$name = $data['name'] ?? null;
		if (!is_string($name) || $name === '' || str_contains($name, '/') || $name === '.' || $name === '..') {
			return null;
		}

		$type = $data['type'] ?? null;
		if (!is_string($type)) {
			return null;
		}
		$type = match ($type) {
			'dir' => self::TYPE_DIR,
			'symlink' => self::TYPE_SYMLINK,
			default => self::TYPE_FILE,
		};

		$mtime = 0;
		if (is_string($data['mtime'] ?? null)) {
			$mtime = Snapshot::parseTimestamp($data['mtime']) ?? 0;
		}

		$size = 0;
		if ($type !== self::TYPE_DIR && isset($data['size']) && is_numeric($data['size'])) {
			$size = max(0, (int)$data['size']);
		}

		$linkTarget = is_string($data['linktarget'] ?? null) ? $data['linktarget'] : null;

		return new self($name, $type, $size, $mtime, $linkTarget);
	}

	/**
	 * @return array{name: string, type: string, size: int, mtime: int, linkTarget: ?string}
	 */
	public function toArray(): array {
		return [
			'name' => $this->name,
			'type' => $this->type,
			'size' => $this->size,
			'mtime' => $this->mtime,
			'linkTarget' => $this->linkTarget,
		];
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public static function fromArray(array $data): ?self {
		if (!is_string($data['name'] ?? null) || !is_string($data['type'] ?? null)) {
			return null;
		}
		return new self(
			$data['name'],
			$data['type'],
			is_int($data['size'] ?? null) ? $data['size'] : 0,
			is_int($data['mtime'] ?? null) ? $data['mtime'] : 0,
			is_string($data['linkTarget'] ?? null) ? $data['linkTarget'] : null,
		);
	}
}
