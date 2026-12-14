<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Restic Mount contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ResticMount\Controller;

use OCA\ResticMount\Repository\RepositoryDetector;
use OCA\ResticMount\Service\MountService;
use OCA\ResticMount\Service\WritablePermissionService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\Files\StorageNotAvailableException;
use OCP\IDBConnection;
use OCP\IRequest;
use OCP\IUserSession;
use Throwable;

/**
 * Handles the "mount this repository" action of the Files context menu.
 */
class PageController extends Controller {
	public function __construct(
		string $appName,
		IRequest $request,
		private readonly IUserSession $userSession,
		private readonly RepositoryDetector $detector,
		private readonly MountService $mountService,
		private readonly WritablePermissionService $writablePermission,
		private readonly IDBConnection $db,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * Check whether a folder of the current user contains a restic repository.
	 */
	#[NoAdminRequired]
	public function detect(): DataResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new DataResponse(['error' => 'Not authenticated.'], Http::STATUS_UNAUTHORIZED);
		}

		$path = (string)$this->request->getParam('path', '');
		$result = $this->detector->inspect($path);
		$result['canWrite'] = $this->writablePermission->canWrite($user);

		return new DataResponse($result, $result['isRepository'] ? Http::STATUS_OK : Http::STATUS_BAD_REQUEST);
	}

	/**
	 * Create a personal external storage mount for a detected restic repository.
	 */
	#[NoAdminRequired]
	public function mount(): DataResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new DataResponse(['error' => 'Not authenticated.'], Http::STATUS_UNAUTHORIZED);
		}

		$path = (string)$this->request->getParam('path', '');
		$result = $this->detector->inspect($path);

		if (!$result['isRepository']) {
			return new DataResponse(
				['error' => $result['reason'] !== '' ? $result['reason'] : 'This folder is not a restic repository.'],
				Http::STATUS_BAD_REQUEST
			);
		}

		if ($this->mountService->isMounted($result['repo'])) {
			return new DataResponse(
				['error' => 'This repository is already mounted.'],
				Http::STATUS_CONFLICT
			);
		}

		$mountPoint = trim((string)$this->request->getParam('mount_point', ''));
		if ($mountPoint === '') {
			$mountPoint = $result['mountPoint'];
		}
		$mountPoint = $this->normalizeMountPoint($mountPoint);

		if ($mountPoint === null) {
			return new DataResponse(['error' => 'The mount point is not valid.'], Http::STATUS_BAD_REQUEST);
		}

		$writable = filter_var($this->request->getParam('writable', false), FILTER_VALIDATE_BOOLEAN);
		if ($writable && !$this->writablePermission->canWrite($user)) {
			return new DataResponse(
				['error' => 'You do not have permission to enable writable mounts.'],
				Http::STATUS_FORBIDDEN
			);
		}

		$password = (string)$this->request->getParam('password', '');
		$cacheTtl = (int)$this->request->getParam('cache_ttl', 60);
		try {
			$storage = $this->mountService->createPersonalMount($result['repo'], $mountPoint, $password, [
				'cache_ttl' => max(0, $cacheTtl),
				'cache_dir' => '',
				'show_latest' => true,
				'writable' => $writable,
			]);
		} catch (StorageNotAvailableException $e) {
			// Wrong password, missing repository, restic not runnable, ...
			// Nothing has been saved at this point.
			return new DataResponse(
				['error' => 'Could not open the repository: ' . $e->getMessage()],
				Http::STATUS_BAD_REQUEST
			);
		} catch (Throwable $e) {
			// Saving the mount can fail inside a database transaction (for
			// example a lock wait timeout). Do not leave it open.
			while ($this->db->inTransaction()) {
				$this->db->rollBack();
			}
			return new DataResponse(
				['error' => 'Could not create the mount: ' . $e->getMessage()],
				Http::STATUS_INTERNAL_SERVER_ERROR
			);
		}

		return new DataResponse([
			'id' => (int)$storage->getId(),
			'mountPoint' => $mountPoint,
			'repo' => $result['repo'],
			'source' => $result['path'],
			'writable' => $writable,
		]);
	}

	/**
	 * Normalize and validate a mount point inside the user's files.
	 */
	private function normalizeMountPoint(string $mountPoint): ?string {
		$mountPoint = trim(str_replace('\\', '/', $mountPoint));
		if ($mountPoint === '' || preg_match('#[\x00-\x1F]#', $mountPoint) === 1) {
			return null;
		}

		$mountPoint = '/' . ltrim($mountPoint, '/');
		$segments = [];
		foreach (explode('/', $mountPoint) as $segment) {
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
}
