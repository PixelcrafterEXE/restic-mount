<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Restic Mount contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

return [
	'routes' => [
		[
			'name' => 'page#detect',
			'url' => '/detect',
			'verb' => 'POST',
		],
		[
			'name' => 'page#mount',
			'url' => '/mount',
			'verb' => 'POST',
		],
		[
			'name' => 'settings#save',
			'url' => '/settings',
			'verb' => 'POST',
		],
	],
];
