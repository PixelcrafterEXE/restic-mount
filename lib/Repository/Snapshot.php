<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Restic Mount contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ResticMount\Repository;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;

final class Snapshot {
	public function __construct(
		public readonly string $id,
		public readonly string $shortId,
		public readonly int $timestamp,
		public readonly string $time,
		public readonly string $hostname,
		/** @var list<string> */
		public readonly array $tags,
	) {
	}

	/**
	 * Folder name shown in the storage root. UTC keeps it stable regardless of the
	 * server timezone; the snapshot ID makes it unambiguous.
	 */
	public function folderName(): string {
		return gmdate('Y-m-d_H-i-s', $this->timestamp) . '_' . substr($this->shortId, 0, 8);
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public static function fromRestic(array $data): ?self {
		$id = $data['id'] ?? null;
		if (!is_string($id) || $id === '') {
			return null;
		}

		$shortId = $data['short_id'] ?? substr($id, 0, 8);
		if (!is_string($shortId) || $shortId === '') {
			$shortId = substr($id, 0, 8);
		}

		$time = $data['time'] ?? null;
		if (!is_string($time) || ($timestamp = self::parseTimestamp($time)) === null) {
			return null;
		}

		$tags = $data['tags'] ?? [];
		if (!is_array($tags)) {
			$tags = [];
		}
		$tags = array_values(array_filter($tags, 'is_string'));

		return new self(
			$id,
			$shortId,
			$timestamp,
			$time,
			is_string($data['hostname'] ?? null) ? $data['hostname'] : '',
			$tags,
		);
	}

	public static function parseTimestamp(string $value): ?int {
		// restic uses nanosecond precision; PHP's parser accepts at most microseconds.
		$normalized = preg_replace('/(\.\d{6})\d+/', '$1', $value) ?? $value;
		try {
			$date = new DateTimeImmutable($normalized);
		} catch (Throwable) {
			return null;
		}
		return $date->getTimestamp();
	}

	public function utcTime(): string {
		return (new DateTimeImmutable('@' . $this->timestamp))
			->setTimezone(new DateTimeZone('UTC'))
			->format('Y-m-d H:i:s \U\T\C');
	}

	/**
	 * @return array{id: string, shortId: string, timestamp: int, time: string, hostname: string, tags: list<string>}
	 */
	public function toArray(): array {
		return [
			'id' => $this->id,
			'shortId' => $this->shortId,
			'timestamp' => $this->timestamp,
			'time' => $this->time,
			'hostname' => $this->hostname,
			'tags' => $this->tags,
		];
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public static function fromArray(array $data): ?self {
		$id = $data['id'] ?? null;
		$shortId = $data['shortId'] ?? null;
		$timestamp = $data['timestamp'] ?? null;
		if (!is_string($id) || !is_string($shortId) || !is_int($timestamp)) {
			return null;
		}

		$tags = $data['tags'] ?? [];
		return new self(
			$id,
			$shortId,
			$timestamp,
			is_string($data['time'] ?? null) ? $data['time'] : gmdate('c', $timestamp),
			is_string($data['hostname'] ?? null) ? $data['hostname'] : '',
			is_array($tags) ? array_values(array_filter($tags, 'is_string')) : [],
		);
	}
}
