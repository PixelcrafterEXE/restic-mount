<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Restic Mount contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ResticMount\Repository;

/**
 * A restic repository that was found on the server.
 */
final class DetectedRepository {
	public const TYPE_DIRECTORY = 'directory';
	public const TYPE_REPOSITORY_FILE = 'repository-file';
	public const TYPE_ENVIRONMENT = 'environment';
	public const TYPE_CONFIGURED = 'configured';

	public function __construct(
		public readonly string $path,
		public readonly string $type,
		public readonly int $snapshotCount,
		public readonly int $lastModified,
		public readonly bool $alreadyMounted,
		public readonly string $source = '',
	) {
	}

	public function getLabel(): string {
		return $this->path;
	}

	/**
	 * @return array{path: string, type: string, snapshotCount: int, lastModified: int, alreadyMounted: bool, source: string}
	 */
	public function toArray(): array {
		return [
			'path' => $this->path,
			'type' => $this->type,
			'snapshotCount' => $this->snapshotCount,
			'lastModified' => $this->lastModified,
			'alreadyMounted' => $this->alreadyMounted,
			'source' => $this->source,
		];
	}
}
