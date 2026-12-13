<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Restic Mount contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ResticMount\Listener;

use OCA\Files\Event\LoadAdditionalScriptsEvent;
use OCA\ResticMount\AppInfo\Application;
use OCP\AppFramework\Services\IInitialState;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Util;

/** @template-implements IEventListener<LoadAdditionalScriptsEvent> */
class LoadAdditionalScriptsListener implements IEventListener {
	public function __construct(
		private readonly IInitialState $initialState,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if (!($event instanceof LoadAdditionalScriptsEvent)) {
			return;
		}

		$version = Util::getVersion();
		$this->initialState->provideInitialState('restic-mount', [
			'property' => 'restic-repository',
			'propertyName' => 'nc:restic-repository',
			'filesApi' => ((int)($version[0] ?? 0)) >= 35 ? 'v4' : 'legacy',
		]);

		// The init script registers the DAV property and the context menu
		// action before the Files app requests the directory listing.
		Util::addInitScript(Application::APP_ID, 'restic-mount');
		Util::addStyle(Application::APP_ID, 'restic-mount');
	}
}
