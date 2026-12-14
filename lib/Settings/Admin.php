<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Restic Mount contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ResticMount\Settings;

use OCA\ResticMount\Service\ExpiryService;
use OCA\ResticMount\Service\WritablePermissionService;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IGroupManager;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\Settings\ISettings;

class Admin implements ISettings {
	public function __construct(
		private readonly ExpiryService $expiry,
		private readonly WritablePermissionService $writablePermission,
		private readonly IGroupManager $groupManager,
		private readonly IURLGenerator $url,
		private readonly IRequest $request,
	) {
	}

	#[\Override]
	public function getForm(): TemplateResponse {
		$groups = [];
		foreach ($this->groupManager->search('') as $group) {
			if ($group->getGID() !== 'admin') {
				$groups[] = [
					'id' => $group->getGID(),
					'name' => $group->getDisplayName(),
				];
			}
		}

		return new TemplateResponse('restic_mount', 'settings', [
			'timeoutMinutes' => $this->expiry->getTimeoutMinutes(),
			'writableGroups' => $this->writablePermission->getAllowedGroups(),
			'groups' => $groups,
			'actionUrl' => $this->url->linkToRoute('restic_mount.settings.save'),
			'message' => (string)$this->request->getParam('message', ''),
			'error' => (string)$this->request->getParam('error', ''),
		]);
	}

	#[\Override]
	public function getSection(): string {
		return 'restic_mount';
	}

	#[\Override]
	public function getPriority(): int {
		return 50;
	}
}
