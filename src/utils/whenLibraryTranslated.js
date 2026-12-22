/**
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 */

/**
 * Run `mount` once the library's strings are registered.
 *
 * `registerTranslations()` of @conduction/nextcloud-vue returns a promise while
 * the reader's catalogue is still on its way (an older library returns nothing).
 * `t()` is not reactive, so a page mounted before that promise settles keeps the
 * English it drew. A failed load still mounts: the strings then read English.
 *
 * @param {Promise|null|undefined} ready What registerTranslations() returned.
 * @param {() => void} mount Mounts the app.
 */
export function whenLibraryTranslated(ready, mount) {
	if (ready && typeof ready.then === 'function') {
		ready.then(mount, mount)
		return
	}
	mount()
}
