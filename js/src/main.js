import axios from '@nextcloud/axios'
import { loadState } from '@nextcloud/initial-state'
import { translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'

const APP_ID = 'restic_mount'
const ACTION_ID = 'restic-mount-repository'
const DAV_PROPERTY = 'nc:restic-repository'
const ATTRIBUTE = 'restic-repository'
const ICON = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="16" height="16" fill="currentColor"><path d="M12 2 3 6.5v11L12 22l9-4.5v-11L12 2Zm0 2.2 6.7 3.35L12 10.9 5.3 7.55 12 4.2ZM5 9.2l6 3v7.1l-6-3V9.2Zm8 10.1v-7.1l6-3v7.1l-6 3Z"/></svg>'

let state = { filesApi: 'legacy', canWrite: false }
try {
	state = { ...state, ...loadState(APP_ID, 'restic-mount', {}) }
} catch (error) {
	console.debug('Restic Mount: using the legacy Files API', error)
}

function getV4Scope() {
	if (state.filesApi !== 'v4') {
		return null
	}

	window._nc_files_scope ??= {}
	window._nc_files_scope.v4_0 ??= {}
	return window._nc_files_scope.v4_0
}

/**
 * Add a value to a lazily initialized global array without discarding the
 * defaults that the Files app assigns later.
 */
function addToLazyGlobal(object, key, value) {
	if (Array.isArray(object[key])) {
		if (!object[key].includes(value)) {
			object[key].push(value)
		}
		return
	}

	let current
	Object.defineProperty(object, key, {
		configurable: true,
		enumerable: true,
		get: () => current,
		set: (next) => {
			current = Array.isArray(next) ? next : []
			if (!current.includes(value)) {
				current.push(value)
			}
		},
	})
}

function registerDavProperty() {
	const scope = getV4Scope()
	if (scope) {
		addToLazyGlobal(scope, 'davProperties', DAV_PROPERTY)
		return
	}

	// Nextcloud 31–34 use the older @nextcloud/files DAV registry.
	addToLazyGlobal(window, '_nc_dav_properties', DAV_PROPERTY)
}

function getRegistry(scope) {
	if (!scope.registry) {
		const registry = new EventTarget()
		registry.dispatchTypedEvent = (type, event) => registry.dispatchEvent(event)
		scope.registry = registry
	}
	return scope.registry
}

function notifyV4(scope, action) {
	const event = new CustomEvent('register:action', { detail: action })
	getRegistry(scope).dispatchEvent(event)
}

function registerAction(action) {
	const scope = getV4Scope()
	if (scope) {
		scope.fileActions ??= new Map()
		if (!scope.fileActions.has(action.id)) {
			scope.fileActions.set(action.id, action)
		}
		// The Files app reads the map when it mounts. Notify it once more after
		// the page has loaded, without emitting a duplicate registration.
		window.addEventListener('load', () => notifyV4(scope, action), { once: true })
		return
	}

	if (window.OCA?.Files?.fileActions?.registerAction) {
		window.OCA.Files.fileActions.registerAction(action)
		return
	}

	// @nextcloud/files v3 keeps actions in this array. Install it before the
	// library creates an empty array, without replacing other registrations.
	if (!Array.isArray(window._nc_fileactions)) {
		window._nc_fileactions = []
	}
	if (!window._nc_fileactions.some((entry) => entry.id === action.id)) {
		window._nc_fileactions.push(action)
	}
}

function actionNodes(input) {
	if (Array.isArray(input)) {
		return input
	}
	// Nextcloud 35 passes an action context instead of the documented argument
	// list: { nodes, view, folder, contents, trigger? }.
	if (Array.isArray(input?.nodes)) {
		return input.nodes
	}
	if (input?.nodes) {
		return [input.nodes]
	}
	if (input && typeof input === 'object' && (input.type || input.basename || input.attributes)) {
		return [input]
	}
	return null
}

function isRepositoryActionEnabled(input) {
	const nodes = actionNodes(input)
	// The legacy Files action API passes a filename instead of Node objects.
	if (nodes === null) {
		return true
	}
	if (nodes.length !== 1) {
		return false
	}

	const file = nodes[0]
	const detected = file.attributes?.[ATTRIBUTE] ?? file[ATTRIBUTE]
	if (file.type !== 'folder' && file.type !== 'directory') {
		return false
	}

	return detected === true || detected === 'true' || detected === 1 || detected === '1'
}

function nodePath(node) {
	const parent = node.dirname || '/'
	const name = node.basename || node.displayname
	return `${parent === '/' ? '' : parent}/${name}`
}

function suggestedMountPoint(path) {
	const segments = path.split('/').filter(Boolean)
	const name = segments.pop() || 'Restic'
	return `/${[...segments, `${name} (restic)`].join('/')}`
}

function escapeHtml(value) {
	return String(value).replace(/[&<>"']/g, (character) => ({
		'&': '&amp;',
		'<': '&lt;',
		'>': '&gt;',
		'"': '&quot;',
		"'": '&#039;',
	})[character])
}

function notify(message, type) {
	const notification = document.createElement('div')
	notification.className = `restic-mount-notification restic-mount-notification--${type}`
	notification.setAttribute('role', type === 'error' ? 'alert' : 'status')
	notification.textContent = message
	document.body.appendChild(notification)
	window.setTimeout(() => notification.remove(), type === 'error' ? 8000 : 5000)
}

function openMountDialog(path) {
	return new Promise((resolve) => {
		const dialog = document.createElement('dialog')
		dialog.className = 'restic-mount-dialog'
		dialog.setAttribute('aria-labelledby', 'restic-mount-dialog-title')
		dialog.innerHTML = `
			<form class="restic-mount-dialog__form">
				<h2 id="restic-mount-dialog-title">${escapeHtml(t(APP_ID, 'Mount restic repository'))}</h2>
				<p>${escapeHtml(t(APP_ID, 'This folder contains a restic repository. A personal mount will be created next to it.'))}</p>
				<p class="restic-mount-dialog__repository"><code>${escapeHtml(path)}</code></p>
				<label for="restic-mount-point">${escapeHtml(t(APP_ID, 'Mount point'))}</label>
				<input id="restic-mount-point" name="mount_point" type="text" required value="${escapeHtml(suggestedMountPoint(path))}">
				<label for="restic-mount-password">${escapeHtml(t(APP_ID, 'Repository password'))}</label>
				<input id="restic-mount-password" name="password" type="password" autocomplete="off" autofocus>
				<p class="restic-mount-dialog__hint">${escapeHtml(t(APP_ID, 'Leave empty for a repository without a password. The password is stored encrypted by Nextcloud.'))}</p>
				${state.canWrite ? `
					<div class="restic-mount-dialog__writable">
						<input id="restic-mount-writable" name="writable" type="checkbox" value="1">
						<label for="restic-mount-writable">${escapeHtml(t(APP_ID, 'Enable a writable restored workspace'))}</label>
					</div>
					<p class="restic-mount-dialog__hint">${escapeHtml(t(APP_ID, 'The Writable folder is a working copy of the newest snapshot. Archived snapshots remain read-only and changes are not written back to restic.'))}</p>
				` : ''}
				<p class="restic-mount-dialog__error" role="alert" hidden></p>
				<div class="restic-mount-dialog__buttons">
					<button type="button" data-action="cancel">${escapeHtml(t(APP_ID, 'Cancel'))}</button>
					<button type="submit" class="primary">${escapeHtml(t(APP_ID, 'Mount'))}</button>
				</div>
			</form>`

		const form = dialog.querySelector('form')
		const error = dialog.querySelector('.restic-mount-dialog__error')
		const cancel = dialog.querySelector('[data-action="cancel"]')
		const submit = dialog.querySelector('[type="submit"]')
		let settled = false

		const finish = (result) => {
			if (!settled) {
				settled = true
				resolve(result)
			}
		}

		cancel.addEventListener('click', () => {
			finish(null)
			dialog.close()
		})
		dialog.addEventListener('cancel', () => finish(null))
		dialog.addEventListener('close', () => {
			finish(null)
			dialog.remove()
		})

		form.addEventListener('submit', async (event) => {
			event.preventDefault()
			error.hidden = true
			submit.disabled = true
			cancel.disabled = true
			submit.textContent = t(APP_ID, 'Mounting…')

			try {
				const response = await axios.post(generateUrl('/apps/restic_mount/mount'), {
					path,
					mount_point: form.elements.mount_point.value,
					password: form.elements.password.value,
					writable: state.canWrite && form.elements.writable?.checked === true,
				})
				finish(true)
				dialog.close()
				notify(response.data.writable
					? t(APP_ID, 'Repository mounted with a writable workspace at {path}', { path: response.data.mountPoint })
					: t(APP_ID, 'Repository mounted read-only at {path}', { path: response.data.mountPoint }), 'success')
				// Refresh the current file list so the new sibling mount appears.
				window.setTimeout(() => window.location.reload(), 500)
			} catch (requestError) {
				const message = requestError?.response?.data?.error || requestError.message
				error.textContent = message
				error.hidden = false
				submit.disabled = false
				cancel.disabled = false
				submit.textContent = t(APP_ID, 'Mount')
				notify(message, 'error')
			}
		})

		document.body.appendChild(dialog)
		dialog.showModal()
		dialog.querySelector('#restic-mount-password').focus()
	})
}

const action = {
	id: ACTION_ID,
	name: ACTION_ID,
	displayName: () => t(APP_ID, 'Mount restic repository'),
	title: () => t(APP_ID, 'Mount this repository as personal external storage'),
	iconSvgInline: () => ICON,
	enabled: isRepositoryActionEnabled,
	exec: async (input) => {
		const nodes = actionNodes(input)
		if (!nodes || nodes.length !== 1) {
			throw new Error(t(APP_ID, 'Select one restic repository folder.'))
		}
		return openMountDialog(nodePath(nodes[0]))
	},
	actionHandler: (fileName, context) => {
		const directory = context?.dir || context?.directory || '/'
		const path = `${directory === '/' ? '' : directory}/${fileName}`
		openMountDialog(path)
	},
	permissions: 1,
	order: 45,
}

registerDavProperty()
registerAction(action)
