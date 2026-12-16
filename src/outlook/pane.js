/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The Outlook task pane: "Send to intake" for the mail open in Outlook.
 *
 * Outlook frames this page (templates/outlook-pane.php). The pane
 *  1. loads Office.js from Microsoft and waits for the mailbox host;
 *  2. signs in through Nextcloud login flow v2 in an Office dialog, because a
 *     Nextcloud session cookie does not reach the pane in every Outlook
 *     client, and keeps the app password in Office roaming settings;
 *  3. asks the mail import whether this user may import at all, so a user
 *     without the `mail.import` action reads why instead of a bare 403;
 *  4. reads the open message as EML (`getAsFileAsync`, Mailbox 1.14) and
 *     posts it as `file` to `POST /api/mail-intake/import` under the
 *     configured mailbox source;
 *  5. says what happened: filed with the case the mail mentions, a new case,
 *     or waiting unassigned in the intake inbox.
 *
 * Plain JavaScript on purpose: no Vue, no Nextcloud scripts, so the framed
 * page stays small. Strings arrive translated from the server.
 *
 * @spec openspec/changes/messaging-intake-routing-rules/specs/intake-channels/spec.md#requirement-an-outlook-user-sends-the-open-message-to-intake-from-a-task-pane-req-ire-004
 */

/** The roaming-settings key the pane keeps its sign-in under. */
export const CREDENTIAL_KEY = 'integriqCredential'

/** The Mailbox requirement set that offers `getAsFileAsync`. */
export const EML_REQUIREMENT = '1.14'

/** How often the pane polls login flow v2 while the sign-in dialog is open. */
const POLL_INTERVAL_MS = 2000

/** How long the pane polls before it gives up (login flow v2 tokens live 20 minutes). */
const POLL_LIMIT_MS = 20 * 60 * 1000

/**
 * The outcome key for an imported message, one of the three the pane names.
 *
 * @param {object} body The import response: `{ id, message: { status, linkedObject } }`.
 * @return {'linked'|'caseCreated'|'unassigned'} The outcome.
 */
export function outcomeOf(body) {
	const status = body?.message?.status
	if (status === 'linked' || status === 'caseCreated') {
		return status
	}
	return 'unassigned'
}

/**
 * The case an imported message reached, when it reached one.
 *
 * @param {object} body The import response.
 * @return {string} The linked object reference, or an empty string.
 */
export function linkedCaseOf(body) {
	if (outcomeOf(body) === 'unassigned') {
		return ''
	}
	return String(body?.message?.linkedObject ?? '')
}

/**
 * The `Authorization` header for a login flow v2 credential.
 *
 * @param {{loginName: string, appPassword: string}} credential The credential.
 * @return {string} The header value.
 */
export function basicAuth(credential) {
	const pair = `${credential.loginName}:${credential.appPassword}`
	const bytes = new TextEncoder().encode(pair)
	let binary = ''
	for (const byte of bytes) {
		binary += String.fromCharCode(byte)
	}
	return `Basic ${btoa(binary)}`
}

/**
 * The URL of a path on this instance, relative to the pane's own address.
 *
 * The pane lives at `<webroot>[/index.php]/apps/integriq/outlook/pane`, so
 * everything before `/apps/integriq/` is the prefix every route shares.
 *
 * @param {string} path A path starting at `/apps/...` or `/login/...`.
 * @param {string} here The pane's own URL.
 * @return {string} The absolute URL.
 */
export function routeUrl(path, here) {
	const url = new URL(here)
	const at = url.pathname.indexOf('/apps/integriq/')
	const prefix = at >= 0 ? url.pathname.slice(0, at) : ''
	return `${url.origin}${prefix}${path}`
}

/**
 * Turn the base64 EML Office hands over into a file.
 *
 * @param {string} base64 The EML, base64.
 * @return {Blob} The file.
 */
export function emlBlob(base64) {
	const binary = atob(base64)
	const bytes = new Uint8Array(binary.length)
	for (let i = 0; i < binary.length; i++) {
		bytes[i] = binary.charCodeAt(i)
	}
	return new Blob([bytes], { type: 'message/rfc822' })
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

/** The host Office.js is served from (the pane's policy allows this host only). */
const OFFICE_JS_HOST = 'https://appsforoffice.microsoft.com'

/**
 * Load Office.js once.
 *
 * Loaded from the bundle rather than the template so it runs under this
 * script's nonce whether or not the policy uses strict-dynamic.
 *
 * @param {string} src Where Office.js lives.
 * @return {Promise<void>}
 */
function loadOffice(src) {
	if (window.Office) {
		return Promise.resolve()
	}
	// Only Microsoft's hosted Office.js may be loaded, whatever the config says.
	if (!String(src).startsWith(OFFICE_JS_HOST + '/')) {
		return Promise.reject(new Error('Office.js host not allowed'))
	}
	return new Promise((resolve, reject) => {
		const script = document.createElement('script')
		script.src = src
		script.onload = () => resolve()
		script.onerror = () => reject(new Error('Office.js did not load'))
		document.head.appendChild(script)
	})
}

/**
 * The pane's configuration: the JSON block the template renders inside the root.
 *
 * @param {HTMLElement} root The pane element.
 * @return {{sourceId?: string, officeJs?: string, strings?: object}}
 */
function readConfig(root) {
	const block = root.querySelector('script[type="application/json"]')
	try {
		return JSON.parse(block?.textContent || '{}')
	} catch {
		return {}
	}
}

/**
 * The pane: its state and what it renders.
 */
export class Pane {
	/**
	 * @param {HTMLElement} root The pane element from the template.
	 * @param {object} deps The world the pane talks to (overridable in tests).
	 * @param {Function} deps.fetch The fetch function.
	 * @param {object} deps.office The Office global.
	 * @param {string} deps.here The pane's own URL.
	 */
	constructor(root, deps) {
		this.root = root
		this.fetch = deps.fetch
		this.office = deps.office
		this.here = deps.here
		this.config = readConfig(root)
		this.sourceId = this.config.sourceId || ''
		this.strings = this.config.strings || {}
		this.status = root.querySelector('.integriq-outlook-pane__status')
		this.actions = root.querySelector('.integriq-outlook-pane__actions')
	}

	/**
	 * The stored credential, or null.
	 *
	 * @return {{loginName: string, appPassword: string}|null}
	 */
	credential() {
		const stored = this.office.context.roamingSettings.get(CREDENTIAL_KEY)
		if (stored && stored.loginName && stored.appPassword) {
			return stored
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
		const settings = this.office.context.roamingSettings
		if (credential === null) {
			settings.remove(CREDENTIAL_KEY)
		} else {
			settings.set(CREDENTIAL_KEY, {
				loginName: credential.loginName,
				appPassword: credential.appPassword,
			})
		}
		await officeAsync((done) => settings.saveAsync(done))
	}

	/**
	 * Show a line in the status area.
	 *
	 * @param {string} text The text.
	 * @return {void}
	 */
	say(text) {
		this.status.textContent = text
	}

	/**
	 * Replace the action area with buttons.
	 *
	 * @param {Array<{label: string, onClick: Function, href?: string}>} buttons The buttons.
	 * @return {void}
	 */
	offer(buttons) {
		this.actions.replaceChildren(
			...buttons.map((button) => {
				if (button.href) {
					const link = document.createElement('a')
					link.href = button.href
					link.target = '_blank'
					link.rel = 'noopener'
					link.textContent = button.label
					return link
				}
				const element = document.createElement('button')
				element.type = 'button'
				element.textContent = button.label
				element.addEventListener('click', button.onClick)
				return element
			}),
		)
	}

	/**
	 * Render what the user can do now.
	 *
	 * @return {void}
	 */
	render() {
		if (this.sourceId === '') {
			this.say(this.strings.noSource)
			this.offer([])
			return
		}
		if (
			!this.office.context.requirements.isSetSupported(
				'Mailbox',
				EML_REQUIREMENT,
			)
		) {
			this.say(this.strings.notSupported)
			this.offer([])
			return
		}
		if (this.credential() === null) {
			this.say('')
			this.offer([
				{ label: this.strings.signIn, onClick: () => this.signIn() },
			])
			return
		}
		this.offer([
			{ label: this.strings.send, onClick: () => this.send() },
			{ label: this.strings.signOut, onClick: () => this.signOut() },
		])
	}

	/**
	 * Sign in through login flow v2 in an Office dialog.
	 *
	 * @return {Promise<void>}
	 */
	async signIn() {
		this.say(this.strings.signingIn)
		try {
			const start = await this.fetch(routeUrl('/login/v2', this.here), {
				method: 'POST',
			})
			const flow = await start.json()
			const dialog = await officeAsync((done) =>
				this.office.context.ui.displayDialogAsync(
					flow.login,
					{ height: 70, width: 40, promptBeforeOpen: false },
					done,
				),
			)
			const credential = await this.poll(flow.poll)
			dialog.close()
			await this.storeCredential(credential)
			this.say('')
		} catch {
			this.say(this.strings.failed)
		}
		this.render()
	}

	/**
	 * Poll login flow v2 until the user has signed in.
	 *
	 * @param {{token: string, endpoint: string}} poll The poll details.
	 * @return {Promise<{loginName: string, appPassword: string}>}
	 */
	async poll(poll) {
		const until = Date.now() + POLL_LIMIT_MS
		while (Date.now() < until) {
			const response = await this.fetch(poll.endpoint, {
				method: 'POST',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
				body: `token=${encodeURIComponent(poll.token)}`,
			})
			if (response.status === 200) {
				return response.json()
			}
			await new Promise((resolve) => setTimeout(resolve, POLL_INTERVAL_MS))
		}
		throw new Error('sign-in timed out')
	}

	/**
	 * Forget the credential.
	 *
	 * @return {Promise<void>}
	 */
	async signOut() {
		await this.storeCredential(null)
		this.say('')
		this.render()
	}

	/**
	 * The headers every call to Integriq carries.
	 *
	 * @param {object} credential The credential.
	 * @return {object}
	 */
	headers(credential) {
		return {
			Authorization: basicAuth(credential),
			'OCS-APIRequest': 'true',
			Accept: 'application/json',
		}
	}

	/**
	 * Send the open mail to intake.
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
			const options = await this.fetch(
				routeUrl('/apps/integriq/api/mail-intake/import/options', this.here),
				{ headers: this.headers(credential) },
			)
			if (options.status === 401) {
				await this.signOut()
				return
			}
			if (
				options.status === 403
				|| (options.ok && (await options.json()).allowed === false)
			) {
				this.say(this.strings.notAllowed)
				return
			}

			const file = await officeAsync((done) =>
				this.office.context.mailbox.item.getAsFileAsync(done),
			)
			const form = new FormData()
			form.append('file', emlBlob(file), 'message.eml')
			form.append('sourceId', this.sourceId)
			const response = await this.fetch(
				routeUrl('/apps/integriq/api/mail-intake/import', this.here),
				{ method: 'POST', headers: this.headers(credential), body: form },
			)
			if (response.status === 403) {
				this.say(this.strings.notAllowed)
				return
			}
			if (!response.ok) {
				this.say(this.strings.failed)
				return
			}
			this.report(await response.json())
		} catch {
			this.say(this.strings.failed)
		}
	}

	/**
	 * Say what the import did.
	 *
	 * @param {object} body The import response.
	 * @return {void}
	 */
	report(body) {
		const outcome = outcomeOf(body)
		this.say(this.strings[outcome])
		const linked = linkedCaseOf(body)
		const buttons = [
			{ label: this.strings.send, onClick: () => this.send() },
			{ label: this.strings.signOut, onClick: () => this.signOut() },
		]
		if (linked.startsWith('http')) {
			buttons.unshift({ label: this.strings.openCase, href: linked })
		}
		this.offer(buttons)
	}
}

/**
 * Start the pane once Outlook is ready.
 *
 * @return {Promise<void>}
 */
async function start() {
	const root = document.getElementById('integriq-outlook-pane')
	if (!root) {
		return
	}
	const pane = new Pane(root, {
		fetch: window.fetch.bind(window),
		office: null,
		here: window.location.href,
	})
	try {
		await loadOffice(pane.config.officeJs)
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
