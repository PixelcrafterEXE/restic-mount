<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Restic Mount contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ResticMount\Command;

use OCA\ResticMount\Service\MountService;
use OCP\IUserManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Creates a read-only external storage mount for a restic repository.
 */
class AddMount extends Command {
	public function __construct(
		private readonly MountService $mountService,
		private readonly IUserManager $userManager,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this
			->setName('restic-mount:mount')
			->setDescription('Mount a restic repository as read-only external storage')
			->addArgument('repository', InputArgument::REQUIRED, 'Repository path or URL')
			->addArgument('mount-point', InputArgument::REQUIRED, 'Mount point inside the Files app')
			->addOption('password', null, InputOption::VALUE_REQUIRED, 'Repository password', '')
			->addOption('binary', null, InputOption::VALUE_REQUIRED, 'Path to the restic binary', 'restic')
			->addOption('cache-ttl', null, InputOption::VALUE_REQUIRED, 'Metadata cache TTL in seconds', '60')
			->addOption('cache-dir', null, InputOption::VALUE_REQUIRED, 'restic cache directory', '')
			->addOption('no-latest', null, InputOption::VALUE_NONE, 'Do not add the Latest shortcut')
			->addOption('user', null, InputOption::VALUE_REQUIRED, 'Create a personal mount for this user')
			->addOption('global', null, InputOption::VALUE_NONE, 'Create a global mount for all users')
			->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only show what would be created');
	}

	#[\Override]
	protected function execute(InputInterface $input, OutputInterface $output): int {
		$repository = trim((string)$input->getArgument('repository'));
		$mountPoint = '/' . trim((string)$input->getArgument('mount-point'), '/');

		if ($repository === '' || $mountPoint === '/') {
			$output->writeln('<error>Repository and mount point are required.</error>');
			return Command::FAILURE;
		}

		$options = [
			'binary' => trim((string)$input->getOption('binary')),
			'cache_ttl' => max(0, (int)$input->getOption('cache-ttl')),
			'cache_dir' => trim((string)$input->getOption('cache-dir')),
			'show_latest' => !$input->getOption('no-latest'),
		];

		$userId = trim((string)$input->getOption('user'));
		$global = (bool)$input->getOption('global');

		if ($userId === '' && !$global) {
			$output->writeln('<error>Use --user <uid> for a personal mount or --global for a mount that is available for all users.</error>');
			return Command::FAILURE;
		}

		if ($userId !== '' && $global) {
			$output->writeln('<error>--user and --global cannot be combined.</error>');
			return Command::FAILURE;
		}

		if ($input->getOption('dry-run')) {
			$output->writeln('<info>Would mount ' . $repository . ' at ' . $mountPoint . '</info>');
			return Command::SUCCESS;
		}

		try {
			if ($global) {
				$storage = $this->mountService->createGlobalMount(
					$repository,
					$mountPoint,
					(string)$input->getOption('password'),
					$options
				);
			} else {
				$user = $this->userManager->get($userId);
				if ($user === null) {
					$output->writeln('<error>User "' . $userId . '" does not exist.</error>');
					return Command::FAILURE;
				}

				$storage = $this->mountService->createPersonalMount(
					$repository,
					$mountPoint,
					(string)$input->getOption('password'),
					$options,
					$user
				);
			}
		} catch (Throwable $e) {
			$output->writeln('<error>' . $e->getMessage() . '</error>');
			return Command::FAILURE;
		}

		$output->writeln('<info>Storage created with id ' . $storage->getId() . '</info>');

		return Command::SUCCESS;
	}
}
