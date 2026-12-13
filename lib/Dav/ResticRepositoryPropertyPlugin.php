<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Restic Mount contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ResticMount\Dav;

use OCA\DAV\Connector\Sabre\Node as DavNode;
use OCA\ResticMount\Repository\RepositoryDetector;
use Sabre\DAV\INode;
use Sabre\DAV\PropFind;
use Sabre\DAV\Server;
use Sabre\DAV\ServerPlugin;

/**
 * Adds a WebDAV property that tells the Files app whether a folder contains a
 * restic repository.
 *
 * The property is only calculated when the client asks for it.
 */
class ResticRepositoryPropertyPlugin extends ServerPlugin {
	public const PROPERTY_NAME = '{http://nextcloud.org/ns}restic-repository';

	public function __construct(
		private readonly RepositoryDetector $detector,
	) {
	}

	#[\Override]
	public function initialize(Server $server): void {
		$server->on('propFind', [$this, 'propFind']);
	}

	public function propFind(PropFind $propFind, INode $node): void {
		if (!in_array(self::PROPERTY_NAME, $propFind->getRequestedProperties(), true)) {
			return;
		}

		if (!($node instanceof DavNode)) {
			return;
		}

		$propFind->handle(
			self::PROPERTY_NAME,
			function () use ($node): string {
				return $this->detector->isRepositoryNode($node->getNode()) ? 'true' : 'false';
			}
		);
	}
}
