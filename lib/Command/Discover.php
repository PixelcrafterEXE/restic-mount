<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Restic Mount contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ResticMount\Command;

use OCA\ResticMount\Repository\RepositoryDiscovery;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Helper\Table;

/**
 * Lists restic repositories that were detected on this server.
 */
class Discover extends Command {
	public function __construct(
		private readonly RepositoryDiscovery $discovery,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this
			->setName('restic-mount:discover')
			->setDescription('Detect restic repositories on the server')
			->addOption(
				'output',
				null,
				InputOption::VALUE_REQUIRED,
				'Output format: plain or json',
				'plain'
			);
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$repositories = $this->discovery->discover();

		if ($input->getOption('output') === 'json') {
			$output->writeln((string)json_encode(array_map(
				static fn ($repository): array => $repository->toArray(),
				$repositories
			), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
			return Command::SUCCESS;
		}

		if ($repositories === []) {
			$output->writeln('<comment>No restic repository was detected.</comment>');
			return Command::SUCCESS;
		}

		$table = new Table($output);
		$table->setHeaders(['Repository', 'Type', 'Snapshots', 'Modified', 'Mounted']);
		foreach ($repositories as $repository) {
			$table->addRow([
				$repository->path,
				$repository->type,
				(string)$repository->snapshotCount,
				$repository->lastModified > 0 ? date('Y-m-d H:i:s', $repository->lastModified) : '-',
				$repository->alreadyMounted ? 'yes' : 'no',
			]);
		}
		$table->render();

		$output->writeln('');
		$output->writeln('Searched: ' . implode(', ', $this->discovery->getScanPaths()));

		return Command::SUCCESS;
	}
}
