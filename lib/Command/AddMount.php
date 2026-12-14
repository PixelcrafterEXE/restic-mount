<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Restic Mount contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ResticMount\Command;

use OCA\ResticMount\Service\MountService;
use OCA\ResticMount\Service\WritablePermissionService;
use OCP\IUserManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Creates a personal read-only external storage mount for a restic repository.
 */
class AddMount extends Command {
	public function __construct(
		private readonly MountService $mountService,
		private readonly IUserManager $userManager,
		private readonly WritablePermissionService $writablePermission,
	) {
		parent::__construct();
	}

	#[\Override]
	protected function configure(): void {
		$this
			->setName('restic-mount:mount')
			->setDescription('Mount a restic repository as personal external storage')
			->addArgument('repository', InputArgument::REQUIRED, 'Repository path or URL')
			->addArgument('mount-point', InputArgument::REQUIRED, 'Mount point inside the Files app')
			->addOption('password', null, InputOption::VALUE_REQUIRED, 'Repository password', '')
			->addOption('binary', null, InputOption::VALUE_REQUIRED, 'Path to the restic binary', 'restic')
			->addOption('cache-ttl', null, InputOption::VALUE_REQUIRED, 'Metadata cache TTL in seconds', '60')
			->addOption('cache-dir', null, InputOption::VALUE_REQUIRED, 'restic cache directory', '')
			->addOption('no-latest', null, InputOption::VALUE_NONE, 'Do not add the Latest shortcut')
			->addOption('user', null, InputOption::VALUE_REQUIRED, 'Create a personal mount for this user')
			->addOption('writable', null, InputOption::VALUE_NONE, 'Add a writable restored workspace (requires permission)')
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

		$userId = trim((string)$input->getOption('user'));
		if ($userId === '') {
			$output->writeln('<error>Use --user <uid> to choose the owner of the personal mount.</error>');
			return Command::FAILURE;
		}

		$user = $this->userManager->get($userId);
		if ($user === null) {
			$output->writeln('<error>User "' . $userId . '" does not exist.</error>');
			return Command::FAILURE;
		}

		$writable = (bool)$input->getOption('writable');
		if ($writable && !$this->writablePermission->canWrite($user)) {
			$output->writeln('<error>User "' . $userId . '" does not have permission to enable writable mounts.</error>');
			return Command::FAILURE;
		}

		$options = [
			'binary' => trim((string)$input->getOption('binary')),
			'cache_ttl' => max(0, (int)$input->getOption('cache-ttl')),
			'cache_dir' => trim((string)$input->getOption('cache-dir')),
			'show_latest' => !$input->getOption('no-latest'),
			'writable' => $writable,
		];

		if ($input->getOption('dry-run')) {
			$output->writeln('<info>Would mount ' . $repository . ' at ' . $mountPoint . ' for ' . $userId . '</info>');
			return Command::SUCCESS;
		}

		try {
			$storage = $this->mountService->createPersonalMount(
				$repository,
				$mountPoint,
				(string)$input->getOption('password'),
				$options,
				$user
			);
		} catch (Throwable $e) {
			$output->writeln('<error>' . $e->getMessage() . '</error>');
			return Command::FAILURE;
		}

		$output->writeln('<info>Personal storage created with id ' . $storage->getId() . '</info>');

		return Command::SUCCESS;
	}
}
