// @vitest-environment jsdom

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The Outlook task pane beyond the happy send: signing in through login flow
 * v2 in an Office dialog, polling until the user is in, signing out, the
 * failures a send can meet, the link to the case the mail reached, and the
 * bootstrap that waits for Office. Office and fetch are stand-ins.
 *
 * @spec openspec/changes/messaging-intake-routing-rules/specs/intake-channels/spec.md#requirement-an-outlook-user-sends-the-open-message-to-intake-from-a-task-pane-req-ire-004
 */
import { afterEach, describe, expect, it, vi } from 'vitest'
import { CREDENTIAL_KEY, Pane } from '../../src/outlook/pane.js'

const HERE = 'https://cloud.example.org/index.php/apps/integriq/outlook/pane'

const STRINGS = {
	signIn: 'Sign in to Nextcloud',
	signingIn: 'Waiting',
	signOut: 'Sign out',
	send: 'Send to intake',
	sending: 'Sending',
	linked: 'Filed with the case',
	caseCreated: 'New case',
	unassigned: 'In the intake inbox',
	openCase: 'Open the case',
	noSource: 'No mailbox chosen',
	notAllowed: 'Ask an administrator for mail import',
	notSupported: 'Not supported',
	failed: 'Failed',
}

/**
 * A pane element as the template renders it.
 *
 * @param {string} config The JSON block's text.
 * @return {HTMLElement}
 */
function paneElement(
	config = JSON.stringify({ sourceId: 'mailbox-1', strings: STRINGS }),
) {
	const root = document.createElement('main')
	root.id = 'integriq-outlook-pane'
	root.innerHTML =
		'<script type="application/json">'
		+ config
		+ '</script><p class="integriq-outlook-pane__status"></p><div class="integriq-outlook-pane__actions"></div>'
	return root
}

/**
 * An Office stand-in.
 *
 * @param {object} options What it holds.
 * @param {object|null} options.credential The roaming credential.
 * @param {object} options.file The getAsFileAsync result.
 * @param {object} options.dialogResult The displayDialogAsync result.
 * @return {object}
 */
function fakeOffice({
	credential = null,
	file = { status: 'succeeded', value: btoa('Subject: x\r\n\r\ny') },
	dialogResult = null,
} = {}) {
	const store = new Map(credential ? [[CREDENTIAL_KEY, credential]] : [])
	const dialog = { close: vi.fn() }
	return {
		dialog,
		store,
		context: {
			requirements: { isSetSupported: () => true },
			roamingSettings: {
				get: (key) => store.get(key),
				set: (key, value) => store.set(key, value),
				remove: (key) => store.delete(key),
				saveAsync: (done) => done({ status: 'succeeded' }),
			},
			ui: {
				displayDialogAsync: vi.fn((url, options, done) =>
					done(dialogResult ?? { status: 'succeeded', value: dialog }),
				),
			},
			mailbox: { item: { getAsFileAsync: (done) => done(file) } },
		},
	}
}

/**
 * A response stand-in.
 *
 * @param {number} status The status.
 * @param {object} body The JSON body.
 * @return {object}
 */
function answer(status, body = {}) {
	return { status, ok: status >= 200 && status < 300, json: async () => body }
}

/**
 * The texts of the offered actions.
 *
 * @param {Pane} pane The pane.
 * @return {Array<string>}
 */
function offered(pane) {
	return [...pane.actions.children].map((el) => el.textContent)
}

const ANNA = { loginName: 'anna', appPassword: 'secret' }

afterEach(() => {
	vi.useRealTimers()
})

describe('outlook pane sign-in', () => {
	it('opens the login flow in an Office dialog, polls until the user is in, and keeps the app password', async () => {
		vi.useFakeTimers()
		const office = fakeOffice()
		let polls = 0
		const fetch = vi.fn(async (url) => {
			if (url.endsWith('/login/v2')) {
				return answer(200, {
					login: 'https://cloud.example.org/login/v2/flow/abc',
					poll: {
						token: 't o',
						endpoint: 'https://cloud.example.org/login/v2/poll',
					},
				})
			}
			polls++
			return polls < 2 ? answer(404) : answer(200, { ...ANNA, server: 'x' })
		})
		const pane = new Pane(paneElement(), { fetch, office, here: HERE })
		pane.render()
		expect(offered(pane)).toEqual(['Sign in to Nextcloud'])

		const signingIn = pane.signIn()
		expect(pane.status.textContent).toBe('Waiting')
		await vi.advanceTimersByTimeAsync(2000)
		await signingIn

		expect(fetch).toHaveBeenCalledWith(
			'https://cloud.example.org/index.php/login/v2',
			{ method: 'POST' },
		)
		expect(office.context.ui.displayDialogAsync).toHaveBeenCalledWith(
			'https://cloud.example.org/login/v2/flow/abc',
			{ height: 70, width: 40, promptBeforeOpen: false },
			expect.any(Function),
		)
		expect(fetch).toHaveBeenLastCalledWith(
			'https://cloud.example.org/login/v2/poll',
			{
				method: 'POST',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
				body: 'token=t%20o',
			},
		)
		expect(polls).toBe(2)
		expect(office.dialog.close).toHaveBeenCalledTimes(1)
		expect(office.store.get(CREDENTIAL_KEY)).toEqual(ANNA)
		expect(pane.status.textContent).toBe('')
		expect(offered(pane)).toEqual(['Send to intake', 'Sign out'])
	})

	it('keeps no credential when Office cannot open the dialog, and offers sign-in again', async () => {
		const office = fakeOffice({
			dialogResult: { status: 'failed', error: new Error('blocked') },
		})
		const fetch = vi.fn(async () =>
			answer(200, { login: 'l', poll: { token: 't', endpoint: 'p' } }),
		)
		const pane = new Pane(paneElement(), { fetch, office, here: HERE })

		await pane.signIn()

		// signIn() says Failed, then render() clears the line for a signed-out
		// user, so the failure is not visible (reported to the coordinator).
		expect(pane.status.textContent).toBe('')
		expect(office.store.has(CREDENTIAL_KEY)).toBe(false)
		expect(offered(pane)).toEqual(['Sign in to Nextcloud'])
	})

	it('gives up polling after twenty minutes', async () => {
		vi.useFakeTimers()
		const pane = new Pane(paneElement(), {
			fetch: vi.fn(async () => answer(404)),
			office: fakeOffice(),
			here: HERE,
		})
		const polling = pane.poll({ token: 't', endpoint: 'p' })
		const outcome = expect(polling).rejects.toThrow('sign-in timed out')
		await vi.advanceTimersByTimeAsync(20 * 60 * 1000 + 2000)
		await outcome
	})

	it('signs out from the offered button and forgets the app password', async () => {
		const office = fakeOffice({ credential: ANNA })
		const pane = new Pane(paneElement(), { fetch: vi.fn(), office, here: HERE })
		pane.render()

		pane.actions.children[1].click()
		await vi.waitFor(() =>
			expect(offered(pane)).toEqual(['Sign in to Nextcloud']),
		)
		expect(office.store.has(CREDENTIAL_KEY)).toBe(false)
	})

	it('ignores a half-stored credential', () => {
		const pane = new Pane(paneElement(), {
			fetch: vi.fn(),
			office: fakeOffice({ credential: { loginName: 'anna' } }),
			here: HERE,
		})
		expect(pane.credential()).toBeNull()
	})

	it('reads an unreadable configuration block as no configuration', () => {
		const pane = new Pane(paneElement('{not json'), {
			fetch: vi.fn(),
			office: fakeOffice(),
			here: HERE,
		})
		expect(pane.sourceId).toBe('')
		expect(pane.strings).toEqual({})
	})
})

describe('outlook pane send failures', () => {
	it('asks to sign in again when there is no credential', async () => {
		const fetch = vi.fn()
		const pane = new Pane(paneElement(), {
			fetch,
			office: fakeOffice(),
			here: HERE,
		})

		await pane.send()

		expect(fetch).not.toHaveBeenCalled()
		expect(offered(pane)).toEqual(['Sign in to Nextcloud'])
	})

	it('says it failed when the import answers an error', async () => {
		const fetch = vi.fn(async (url) =>
			url.endsWith('/import/options')
				? answer(200, { allowed: true })
				: answer(500),
		)
		const pane = new Pane(paneElement(), {
			fetch,
			office: fakeOffice({ credential: ANNA }),
			here: HERE,
		})

		await pane.send()

		expect(pane.status.textContent).toBe('Failed')
	})

	it('says it failed when Outlook cannot hand over the mail, and posts nothing', async () => {
		const fetch = vi.fn(async () => answer(200, { allowed: true }))
		const office = fakeOffice({ credential: ANNA, file: { status: 'failed' } })
		const pane = new Pane(paneElement(), { fetch, office, here: HERE })

		await pane.send()

		expect(pane.status.textContent).toBe('Failed')
		expect(fetch).toHaveBeenCalledTimes(1)
	})

	it('goes on to the import when the options call is neither refused nor ok', async () => {
		const fetch = vi.fn(async (url) =>
			url.endsWith('/import/options')
				? answer(404)
				: answer(201, { message: { status: 'unassigned' } }),
		)
		const pane = new Pane(paneElement(), {
			fetch,
			office: fakeOffice({ credential: ANNA }),
			here: HERE,
		})

		await pane.send()

		expect(fetch).toHaveBeenCalledTimes(2)
		expect(pane.status.textContent).toBe('In the intake inbox')
	})

	it('links to the case the mail reached when the import names its URL', () => {
		const pane = new Pane(paneElement(), {
			fetch: vi.fn(),
			office: fakeOffice({ credential: ANNA }),
			here: HERE,
		})

		pane.report({
			message: {
				status: 'linked',
				linkedObject: 'https://cloud.example.org/apps/dossiq/cases/1',
			},
		})

		const link = pane.actions.querySelector('a')
		expect(link.href).toBe('https://cloud.example.org/apps/dossiq/cases/1')
		expect(link.target).toBe('_blank')
		expect(link.rel).toBe('noopener')
		expect(offered(pane)).toEqual([
			'Open the case',
			'Send to intake',
			'Sign out',
		])
	})
})

describe('outlook pane bootstrap', () => {
	afterEach(() => {
		document.body.innerHTML = ''
		delete window.Office
		vi.resetModules()
	})

	it('renders once Office is ready', async () => {
		document.body.appendChild(paneElement())
		const office = fakeOffice()
		window.Office = { ...office, onReady: (done) => done() }

		vi.resetModules()
		await import('../../src/outlook/pane.js')

		await vi.waitFor(() =>
			expect(
				document.querySelector('.integriq-outlook-pane__actions')
					.textContent,
			).toBe('Sign in to Nextcloud'),
		)
	})

	it('says Outlook is not supported when Office.js does not load', async () => {
		document.body.appendChild(paneElement())

		vi.resetModules()
		await import('../../src/outlook/pane.js')
		const script = document.head.querySelector('script[src*="appsforoffice"]')
		expect(script.src).toBe(
			'https://appsforoffice.microsoft.com/lib/1/hosted/office.js',
		)
		script.onerror()

		await vi.waitFor(() =>
			expect(
				document.querySelector('.integriq-outlook-pane__status').textContent,
			).toBe('Not supported'),
		)
		script.remove()
	})
})
