<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Restic Mount contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * @var array $_ timeoutMinutes, writableGroups, groups, actionUrl, message, error
 * @var \OCP\IL10N $l
 */

$timeoutMinutes = (int)($_['timeoutMinutes'] ?? 0);
$writableGroups = $_['writableGroups'] ?? [];
$groups = $_['groups'] ?? [];
$actionUrl = $_['actionUrl'] ?? '';
$message = $_['message'] ?? '';
$error = $_['error'] ?? '';
?>
<div id="restic-mount-admin" class="section">
	<h2><?php p($l->t('Restic Mount')); ?></h2>

	<?php if ($message !== '') { ?>
		<p class="settings-hint" style="color: var(--color-success); font-weight: bold;"><?php p($message); ?></p>
	<?php } ?>
	<?php if ($error !== '') { ?>
		<p class="settings-hint" style="color: var(--color-error); font-weight: bold;"><?php p($error); ?></p>
	<?php } ?>

	<p class="settings-hint">
		<?php p($l->t('Personal mounts are created by users from the Files context menu. These settings control inactivity cleanup and who may enable a writable restored workspace.')); ?>
	</p>

	<form method="post" action="<?php p($actionUrl); ?>">
		<input type="hidden" name="requesttoken" value="<?php p($_['requesttoken'] ?? ''); ?>">

		<h3><?php p($l->t('Automatic unmounting')); ?></h3>
		<p>
			<label for="restic-auto-unmount"><?php p($l->t('Remove personal mounts after this many minutes of inactivity')); ?></label><br>
			<input type="number" id="restic-auto-unmount" name="auto_unmount_minutes"
				   min="0" max="525600" step="1" value="<?php p((string)$timeoutMinutes); ?>" size="10">
		</p>
		<p class="settings-hint">
			<?php p($l->t('Set to 0 to disable automatic unmounting. For example, 1440 is one day and 10080 is one week. Activity is recorded when a mount is browsed or downloaded from. Global mounts are never removed.')); ?>
		</p>

		<h3><?php p($l->t('Writable workspace permission')); ?></h3>
		<p>
			<label for="restic-writable-groups"><?php p($l->t('Groups that may enable a writable restored workspace')); ?></label><br>
			<select id="restic-writable-groups" name="writable_groups[]" multiple size="5" style="min-width: 280px;">
				<?php foreach ($groups as $group) { ?>
					<option value="<?php p($group['id']); ?>" <?php p(in_array($group['id'], $writableGroups, true) ? 'selected' : ''); ?>>
						<?php p($group['name']); ?> (<?php p($group['id']); ?>)
					</option>
				<?php } ?>
			</select>
		</p>
		<p class="settings-hint">
			<?php p($l->t('Administrators are always allowed. Archived snapshots remain read-only; the writable workspace is a restored working tree and does not write back to the repository.')); ?>
		</p>

		<p>
			<button type="submit" class="primary"><?php p($l->t('Save settings')); ?></button>
		</p>
	</form>
</div>
