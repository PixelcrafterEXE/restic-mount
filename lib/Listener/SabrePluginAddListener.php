<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Restic Mount contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ResticMount\Listener;

use OCA\DAV\Events\SabrePluginAddEvent;
use OCA\ResticMount\Dav\ResticRepositoryPropertyPlugin;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Container\ContainerInterface;

/** @template-implements IEventListener<SabrePluginAddEvent> */
class SabrePluginAddListener implements IEventListener {
	public function __construct(
		private readonly ContainerInterface $container,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if (!($event instanceof SabrePluginAddEvent)) {
			return;
		}

		$event->getServer()->addPlugin($this->container->get(ResticRepositoryPropertyPlugin::class));
	}
}
