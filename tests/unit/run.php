<?php

declare(strict_types=1);

/**
 * Standalone tests for the pure metadata classes.
 *
 * Run with: php tests/unit/run.php
 *
 * SPDX-FileCopyrightText: 2026 Restic Mount contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

require __DIR__ . '/../../lib/Repository/Snapshot.php';
require __DIR__ . '/../../lib/Repository/Node.php';

use OCA\ResticMount\Repository\Node;
use OCA\ResticMount\Repository\Snapshot;

$checks = 0;

function check(bool $condition, string $message): void {
	global $checks;
	$checks++;
	if (!$condition) {
		fwrite(STDERR, "FAIL: {$message}\n");
		exit(1);
	}
}

function same(mixed $expected, mixed $actual, string $message): void {
	global $checks;
	$checks++;
	if ($expected !== $actual) {
		fwrite(STDERR, "FAIL: {$message}\n  expected: " . var_export($expected, true) . "\n  actual:   " . var_export($actual, true) . "\n");
		exit(1);
	}
}

$timestamp = Snapshot::parseTimestamp('2026-12-13T18:16:01.326442461+01:00');
check($timestamp !== null, 'nanosecond timestamp parses');
same(
	(new DateTimeImmutable('2026-12-13T18:16:01.326442+01:00'))->getTimestamp(),
	$timestamp,
	'nanosecond precision is truncated without changing the instant'
);
same(0, Snapshot::parseTimestamp('1970-01-01T00:00:00Z'), 'epoch parses');
same(null, Snapshot::parseTimestamp('not a date'), 'invalid timestamp is rejected');

$snapshotData = [
	'id' => '91b1bfd24479c88255dc7fe6a7d099b9b2530f5c7ee7d0461f416622c7be0a05',
	'short_id' => '91b1bfd2',
	'time' => '2026-12-13T18:16:01.326442461+01:00',
	'hostname' => 'backup-host',
	'tags' => ['daily', 'second'],
];
$snapshot = Snapshot::fromRestic($snapshotData);
check($snapshot !== null, 'snapshot metadata is parsed');
same('91b1bfd24479c88255dc7fe6a7d099b9b2530f5c7ee7d0461f416622c7be0a05', $snapshot->id, 'snapshot id');
same('91b1bfd2', $snapshot->shortId, 'snapshot short id');
same('backup-host', $snapshot->hostname, 'snapshot hostname');
same(['daily', 'second'], $snapshot->tags, 'snapshot tags');
same(gmdate('Y-m-d_H-i-s', $timestamp) . '_91b1bfd2', $snapshot->folderName(), 'snapshot folder name');

$snapshotAgain = Snapshot::fromArray($snapshot->toArray());
check($snapshotAgain !== null, 'cached snapshot metadata is parsed');
same($snapshot->toArray(), $snapshotAgain->toArray(), 'snapshot cache round trip');
same(null, Snapshot::fromRestic(['time' => '2026-12-13T18:16:01Z']), 'snapshot without id is rejected');
same(null, Snapshot::fromRestic(['id' => 'abc']), 'snapshot without time is rejected');

$file = Node::fromRestic([
	'name' => 'hello.txt',
	'type' => 'file',
	'size' => 15,
	'mtime' => '2026-12-13T18:16:01.296623394+01:00',
]);
check($file !== null, 'file node is parsed');
same('hello.txt', $file->name, 'file node name');
same(Node::TYPE_FILE, $file->type, 'file node type');
same(15, $file->size, 'file node size');
check(!$file->isDir(), 'file node is not a directory');
same($timestamp, $file->mtime, 'file node mtime');

$dir = Node::fromRestic([
	'name' => 'docs',
	'type' => 'dir',
	'mtime' => '2026-12-13T18:16:01.296623394+01:00',
]);
check($dir !== null, 'directory node is parsed');
check($dir->isDir(), 'directory node is a directory');
same(0, $dir->size, 'directory size is zero');

$link = Node::fromRestic([
	'name' => 'link',
	'type' => 'symlink',
	'mtime' => '2026-12-13T18:16:01.296623394+01:00',
]);
check($link !== null, 'symlink node is parsed');
check($link->isSymlink(), 'symlink node is a symlink');

same(null, Node::fromRestic(['name' => 'a/b', 'type' => 'file']), 'slashes in names are rejected');
same(null, Node::fromRestic(['name' => '..', 'type' => 'dir']), 'parent directory is rejected');
same(null, Node::fromRestic(['name' => 'x']), 'nodes without a type are rejected');

$nodeAgain = Node::fromArray($file->toArray());
check($nodeAgain !== null, 'cached node metadata is parsed');
same($file->toArray(), $nodeAgain->toArray(), 'node cache round trip');

echo "OK ({$checks} checks)\n";
