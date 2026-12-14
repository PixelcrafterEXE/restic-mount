<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Restic Mount contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ResticMount\AppInfo;

use OCA\DAV\Events\SabrePluginAddEvent;
use OCA\Files\Event\LoadAdditionalScriptsEvent;
use OCA\Files_External\Lib\Config\IBackendProvider;
use OCA\Files_External\Service\BackendService;
use OCA\ResticMount\Backend\ResticBackend;
use OCA\ResticMount\Listener\LoadAdditionalScriptsListener;
use OCA\ResticMount\Listener\SabrePluginAddListener;
use OCA\ResticMount\Settings\Admin;
use OCA\ResticMount\Settings\AdminSection;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\IConfig;
use OCP\Settings\IManager as ISettingsManager;
use Psr\Log\LoggerInterface;

class Application extends App implements IBootstrap, IBackendProvider {
	public const APP_ID = 'restic_mount';

	public function __construct(array $urlParams = []) {
		parent::__construct(self::APP_ID, $urlParams);
	}

	public function register(IRegistrationContext $context): void {
		$context->registerEventListener(LoadAdditionalScriptsEvent::class, LoadAdditionalScriptsListener::class);
		$context->registerEventListener(SabrePluginAddEvent::class, SabrePluginAddListener::class);
	}

	public function boot(IBootContext $context): void {
		if (!class_exists(BackendService::class)) {
			// files_external is a hard dependency, but apps can be disabled.
			$context->injectFn(function (LoggerInterface $logger): void {
				$logger->warning('Restic Mount needs the files_external app to be enabled');
			});
			return;
		}

		$context->injectFn(function (BackendService $backendService): void {
			$backendService->registerBackendProvider($this);
		});

		$context->injectFn(function (IConfig $config): void {
			if ($config->getAppValue(self::APP_ID, 'personal_mount_configured', 'no') === 'yes') {
				return;
			}

			// files_external has its own personal-mount allowlist. Enable only
			// restic when no other backends were configured, and never override
			// this choice again after the administrator changes it.
			$config->setAppValue('files_external', 'allow_user_mounting', 'yes');
			$backends = array_values(array_filter(explode(
				',',
				$config->getAppValue('files_external', 'user_mounting_backends', '')
			)));
			if (!in_array('restic', $backends, true)) {
				$backends[] = 'restic';
			}
			$config->setAppValue('files_external', 'user_mounting_backends', implode(',', $backends));
			$config->setAppValue(self::APP_ID, 'personal_mount_configured', 'yes');
		});

		$context->injectFn(function (ISettingsManager $settingsManager): void {
			$settingsManager->registerSection(ISettingsManager::SETTINGS_ADMIN, AdminSection::class, self::APP_ID);
			$settingsManager->registerSetting(ISettingsManager::SETTINGS_ADMIN, Admin::class, self::APP_ID);
		});
	}

	/**
	 * @return list<ResticBackend>
	 */
	public function getBackends(): array {
		return [
			$this->getContainer()->get(ResticBackend::class),
		];
	}
}
