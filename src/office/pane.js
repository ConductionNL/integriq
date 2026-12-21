/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The Word and Excel task pane: "Send to intake" for the document open in
 * Word or Excel.
 *
 * Word and Excel frame this page (templates/office-pane.php). It is the
 * Outlook pane (src/outlook/pane.js) with a different thing to send:
 *  1. Office.js loads and the pane waits for the Word or Excel host;
 *  2. sign-in is the Outlook pane's login flow v2 in an Office dialog. Word
 *     and Excel have no roaming settings, and document settings would write
 *     the app password into the document, so the credential is kept in the
 *     pane's own local storage;
 *  3. the title field starts as the document's file name and can be changed:
 *     it is what a routing rule reads (`fields.title`);
 *  4. the whole document is read with `getFileAsync` (File 1.1, compressed,
 *     slice by slice) and posted as `file` with `title` and `host` to
 *     `POST /api/office-intake/document`;
 *  5. the pane says what happened: a case was opened, or the document waits
 *     in the intake inbox because no rule matched.
 *
 * @spec openspec/changes/office-document-intake-pane/specs/intake-channels/spec.md#requirement-a-word-or-excel-user-sends-the-open-document-to-intake-from-a-task-pane-req-odi-001
 */

import { CREDENTIAL_KEY, Pane, routeUrl } from '../outlook/pane.js'

/** Where Office.js lives (the policy of templates/office-pane.php allows this host only). */
export const OFFICE_JS_URL =
	'https://appsforoffice.microsoft.com/lib/1/hosted/office.js'

/** The requirement set that offers `getFileAsync`. */
export const FILE_REQUIREMENT = '1.1'

/** The slice size the pane asks Office for (4 MB, the largest Office allows). */
const SLICE_SIZE = 4 * 1024 * 1024

/** The Open XML type of each host's document. */
const MIME = {
	word: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
	excel: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
}

/**
 * The application the pane runs in, as the intake channel names it.
 *
 * @param {object} office The Office global.
 * @return {'word'|'excel'|''} The host, or '' for any other.
 */
export function hostOf(office) {
	const host = String(office?.context?.host ?? '').toLowerCase()
	if (host === 'word' || host === 'excel') {
		return host
	}
	return ''
}

/**
 * The document's file name from its address, without the extension.
 *
 * @param {string} url `Office.context.document.url`: a path, a file URL or a web address.
 * @return {string} The name, or '' for an unsaved document.
 */
export function titleFromUrl(url) {
	const path = String(url ?? '').split(/[?#]/)[0]
	const last = path.split(/[\\/]/).pop() ?? ''
	let name = last
	try {
		name = decodeURIComponent(last)
	} catch {
		// A name that is not percent-encoded stays as it is.
	}
	return name.replace(/\.[^.]+$/, '').trim()
}

/**
 * The file name the document is sent under.
 *
 * @param {string} title The title.
 * @param {'word'|'excel'} host The host.
 * @return {string} The file name.
 */
export function fileNameOf(title, host) {
	const base = title.trim() !== '' ? title.trim() : 'document'
	return `${base}.${host === 'excel' ? 'xlsx' : 'docx'}`
}

/**
 * The message key for a send answer.
 *
 * @param {object} body The send response: `{ status }`.
 * @return {'routed'|'held'} The outcome.
 */
export function documentOutcomeOf(body) {
	return body?.status === 'routed' ? 'routed' : 'held'
}

/**
 * Wrap an Office async call in a promise.
 *
 * @param {Function} call Receives the Office callback.
 * @return {Promise<*>} The result's value.
 */
function officeAsync(call) {
	return new Promise((resolve, reject) => {
		call((result) => {
			if (result.status === 'succeeded') {
				resolve(result.value)
			} else {
				reject(result.error ?? new Error('Office call failed'))
			}
		})
	})
}

/**
 * Read the whole open document as bytes, slice by slice.
 *
 * @param {object} office The Office global.
 * @return {Promise<Uint8Array>} The document.
 */
export async function readDocument(office) {
	const file = await officeAsync((done) =>
		office.context.document.getFileAsync(
			office.FileType.Compressed,
			{ sliceSize: SLICE_SIZE },
			done,
		),
	)
	try {
		const parts = []
		let length = 0
		for (let index = 0; index < file.sliceCount; index++) {
			const slice = await officeAsync((done) =>
				file.getSliceAsync(index, done),
			)
			const bytes = Uint8Array.from(slice.data)
			parts.push(bytes)
			length += bytes.length
		}
		const whole = new Uint8Array(length)
		let offset = 0
		for (const part of parts) {
			whole.set(part, offset)
			offset += part.length
		}
		return whole
	} finally {
		file.closeAsync(() => {})
	}
}

/**
 * The pane, for a document instead of a mail.
 */
export class DocumentPane extends Pane {
	/**
	 * @param {HTMLElement} root The pane element from the template.
	 * @param {object} deps The world the pane talks to (overridable in tests).
	 * @param {Function} deps.fetch The fetch function.
	 * @param {object} deps.office The Office global.
	 * @param {string} deps.here The pane's own URL.
	 * @param {Storage} deps.storage Where the credential is kept.
	 */
	constructor(root, deps) {
		super(root, deps)
		this.storage = deps.storage
		this.titleInput = root.querySelector('.integriq-office-pane__title')
	}

	/**
	 * The stored credential, or null.
	 *
	 * @return {{loginName: string, appPassword: string}|null}
	 */
	credential() {
		try {
			const stored = JSON.parse(this.storage.getItem(CREDENTIAL_KEY) ?? 'null')
			if (stored && stored.loginName && stored.appPassword) {
				return stored
			}
		} catch {
			// An unreadable entry is no credential.
		}
		return null
	}

	/**
	 * Keep or drop the credential.
	 *
	 * @param {object|null} credential The credential, or null to sign out.
	 * @return {Promise<void>}
	 */
	async storeCredential(credential) {
		if (credential === null) {
			this.storage.removeItem(CREDENTIAL_KEY)
			return
		}
		this.storage.setItem(
			CREDENTIAL_KEY,
			JSON.stringify({
				loginName: credential.loginName,
				appPassword: credential.appPassword,
			}),
		)
	}

	/**
	 * Render what the user can do now.
	 *
	 * @return {void}
	 */
	render() {
		if (
			hostOf(this.office) === ''
			|| !this.office.context.requirements.isSetSupported(
				'File',
				FILE_REQUIREMENT,
			)
		) {
			this.say(this.strings.notSupported)
			this.offer([])
			return
		}
		if (this.titleInput && this.titleInput.value === '') {
			this.titleInput.value = titleFromUrl(this.office.context.document?.url)
		}
		if (this.credential() === null) {
			// Leave the status alone: a failed sign-in has just said so, and
			// sign-out clears it itself before it renders.
			this.offer([
				{ label: this.strings.signIn, onClick: () => this.signIn() },
			])
			return
		}
		this.offer(this.sendButtons())
	}

	/**
	 * Send and sign out, the buttons of a signed-in pane.
	 *
	 * @return {Array<object>} The buttons.
	 */
	sendButtons() {
		return [
			{ label: this.strings.send, onClick: () => this.send() },
			{ label: this.strings.signOut, onClick: () => this.signOut() },
		]
	}

	/**
	 * Send the open document to intake.
	 *
	 * @return {Promise<void>}
	 */
	async send() {
		const credential = this.credential()
		if (credential === null) {
			this.render()
			return
		}
		this.say(this.strings.sending)
		try {
			const host = hostOf(this.office)
			const title = this.titleInput ? this.titleInput.value.trim() : ''
			const bytes = await readDocument(this.office)
			const form = new FormData()
			form.append(
				'file',
				new Blob([bytes], { type: MIME[host] }),
				fileNameOf(title, host),
			)
			form.append('title', title)
			form.append('host', host)
			const response = await this.fetch(
				routeUrl('/apps/integriq/api/office-intake/document', this.here),
				{ method: 'POST', headers: this.headers(credential), body: form },
			)
			if (response.status === 401) {
				await this.signOut()
				return
			}
			if (response.status === 403) {
				this.say(this.strings.notAllowed)
				return
			}
			if (!response.ok) {
				this.say(this.strings.failed)
				return
			}
			this.say(this.strings[documentOutcomeOf(await response.json())])
			this.offer(this.sendButtons())
		} catch {
			this.say(this.strings.failed)
		}
	}
}

/**
 * Start the pane once Word or Excel is ready.
 *
 * @return {Promise<void>}
 */
async function start() {
	const root = document.getElementById('integriq-office-pane')
	if (!root) {
		return
	}
	const pane = new DocumentPane(root, {
		fetch: window.fetch.bind(window),
		office: null,
		here: window.location.href,
		storage: window.localStorage,
	})
	try {
		await new Promise((resolve, reject) => {
			if (window.Office) {
				resolve()
				return
			}
			const script = document.createElement('script')
			script.src = OFFICE_JS_URL
			script.onload = () => resolve()
			script.onerror = () => reject(new Error('Office.js did not load'))
			document.head.appendChild(script)
		})
		await new Promise((resolve) => window.Office.onReady(resolve))
		pane.office = window.Office
		pane.render()
	} catch {
		pane.say(pane.strings.notSupported)
	}
}

if (typeof document !== 'undefined') {
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', start)
	} else {
		start()
	}
}
