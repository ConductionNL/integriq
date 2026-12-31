// @vitest-environment jsdom

/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The Word and Excel task pane (office-document-intake-pane, REQ-ODI-001):
 * it reads the whole document slice by slice, posts it with its title and
 * application, keeps the credential out of the document, and says whether a
 * case was opened or the document waits in the intake inbox. Office and fetch
 * are stand-ins; Word and Excel cannot be driven from a test.
 *
 * @spec openspec/changes/office-document-intake-pane/specs/intake-channels/spec.md#requirement-a-word-or-excel-user-sends-the-open-document-to-intake-from-a-task-pane-req-odi-001
 */

import { afterEach, describe, expect, it, vi } from 'vitest'
import {
	documentOutcomeOf,
	DocumentPane,
	fileNameOf,
	hostOf,
	readDocument,
	titleFromUrl,
} from '../../src/office/pane.js'
import { CREDENTIAL_KEY } from '../../src/outlook/pane.js'

const HERE = 'https://cloud.example.org/index.php/apps/integriq/office/pane'

const STRINGS = {
	signIn: 'Sign in to Nextcloud',
	signingIn: 'Waiting',
	signOut: 'Sign out',
	send: 'Send to intake',
	sending: 'Sending',
	routed: 'Opened a case',
	held: 'In the intake inbox',
	notAllowed: 'Ask an administrator',
	notSupported: 'Not supported',
	failed: 'Failed',
}

/**
 * A pane element as the template renders it.
 *
 * @return {HTMLElement}
 */
function paneElement() {
	const root = document.createElement('main')
	root.innerHTML =
		'<script type="application/json">'
		+ JSON.stringify({ strings: STRINGS })
		+ '</script><input class="integriq-office-pane__title"><p class="integriq-outlook-pane__status"></p><div class="integriq-outlook-pane__actions"></div>'
	return root
}

/**
 * A storage stand-in.
 *
 * @param {object|null} credential The stored credential.
 * @return {Storage}
 */
function fakeStorage(credential = { loginName: 'anna', appPassword: 'secret' }) {
	const store = new Map(
		credential ? [[CREDENTIAL_KEY, JSON.stringify(credential)]] : [],
	)
	return {
		getItem: (key) => store.get(key) ?? null,
		setItem: (key, value) => store.set(key, value),
		removeItem: (key) => store.delete(key),
	}
}

/**
 * An Office stand-in holding a document in slices.
 *
 * @param {object} options What it holds.
 * @param {string} options.host Word or Excel.
 * @param {boolean} options.supported Whether File 1.1 is there.
 * @param {Array<Array<number>>} options.slices The document's slices.
 * @param {string} options.url The document's address.
 * @return {object}
 */
function fakeOffice({
	host = 'Word',
	supported = true,
	slices = [
		[80, 75],
		[3, 4],
	],
	url = 'https://tenant.sharepoint.com/Gedeelde%20documenten/Aanvraag%20dakkapel.docx',
} = {}) {
	const closed = vi.fn((done) => done({ status: 'succeeded' }))
	return {
		closed,
		FileType: { Compressed: 'compressed' },
		context: {
			host,
			requirements: {
				isSetSupported: vi.fn((set) => set === 'File' && supported),
			},
			document: {
				url,
				getFileAsync: (type, options, done) => {
					expect(type).toBe('compressed')
					done({
						status: 'succeeded',
						value: {
							sliceCount: slices.length,
							getSliceAsync: (index, cb) =>
								cb({
									status: 'succeeded',
									value: { data: slices[index] },
								}),
							closeAsync: closed,
						},
					})
				},
			},
		},
	}
}

/**
 * A pane over stand-ins.
 *
 * @param {object} options The stand-ins.
 * @return {{pane: DocumentPane, fetch: Function, root: HTMLElement}}
 */
function makePane({
	office = fakeOffice(),
	storage = fakeStorage(),
	answer = { status: 201, body: { status: 'routed', targetRef: 'case-9' } },
} = {}) {
	const root = paneElement()
	const fetch = vi.fn(async () => ({
		status: answer.status,
		ok: answer.status >= 200 && answer.status < 300,
		json: async () => answer.body,
	}))
	const pane = new DocumentPane(root, { fetch, office, here: HERE, storage })
	return { pane, fetch, root }
}

describe('the helpers', () => {
	it('names the application as the channel does', () => {
		expect(hostOf({ context: { host: 'Word' } })).toBe('word')
		expect(hostOf({ context: { host: 'Excel' } })).toBe('excel')
		expect(hostOf({ context: { host: 'PowerPoint' } })).toBe('')
	})

	it('takes the title from the document address', () => {
		expect(
			titleFromUrl(
				'https://tenant.sharepoint.com/Gedeelde%20documenten/Aanvraag%20dakkapel.docx',
			),
		).toBe('Aanvraag dakkapel')
		expect(titleFromUrl('C:\\Users\\anna\\Begroting 2027.xlsx')).toBe(
			'Begroting 2027',
		)
		expect(titleFromUrl('')).toBe('')
	})

	it('names the file after the title and the application', () => {
		expect(fileNameOf('Aanvraag dakkapel', 'word')).toBe(
			'Aanvraag dakkapel.docx',
		)
		expect(fileNameOf(' ', 'excel')).toBe('document.xlsx')
	})

	// @spec openspec/changes/office-document-intake-pane/specs/intake-channels/spec.md#scenario-a-word-document-becomes-a-case
	it('reads a routed answer as a case and anything else as held', () => {
		expect(documentOutcomeOf({ status: 'routed' })).toBe('routed')
		expect(documentOutcomeOf({ status: 'held' })).toBe('held')
		expect(documentOutcomeOf({})).toBe('held')
	})

	it('reads every slice of the document and closes it', async () => {
		const office = fakeOffice({ slices: [[1, 2], [3], [4, 5]] })
		expect(Array.from(await readDocument(office))).toEqual([1, 2, 3, 4, 5])
		expect(office.closed).toHaveBeenCalled()
	})
})

describe('the pane', () => {
	it('starts the title as the document name and offers send', () => {
		const { pane, root } = makePane()
		pane.render()
		expect(root.querySelector('.integriq-office-pane__title').value).toBe(
			'Aanvraag dakkapel',
		)
		expect(
			[...root.querySelectorAll('button')].map((b) => b.textContent),
		).toEqual(['Send to intake', 'Sign out'])
	})

	it('says it cannot send from a host without the File API', () => {
		const { pane, root } = makePane({ office: fakeOffice({ supported: false }) })
		pane.render()
		expect(
			root.querySelector('.integriq-outlook-pane__status').textContent,
		).toBe('Not supported')
		expect(root.querySelectorAll('button')).toHaveLength(0)
	})

	it('asks for a sign-in without a credential', () => {
		const { pane, root } = makePane({ storage: fakeStorage(null) })
		pane.render()
		expect(
			[...root.querySelectorAll('button')].map((b) => b.textContent),
		).toEqual(['Sign in to Nextcloud'])
	})

	it('keeps saying the sign-in failed after it offers sign-in again', async () => {
		const { pane, root } = makePane({ storage: fakeStorage(null) })
		pane.fetch = vi.fn(async () => {
			throw new Error('offline')
		})
		await pane.signIn()
		expect(
			root.querySelector('.integriq-outlook-pane__status').textContent,
		).toBe(STRINGS.failed)
		expect(
			[...root.querySelectorAll('button')].map((b) => b.textContent),
		).toEqual(['Sign in to Nextcloud'])
	})

	it('posts the whole document with its title and application, signed in', async () => {
		const { pane, fetch, root } = makePane()
		pane.render()
		root.querySelector('.integriq-office-pane__title').value =
			'Aanvraag dakkapel Dorpsstraat 1'
		await pane.send()

		expect(fetch).toHaveBeenCalledTimes(1)
		const [url, init] = fetch.mock.calls[0]
		expect(url).toBe(
			'https://cloud.example.org/index.php/apps/integriq/api/office-intake/document',
		)
		expect(init.method).toBe('POST')
		expect(init.headers.Authorization).toBe(`Basic ${btoa('anna:secret')}`)
		expect(init.body.get('title')).toBe('Aanvraag dakkapel Dorpsstraat 1')
		expect(init.body.get('host')).toBe('word')
		const file = init.body.get('file')
		expect(file.name).toBe('Aanvraag dakkapel Dorpsstraat 1.docx')
		expect(file.size).toBe(4)
		expect(
			root.querySelector('.integriq-outlook-pane__status').textContent,
		).toBe('Opened a case')
	})

	// @spec openspec/changes/office-document-intake-pane/specs/intake-channels/spec.md#scenario-a-document-no-rule-matches-waits-in-the-inbox
	it('says the document waits in the inbox when no rule matched', async () => {
		const { pane, root } = makePane({
			answer: { status: 201, body: { status: 'held' } },
		})
		await pane.send()
		expect(
			root.querySelector('.integriq-outlook-pane__status').textContent,
		).toBe('In the intake inbox')
	})

	// @spec openspec/changes/office-document-intake-pane/specs/intake-channels/spec.md#scenario-someone-without-the-action-is-told-why
	it('says why when the person may not send', async () => {
		const { pane, root } = makePane({ answer: { status: 403, body: {} } })
		await pane.send()
		expect(
			root.querySelector('.integriq-outlook-pane__status').textContent,
		).toBe('Ask an administrator')
	})

	it('forgets a credential the server no longer accepts', async () => {
		const storage = fakeStorage()
		const { pane, root } = makePane({
			storage,
			answer: { status: 401, body: {} },
		})
		await pane.send()
		expect(storage.getItem(CREDENTIAL_KEY)).toBeNull()
		expect(
			[...root.querySelectorAll('button')].map((b) => b.textContent),
		).toEqual(['Sign in to Nextcloud'])
	})

	it('keeps the credential in its own storage, never in the document', async () => {
		const storage = fakeStorage(null)
		const office = fakeOffice()
		const { pane } = makePane({ storage, office })
		await pane.storeCredential({
			loginName: 'anna',
			appPassword: 'secret',
			server: 'x',
		})
		expect(JSON.parse(storage.getItem(CREDENTIAL_KEY))).toEqual({
			loginName: 'anna',
			appPassword: 'secret',
		})
		expect(office.context.document.settings).toBeUndefined()
	})
})

describe('Office.js', () => {
	it('loads from the one host the pane policy allows', async () => {
		const { OFFICE_JS_URL } = await import('../../src/office/pane.js')
		// OutlookAddinManifest::OFFICE_JS_HOST is the only script host the pane's policy allows.
		expect(
			OFFICE_JS_URL.startsWith('https://appsforoffice.microsoft.com/'),
		).toBe(true)
	})
})

describe('the pane, beyond the happy send', () => {
	it('keeps a title the person already typed', () => {
		const { pane, root } = makePane()
		root.querySelector('.integriq-office-pane__title').value = 'Mijn titel'
		pane.render()
		expect(root.querySelector('.integriq-office-pane__title').value).toBe(
			'Mijn titel',
		)
	})

	it('reads an unreadable stored credential as none, and stores a new one as JSON', async () => {
		const storage = fakeStorage(null)
		storage.setItem(CREDENTIAL_KEY, '{broken')
		const { pane } = makePane({ storage })
		expect(pane.credential()).toBeNull()

		await pane.storeCredential({
			loginName: 'anna',
			appPassword: 'secret',
			server: 'x',
		})
		expect(JSON.parse(storage.getItem(CREDENTIAL_KEY))).toEqual({
			loginName: 'anna',
			appPassword: 'secret',
		})
	})

	it('asks for a sign-in instead of sending without a credential', async () => {
		const { pane, fetch, root } = makePane({ storage: fakeStorage(null) })
		await pane.send()
		expect(fetch).not.toHaveBeenCalled()
		expect(
			root.querySelector('.integriq-outlook-pane__actions').textContent,
		).toBe('Sign in to Nextcloud')
	})

	it('says it failed when the server answers an error', async () => {
		const { pane, root } = makePane({ answer: { status: 500, body: {} } })
		await pane.send()
		expect(
			root.querySelector('.integriq-outlook-pane__status').textContent,
		).toBe('Failed')
	})

	it('says it failed when the application cannot hand over the document', async () => {
		const office = fakeOffice()
		office.context.document.getFileAsync = (type, options, done) =>
			done({ status: 'failed' })
		const { pane, fetch, root } = makePane({ office })
		await pane.send()
		expect(fetch).not.toHaveBeenCalled()
		expect(
			root.querySelector('.integriq-outlook-pane__status').textContent,
		).toBe('Failed')
	})
})

describe('the pane bootstrap', () => {
	afterEach(() => {
		document.body.innerHTML = ''
		delete window.Office
		vi.resetModules()
	})

	it('renders once Office is ready', async () => {
		const root = paneElement()
		root.id = 'integriq-office-pane'
		document.body.appendChild(root)
		window.Office = { ...fakeOffice(), onReady: (done) => done() }

		vi.resetModules()
		await import('../../src/office/pane.js')

		await vi.waitFor(() =>
			expect(
				root.querySelector('.integriq-outlook-pane__actions').textContent,
			).not.toBe(''),
		)
		expect(root.querySelector('.integriq-office-pane__title').value).toBe(
			'Aanvraag dakkapel',
		)
	})

	it('says the application is not supported when Office.js does not load', async () => {
		const root = paneElement()
		root.id = 'integriq-office-pane'
		document.body.appendChild(root)

		vi.resetModules()
		const { OFFICE_JS_URL } = await import('../../src/office/pane.js')
		const script = [...document.head.querySelectorAll('script')].find(
			(s) => s.src === OFFICE_JS_URL,
		)
		script.onerror()

		await vi.waitFor(() =>
			expect(
				root.querySelector('.integriq-outlook-pane__status').textContent,
			).toBe('Not supported'),
		)
		script.remove()
	})
})
