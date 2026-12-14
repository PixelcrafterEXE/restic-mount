<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Restic Mount contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ResticMount\Backend;

use OCA\Files_External\Lib\Auth\AuthMechanism;
use OCA\Files_External\Lib\Auth\NullMechanism;
use OCA\Files_External\Lib\Backend\Backend;
use OCA\Files_External\Lib\DefinitionParameter;
use OCA\Files_External\Lib\StorageConfig;
use OCA\Files_External\Service\BackendService;
use OCA\ResticMount\Storage\ResticStorage;
use OCP\IL10N;
use OCP\IUser;

class ResticBackend extends Backend {
	public function __construct(IL10N $l, NullMechanism $legacyAuth) {
		$this
			->setIdentifier('restic')
			->setStorageClass(ResticStorage::class)
			->setText($l->t('Restic repository (personal mount)'))
			->addParameters([
				(new DefinitionParameter('repo', $l->t('Repository')))
					->setTooltip($l->t('Any repository accepted by restic, for example /srv/backup, sftp:host:/srv/backup or rest:https://host/')),
				(new DefinitionParameter('password', $l->t('Repository password')))
					->setType(DefinitionParameter::VALUE_PASSWORD)
					->setFlag(DefinitionParameter::FLAG_OPTIONAL)
					->setTooltip($l->t('Encrypted at rest by Nextcloud. Leave empty only for repositories without a password.')),
				(new DefinitionParameter('binary', $l->t('restic binary')))
					->setDefaultValue('restic')
					->setFlag(DefinitionParameter::FLAG_OPTIONAL)
					->setTooltip($l->t('Path to the restic executable available to the web server user.')),
				(new DefinitionParameter('cache_ttl', $l->t('Metadata cache TTL (seconds)')))
					->setDefaultValue('60')
					->setFlag(DefinitionParameter::FLAG_OPTIONAL)
					->setTooltip($l->t('How long directory listings and snapshot metadata are cached. Set to 0 to disable caching.')),
				(new DefinitionParameter('cache_dir', $l->t('restic cache directory')))
					->setFlag(DefinitionParameter::FLAG_OPTIONAL)
					->setTooltip($l->t('Optional writable directory used by restic to cache repository indexes. Strongly recommended for remote repositories. Leave empty to disable restic caching.')),
				(new DefinitionParameter('show_latest', $l->t('Show “Latest” shortcut')))
					->setType(DefinitionParameter::VALUE_BOOLEAN)
					->setDefaultValue(true)
					->setFlag(DefinitionParameter::FLAG_OPTIONAL)
					->setTooltip($l->t('Add a virtual folder pointing at the newest snapshot.')),
				(new DefinitionParameter('writable', $l->t('Writable restored workspace')))
					->setType(DefinitionParameter::VALUE_BOOLEAN)
					->setDefaultValue(false)
					->setFlag(DefinitionParameter::FLAG_OPTIONAL)
					->setTooltip($l->t('Add a writable working tree restored from the newest snapshot. Archived snapshots remain read-only.')),
			])
			// Nextcloud reads personal mounts through UserGlobalStoragesService,
			// which requires ADMIN compatibility visibility. Global creation is
			// rejected in validateStorage() below.
			->setAllowedVisibility(BackendService::VISIBILITY_DEFAULT)
			->setPriority(BackendService::PRIORITY_DEFAULT + 50)
			->addAuthScheme(AuthMechanism::SCHEME_NULL)
			->setLegacyAuthMechanism($legacyAuth);
	}

	public function manipulateStorageConfig(StorageConfig &$storage, ?IUser $user = null): void {
		parent::manipulateStorageConfig($storage, $user);
		$storage->setBackendOption('mount_id', (string)(int)$storage->getId());
	}

	public function validateStorage(StorageConfig $storage) {
		if (!parent::validateStorage($storage)) {
			return false;
		}

		if ($storage->getType() === StorageConfig::MOUNT_TYPE_ADMIN) {
			// Restic Mount supports personal mounts only.
			return false;
		}

		$repo = trim((string)$storage->getBackendOption('repo'));
		if ($repo === '') {
			return false;
		}

		$ttl = $storage->getBackendOption('cache_ttl');
		if ($ttl !== null && $ttl !== '' && (!is_numeric($ttl) || (int)$ttl < 0)) {
			return false;
		}

		return true;
	}
}
