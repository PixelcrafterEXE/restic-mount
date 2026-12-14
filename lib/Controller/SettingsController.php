<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Restic Mount contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ResticMount\Controller;

use OCA\ResticMount\Service\ExpiryService;
use OCA\ResticMount\Service\WritablePermissionService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IURLGenerator;

/**
 * Saves the admin-only expiry and writable-permission settings.
 */
class SettingsController extends Controller {
	public function __construct(
		string $appName,
		IRequest $request,
		private readonly ExpiryService $expiry,
		private readonly WritablePermissionService $writablePermission,
		private readonly IGroupManager $groupManager,
		private readonly IURLGenerator $urlGenerator,
	) {
		parent::__construct($appName, $request);
	}

	public function save(): RedirectResponse {
		$minutes = $this->request->getParam('auto_unmount_minutes', 0);
		if (!is_numeric($minutes) || (int)$minutes < 0) {
			return $this->redirect('error', 'The inactivity timeout must be a non-negative number of minutes.');
		}

		$groups = $this->request->getParam('writable_groups', []);
		if (!is_array($groups)) {
			$groups = [];
		}
		$groups = array_values(array_filter(
			$groups,
			fn ($groupId): bool => is_string($groupId) && $this->groupManager->get($groupId) !== null
		));

		$this->expiry->setTimeoutMinutes((int)$minutes);
		$this->writablePermission->setAllowedGroups($groups);

		return $this->redirect('message', 'Restic Mount settings saved.');
	}

	private function redirect(string $type, string $text): RedirectResponse {
		$url = $this->urlGenerator->linkToRoute('settings.AdminSettings.index', [
			'section' => 'restic_mount',
		]);
		return new RedirectResponse($url . '?' . $type . '=' . rawurlencode($text));
	}
}
