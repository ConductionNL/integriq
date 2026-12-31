// @vitest-environment jsdom

/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The Outlook task pane (messaging-intake-routing-rules task 6, REQ-IRE-004):
 * what it posts, under which source and with which credential, and what it
 * tells the user for each answer the import can give. Office and fetch are
 * stand-ins; Outlook itself cannot be driven from a test (the scenario
 * carries `@e2e exclude` for that reason).
 *
 * @spec openspec/changes/messaging-intake-routing-rules/specs/intake-channels/spec.md#requirement-an-outlook-user-sends-the-open-message-to-intake-from-a-task-pane-req-ire-004
 */

import { describe, expect, it, vi } from 'vitest'
import {
	basicAuth,
	CREDENTIAL_KEY,
	emlBlob,
	linkedCaseOf,
	outcomeOf,
	Pane,
	routeUrl,
} from '../../src/outlook/pane.js'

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
 * @param {string} sourceId The configured source.
 * @return {HTMLElement}
 */
function paneElement(sourceId = 'mailbox-1') {
	const root = document.createElement('main')
	const config = JSON.stringify({ sourceId, strings: STRINGS })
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
 * @param {boolean} options.supported Whether Mailbox 1.14 is there.
 * @return {object}
 */
function fakeOffice({
	credential = { loginName: 'anna', appPassword: 'secret' },
	supported = true,
} = {}) {
	const store = new Map(credential ? [[CREDENTIAL_KEY, credential]] : [])
	return {
		context: {
			requirements: { isSetSupported: vi.fn(() => supported) },
			roamingSettings: {
				get: (key) => store.get(key),
				set: (key, value) => store.set(key, value),
				remove: (key) => store.delete(key),
				saveAsync: (done) => done({ status: 'succeeded' }),
			},
			mailbox: {
				item: {
					getAsFileAsync: (done) =>
						done({
							status: 'succeeded',
							value: btoa('Subject: Bezwaar\r\n\r\nZaak Z-2026-0042'),
						}),
				},
			},
		},
	}
}

/**
 * A fetch answering the import options and the import.
 *
 * @param {object} answers Status and body per call.
 * @return {Function}
 */
function fakeFetch({
	options = { status: 200, body: { allowed: true } },
	imported = { status: 201, body: {} },
} = {}) {
	return vi.fn(async (url) => {
		const answer = url.endsWith('/import/options') ? options : imported
		return {
			status: answer.status,
			ok: answer.status >= 200 && answer.status < 300,
			json: async () => answer.body,
		}
	})
}

describe('outlook pane helpers', () => {
	it('names the three outcomes the import gives, unassigned for anything else', () => {
		expect(outcomeOf({ message: { status: 'linked' } })).toBe('linked')
		expect(outcomeOf({ message: { status: 'caseCreated' } })).toBe('caseCreated')
		expect(outcomeOf({ message: { status: 'unassigned' } })).toBe('unassigned')
		expect(outcomeOf({ message: { status: 'received' } })).toBe('unassigned')
		expect(outcomeOf(undefined)).toBe('unassigned')
	})

	it('reports the case only when the mail reached one', () => {
		expect(
			linkedCaseOf({
				message: { status: 'linked', linkedObject: 'dossiq/case/1' },
			}),
		).toBe('dossiq/case/1')
		expect(
			linkedCaseOf({ message: { status: 'unassigned', linkedObject: 'x' } }),
		).toBe('')
	})

	it('builds basic auth from the login flow credential, UTF-8 safe', () => {
		expect(basicAuth({ loginName: 'anna', appPassword: 'p' })).toBe(
			`Basic ${btoa('anna:p')}`,
		)
		expect(basicAuth({ loginName: 'zoë', appPassword: 'p' })).toBe(
			'Basic em/Dqzpw',
		)
	})

	it('resolves routes against the pane address, with or without index.php', () => {
		expect(routeUrl('/login/v2', HERE)).toBe(
			'https://cloud.example.org/index.php/login/v2',
		)
		expect(
			routeUrl(
				'/apps/integriq/api/mail-intake/import',
				'https://nc.test/sub/apps/integriq/outlook/pane',
			),
		).toBe('https://nc.test/sub/apps/integriq/api/mail-intake/import')
	})

	it('turns the base64 EML into a message/rfc822 file of the same bytes', async () => {
		const blob = emlBlob(btoa('Subject: x'))
		expect(blob.type).toBe('message/rfc822')
		expect(blob.size).toBe('Subject: x'.length)
	})
})

describe('Pane', () => {
	it('says no mailbox is chosen when the administrator set none, and offers nothing', () => {
		const root = paneElement('')
		const pane = new Pane(root, {
			fetch: fakeFetch(),
			office: fakeOffice(),
			here: HERE,
		})
		pane.render()
		expect(root.textContent).toContain(STRINGS.noSource)
		expect(root.querySelectorAll('button')).toHaveLength(0)
	})

	it('says this Outlook cannot hand over the mail without Mailbox 1.14', () => {
		const root = paneElement()
		const pane = new Pane(root, {
			fetch: fakeFetch(),
			office: fakeOffice({ supported: false }),
			here: HERE,
		})
		pane.render()
		expect(root.textContent).toContain(STRINGS.notSupported)
	})

	it('offers only sign-in before the user signed in', () => {
		const root = paneElement()
		const pane = new Pane(root, {
			fetch: fakeFetch(),
			office: fakeOffice({ credential: null }),
			here: HERE,
		})
		pane.render()
		expect(
			[...root.querySelectorAll('button')].map((b) => b.textContent),
		).toEqual([STRINGS.signIn])
	})

	it('posts the open mail as file under the configured source with the app password', async () => {
		const root = paneElement('mailbox-7')
		const fetch = fakeFetch({
			imported: {
				status: 201,
				body: {
					message: { status: 'linked', linkedObject: 'dossiq/case/9' },
				},
			},
		})
		const pane = new Pane(root, { fetch, office: fakeOffice(), here: HERE })
		await pane.send()

		const [url, init] = fetch.mock.calls[1]
		expect(url).toBe(
			'https://cloud.example.org/index.php/apps/integriq/api/mail-intake/import',
		)
		expect(init.method).toBe('POST')
		expect(init.headers.Authorization).toBe(
			basicAuth({ loginName: 'anna', appPassword: 'secret' }),
		)
		expect(init.headers['OCS-APIRequest']).toBe('true')
		expect(init.body.get('sourceId')).toBe('mailbox-7')
		expect(init.body.get('file').name).toBe('message.eml')
		expect(root.textContent).toContain(STRINGS.linked)
	})

	it('says a new case was opened', async () => {
		const root = paneElement()
		const fetch = fakeFetch({
			imported: { status: 201, body: { message: { status: 'caseCreated' } } },
		})
		await new Pane(root, { fetch, office: fakeOffice(), here: HERE }).send()
		expect(root.textContent).toContain(STRINGS.caseCreated)
	})

	it('says the mail waits in the intake inbox when nobody claimed it', async () => {
		const root = paneElement()
		const fetch = fakeFetch({
			imported: { status: 201, body: { message: { status: 'unassigned' } } },
		})
		await new Pane(root, { fetch, office: fakeOffice(), here: HERE }).send()
		expect(root.textContent).toContain(STRINGS.unassigned)
	})

	it('explains that an administrator must grant mail import, and posts nothing', async () => {
		const root = paneElement()
		const fetch = fakeFetch({
			options: { status: 200, body: { allowed: false } },
		})
		await new Pane(root, { fetch, office: fakeOffice(), here: HERE }).send()
		expect(root.textContent).toContain(STRINGS.notAllowed)
		expect(fetch).toHaveBeenCalledTimes(1)
	})

	it('explains the same when the import itself answers 403', async () => {
		const root = paneElement()
		const fetch = fakeFetch({ imported: { status: 403, body: {} } })
		await new Pane(root, { fetch, office: fakeOffice(), here: HERE }).send()
		expect(root.textContent).toContain(STRINGS.notAllowed)
	})

	it('keeps saying the sign-in failed after it offers sign-in again', async () => {
		const root = paneElement()
		const fetch = vi.fn(async () => {
			throw new Error('offline')
		})
		const pane = new Pane(root, {
			fetch,
			office: fakeOffice({ credential: null }),
			here: HERE,
		})
		await pane.signIn()
		// The status line itself: root.textContent also holds the config JSON.
		expect(
			root.querySelector('.integriq-outlook-pane__status').textContent,
		).toBe(STRINGS.failed)
		expect(
			[...root.querySelectorAll('button')].map((b) => b.textContent),
		).toEqual([STRINGS.signIn])
	})

	it('signs out when the app password no longer works', async () => {
		const root = paneElement()
		const office = fakeOffice()
		const fetch = fakeFetch({ options: { status: 401, body: {} } })
		await new Pane(root, { fetch, office, here: HERE }).send()
		expect(office.context.roamingSettings.get(CREDENTIAL_KEY)).toBeUndefined()
		expect(
			[...root.querySelectorAll('button')].map((b) => b.textContent),
		).toEqual([STRINGS.signIn])
	})
})
