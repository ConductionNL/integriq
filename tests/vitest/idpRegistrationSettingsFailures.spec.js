// @vitest-environment jsdom

/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The Authenticatie section when a call fails, and the paths the main spec
 * (idpRegistrationSettings.spec.js) does not walk: editing a stored
 * registration (GET, then PUT on save), the server's own save message in the
 * modal, the failure toast of every row action, closing the modal and the
 * delete dialog without a call, and copying a metadata URL. The last block
 * fills the registration modal in by hand (selects, text fields, level and
 * attribute lines, switches) and checks the draft and the POSTed payload.
 *
 * @spec openspec/changes/archive/2026-11-30-portal-idp-broker-config/specs/idp-broker-configuration/spec.md#requirement-beheer-authenticatie-configures-the-registrations-req-idpc-008
 */

import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import IdpRegistrationDeleteDialog from '@/dialogs/IdpRegistrationDeleteDialog.vue'
import IdpRegistrationModal from '@/modals/IdpRegistrationModal.vue'
import IdpRegistrationSettings from '@/views/admin/IdpRegistrationSettings.vue'

const { showSuccess, showError } = vi.hoisted(() => ({
	showSuccess: vi.fn(),
	showError: vi.fn(),
}))
const { get, post, put, del } = vi.hoisted(() => ({
	get: vi.fn(),
	post: vi.fn(),
	put: vi.fn(),
	del: vi.fn(),
}))
vi.mock('@nextcloud/axios', () => ({ default: { get, post, put, delete: del } }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (url) => url }))
vi.mock('@nextcloud/dialogs', () => ({ showSuccess, showError }))

vi.mock('@conduction/nextcloud-vue', async () => ({
	CnDialog: (await import('@nextcloud/vue')).NcDialog,
}))
vi.mock('@nextcloud/vue', async () => {
	const { defineComponent, h } = await import('vue')
	const stub = (name, props = []) =>
		defineComponent({
			name,
			props,
			emits: ['click', 'update:modelValue', 'update:open', 'close'],
			render() {
				const slots = Object.values(this.$slots).flatMap(
					(slot) => slot?.() || [],
				)
				return h(
					'div',
					{ class: name, onClick: () => this.$emit('click') },
					slots,
				)
			},
		})
	const field = defineComponent({
		name: 'NcTextField',
		props: ['modelValue', 'label', 'helperText'],
		emits: ['update:modelValue'],
		render() {
			return h('input', {
				class: 'NcTextField',
				value: this.modelValue,
				onInput: (event) =>
					this.$emit('update:modelValue', event.target.value),
			})
		},
	})
	return {
		NcButton: stub('NcButton', [
			'variant',
			'disabled',
			'href',
			'target',
			'type',
		]),
		NcCheckboxRadioSwitch: stub('NcCheckboxRadioSwitch', ['modelValue', 'type']),
		NcDialog: stub('NcDialog', ['open', 'name', 'size']),
		NcEmptyContent: stub('NcEmptyContent', ['name', 'description']),
		NcModal: stub('NcModal', ['labelId', 'size']),
		NcNoteCard: stub('NcNoteCard', ['type']),
		NcSelect: stub('NcSelect', [
			'modelValue',
			'options',
			'inputLabel',
			'clearable',
			'loading',
		]),
		NcTextField: field,
	}
})

const OVERVIEW_URL = '/apps/integriq/api/idp/registrations'
const OBJECTS_URL = '/apps/openregister/api/objects/integriq/idpRegistration'
const ORG = '4a7c1f0e-0000-4000-8000-000000000001'
const ROW = {
	id: 'reg-1',
	label: '',
	organisation: ORG,
	provider: 'digid',
	kind: 'saml-sp',
	enabled: true,
	status: 'secret-missing',
	reasons: ['salt'],
	metadataUrl: 'https://cloud.example/apps/integriq/api/idp/metadata/x/digid',
}

function answer({
	registrations = [ROW],
	brokerEnabled = true,
	keepiqAvailable = true,
} = {}) {
	get.mockImplementation((url) => {
		if (url === OVERVIEW_URL) {
			return Promise.resolve({
				data: { brokerEnabled, keepiqAvailable, registrations },
			})
		}
		if (url === '/apps/openregister/api/organisations') {
			return Promise.resolve({
				data: { results: [{ uuid: ORG, name: 'Gemeente X' }] },
			})
		}
		if (url === '/apps/openregister/api/credentials') {
			return Promise.resolve({
				data: {
					results: [
						{
							id: 7,
							name: 'sp-signing',
							provider: 'keepiq',
							allowedApps: ['integriq'],
						},
						{
							id: 8,
							name: 'hmac-salt',
							provider: 'keepiq',
							allowedApps: [],
						},
						{
							id: 9,
							name: 'other-app',
							provider: 'keepiq',
							allowedApps: ['pipelinq'],
						},
					],
				},
			})
		}
		return Promise.reject(new Error('unexpected ' + url))
	})
}

const STORED = {
	id: 'reg-1',
	organisation: ORG,
	provider: 'digid',
	kind: 'saml-sp',
	enabled: true,
	idpMetadataUrl: 'https://idp.example/metadata',
	credentials: { signing: '7', salt: '8' },
}

/**
 * Answer the overview as answer() does, plus the stored object of reg-1.
 *
 * @param {Function|null} object What the object read returns.
 */
function answerWithObject(object = () => Promise.resolve({ data: STORED })) {
	answer()
	const inner = get.getMockImplementation()
	get.mockImplementation((url) =>
		url === `${OBJECTS_URL}/reg-1` ? object() : inner(url),
	)
}

/**
 * Mount the section and wait for its first load.
 *
 * @return {Promise<object>} The wrapper.
 */
async function mounted() {
	const wrapper = mount(IdpRegistrationSettings)
	await flushPromises()
	return wrapper
}

/**
 * Click a row button and let its calls settle.
 *
 * @param {object} wrapper The wrapper.
 * @param {string} testid The button's data-testid.
 */
async function click(wrapper, testid) {
	await wrapper.find(`[data-testid="${testid}"]`).trigger('click')
	await flushPromises()
}

describe('the Authenticatie section, failures and edits', () => {
	beforeEach(() => {
		for (const mock of [get, post, put, del, showSuccess, showError]) {
			mock.mockReset()
		}
		answer()
	})

	afterEach(() => {
		vi.unstubAllGlobals()
	})

	it('says the registrations could not be loaded instead of an empty table', async () => {
		get.mockImplementation((url) =>
			url === OVERVIEW_URL
				? Promise.reject(new Error('down'))
				: Promise.resolve({ data: { results: [] } }),
		)
		const wrapper = await mounted()

		expect(wrapper.find('[role="alert"]').text()).toBe(
			'Failed to load the registrations.',
		)
		expect(
			wrapper.find('[data-testid="idp-registrations-empty"]').exists(),
		).toBe(false)
		expect(
			wrapper.find('[data-testid="idp-registration-row-reg-1"]').exists(),
		).toBe(false)
	})

	it('leaves the pickers empty when organisations and credentials fail, and still lists', async () => {
		get.mockImplementation((url) =>
			url === OVERVIEW_URL
				? Promise.resolve({
						data: {
							brokerEnabled: true,
							keepiqAvailable: true,
							registrations: [ROW],
						},
					})
				: Promise.reject(new Error('down')),
		)
		const wrapper = await mounted()

		expect(
			wrapper.find('[data-testid="idp-registration-row-reg-1"]').exists(),
		).toBe(true)
		const modal = wrapper.findComponent(IdpRegistrationModal)
		expect(modal.props('organisations')).toEqual([])
		expect(modal.props('credentials')).toEqual([])
		expect(modal.props('credentialsLoading')).toBe(false)
	})

	it('opens Edit on the stored object and saves it with a PUT, then reloads', async () => {
		answerWithObject()
		put.mockResolvedValue({ data: {} })
		const wrapper = await mounted()

		await click(wrapper, 'idp-registration-edit')
		const modal = wrapper.findComponent(IdpRegistrationModal)
		expect(modal.props('open')).toBe(true)
		expect(modal.props('initial')).toMatchObject({
			id: 'reg-1',
			idpMetadataUrl: 'https://idp.example/metadata',
		})
		const overviewReads = get.mock.calls.filter(
			([url]) => url === OVERVIEW_URL,
		).length

		await modal.find('form').trigger('submit')
		await flushPromises()

		expect(post).not.toHaveBeenCalled()
		expect(put).toHaveBeenCalledWith(
			`${OBJECTS_URL}/reg-1`,
			expect.objectContaining({
				idpMetadataUrl: 'https://idp.example/metadata',
				credentials: { signing: '7', salt: '8' },
			}),
		)
		expect(showSuccess).toHaveBeenCalledWith('Registration saved.')
		expect(modal.props('open')).toBe(false)
		expect(get.mock.calls.filter(([url]) => url === OVERVIEW_URL).length).toBe(
			overviewReads + 1,
		)
	})

	it('toasts when the stored registration cannot be read for Edit, and frees the row', async () => {
		answerWithObject(() => Promise.reject(new Error('gone')))
		const wrapper = await mounted()

		await click(wrapper, 'idp-registration-edit')

		expect(showError).toHaveBeenCalledWith('Failed to load the registration.')
		expect(wrapper.findComponent(IdpRegistrationModal).props('open')).toBe(false)
		expect(wrapper.vm.busy).toBe(null)
	})

	it.each([
		[
			'message',
			{ message: 'Organisation already has DigiD' },
			'Organisation already has DigiD',
		],
		['error', { error: 'Not allowed' }, 'Not allowed'],
		['nothing', undefined, 'Failed to save the registration.'],
	])(
		'keeps the modal open with the server %s when saving fails',
		async (_, data, shown) => {
			answerWithObject()
			put.mockRejectedValue(data ? { response: { data } } : new Error('x'))
			const wrapper = await mounted()

			await click(wrapper, 'idp-registration-edit')
			const modal = wrapper.findComponent(IdpRegistrationModal)
			await modal.find('form').trigger('submit')
			await flushPromises()

			expect(modal.props('open')).toBe(true)
			expect(modal.props('error')).toBe(shown)
			expect(modal.props('saving')).toBe(false)
			expect(showSuccess).not.toHaveBeenCalled()
		},
	)

	it('clears an earlier save error when the modal opens again', async () => {
		answerWithObject()
		put.mockRejectedValue({ response: { data: { message: 'Nope' } } })
		const wrapper = await mounted()
		await click(wrapper, 'idp-registration-edit')
		const modal = wrapper.findComponent(IdpRegistrationModal)
		await modal.find('form').trigger('submit')
		await flushPromises()
		expect(modal.props('error')).toBe('Nope')

		modal.vm.$emit('close')
		await flushPromises()
		expect(modal.props('open')).toBe(false)

		await click(wrapper, 'idp-registration-edit')
		expect(modal.props('open')).toBe(true)
		expect(modal.props('error')).toBe('')
	})

	it.each([
		['toggle', 'idp-registration-toggle', 'Failed to change the registration.'],
		['test', 'idp-registration-test', 'Failed to test the registration.'],
	])('toasts when %s fails and frees the row', async (_, testid, message) => {
		answerWithObject()
		put.mockRejectedValue(new Error('x'))
		post.mockRejectedValue(new Error('x'))
		const wrapper = await mounted()

		await click(wrapper, testid)

		expect(showError).toHaveBeenCalledWith(message)
		expect(wrapper.vm.busy).toBe(null)
		expect(
			wrapper.find('[data-testid="idp-registration-checks"]').exists(),
		).toBe(false)
	})

	it('shows no checks when Test answers without a list', async () => {
		post.mockResolvedValue({ data: { id: 'reg-1' } })
		const wrapper = await mounted()

		await click(wrapper, 'idp-registration-test')

		expect(wrapper.vm.results).toEqual({ 'reg-1': [] })
		expect(showError).not.toHaveBeenCalled()
	})

	it('keeps the dialog open and toasts when the delete fails', async () => {
		del.mockRejectedValue(new Error('x'))
		const wrapper = await mounted()

		await click(wrapper, 'idp-registration-delete')
		await click(wrapper, 'idp-registration-delete-confirm')

		expect(del).toHaveBeenCalledWith(`${OBJECTS_URL}/reg-1`)
		expect(showError).toHaveBeenCalledWith('Failed to delete the registration.')
		expect(showSuccess).not.toHaveBeenCalled()
		expect(
			wrapper.findComponent(IdpRegistrationDeleteDialog).props('open'),
		).toBe(true)
		expect(wrapper.vm.busy).toBe(null)
	})

	it('closes the delete dialog without deleting', async () => {
		const wrapper = await mounted()
		await click(wrapper, 'idp-registration-delete')
		const dialog = wrapper.findComponent(IdpRegistrationDeleteDialog)
		expect(dialog.props('open')).toBe(true)

		dialog.vm.$emit('close')
		await flushPromises()

		expect(dialog.props('open')).toBe(false)
		expect(del).not.toHaveBeenCalled()
	})

	it('copies the metadata URL and says so', async () => {
		const writeText = vi.fn().mockResolvedValue(undefined)
		vi.stubGlobal('navigator', { clipboard: { writeText } })
		const wrapper = await mounted()

		await click(wrapper, 'idp-registration-copy')

		expect(writeText).toHaveBeenCalledWith(ROW.metadataUrl)
		expect(showSuccess).toHaveBeenCalledWith('Metadata URL copied.')
		expect(showError).not.toHaveBeenCalled()
	})

	it('says copying failed when the clipboard refuses', async () => {
		const writeText = vi.fn().mockRejectedValue(new Error('denied'))
		vi.stubGlobal('navigator', { clipboard: { writeText } })
		const wrapper = await mounted()

		await click(wrapper, 'idp-registration-copy')

		expect(showError).toHaveBeenCalledWith('Copying failed.')
		expect(showSuccess).not.toHaveBeenCalled()
	})
})

describe('the registration modal, filled in by hand', () => {
	beforeEach(() => {
		for (const mock of [get, post, put, del, showSuccess, showError]) {
			mock.mockReset()
		}
		answer({ registrations: [] })
		post.mockResolvedValue({ data: {} })
	})

	/**
	 * Open the modal on a new registration.
	 *
	 * @return {Promise<{wrapper: object, modal: object}>} The section and the modal.
	 */
	async function opened() {
		const wrapper = await mounted()
		await click(wrapper, 'idp-registrations-add-empty')
		return { wrapper, modal: wrapper.findComponent(IdpRegistrationModal) }
	}

	/**
	 * Emit a value from the stub with this data-testid.
	 *
	 * @param {object} modal The modal.
	 * @param {string} name The stub's component name.
	 * @param {string} testid The data-testid.
	 * @param {unknown} value The emitted value.
	 */
	async function pick(modal, name, testid, value) {
		modal
			.findAllComponents({ name })
			.find((c) => c.attributes('data-testid') === testid)
			.vm.$emit('update:modelValue', value)
		await flushPromises()
	}

	/**
	 * Type into the text field with this data-testid.
	 *
	 * @param {object} modal The modal.
	 * @param {string} testid The data-testid.
	 * @param {string} value The text.
	 */
	async function type(modal, testid, value) {
		await modal.find(`[data-testid="${testid}"]`).setValue(value)
	}

	it('posts a SAML registration exactly as typed and picked in the form', async () => {
		const { modal } = await opened()

		await pick(modal, 'NcSelect', 'idp-registration-organisation', { id: ORG })
		await type(modal, 'idp-registration-label', 'Balie')
		await type(modal, 'idp-registration-metadata-url', 'https://idp.example/md')
		await type(modal, 'idp-registration-entity-id', 'urn:sp:x')
		await type(modal, 'idp-registration-subject-bsn', 'urn:bsn')
		await pick(modal, 'NcSelect', 'idp-registration-pseudonymisation', {
			id: 'hmac',
		})
		await pick(modal, 'NcSelect', 'idp-registration-credential-signing', {
			id: '7',
		})
		await pick(modal, 'NcSelect', 'idp-registration-credential-salt', {
			id: '8',
		})
		await click(modal, 'idp-registration-add-level')
		const level = modal.findAll('.idp-registration__line input')
		await level[0].setValue('urn:loa:3')
		await level[1].setValue('substantial')
		await pick(modal, 'NcCheckboxRadioSwitch', 'idp-registration-enabled', true)
		await modal.find('form').trigger('submit')
		await flushPromises()

		expect(post).toHaveBeenCalledWith(OBJECTS_URL, {
			organisation: ORG,
			provider: 'digid',
			kind: 'saml-sp',
			enabled: true,
			pseudonymisation: 'hmac',
			label: 'Balie',
			idpMetadataUrl: 'https://idp.example/md',
			spEntityId: 'urn:sp:x',
			subjectMapping: { bsn: 'urn:bsn' },
			assuranceMapping: { 'urn:loa:3': 'substantial' },
			credentials: { signing: '7', salt: '8' },
		})
	})

	it('removes a level line and clears a picked credential', async () => {
		const { modal } = await opened()
		await click(modal, 'idp-registration-add-level')
		await click(modal, 'idp-registration-add-level')
		expect(modal.vm.draft.assuranceMapping).toHaveLength(2)

		const remove = modal
			.findAll('.idp-registration__line .NcButton')
			.filter((b) => b.text() === 'Remove')
		await remove[0].trigger('click')
		expect(modal.vm.draft.assuranceMapping).toHaveLength(1)

		await pick(modal, 'NcSelect', 'idp-registration-credential-signing', {
			id: '7',
		})
		await pick(modal, 'NcSelect', 'idp-registration-credential-signing', null)
		expect(modal.vm.draft.credentials.signing).toBe('')
	})

	it('keeps the OIDC fields typed after switching the kind', async () => {
		const { modal } = await opened()

		await pick(modal, 'NcSelect', 'idp-registration-kind', { id: 'oidc-rp' })
		await type(modal, 'idp-registration-issuer', 'https://op.example')
		await type(modal, 'idp-registration-client-id', 'client-1')
		await pick(modal, 'NcSelect', 'idp-registration-client-auth', {
			id: 'client_secret_basic',
		})

		expect(modal.vm.draft).toMatchObject({
			kind: 'oidc-rp',
			issuer: 'https://op.example',
			clientId: 'client-1',
			clientAuth: 'client_secret_basic',
		})
	})

	it('edits and removes a Yivi attribute line', async () => {
		const { modal } = await opened()
		await pick(modal, 'NcSelect', 'idp-registration-provider', { id: 'yivi' })
		const before = modal.vm.draft.attributes.length
		await click(modal, 'idp-registration-add-attribute')
		const index = before
		const line = modal.find(
			`[data-testid="idp-registration-attribute-${index}"]`,
		)
		const inputs = line.findAll('input')
		await inputs[0].setValue('pbdf.gemeente.bsn.bsn')
		await inputs[1].setValue('bsn')
		await inputs[2].setValue('BSN')
		line.findComponent({ name: 'NcCheckboxRadioSwitch' }).vm.$emit(
			'update:modelValue',
			true,
		)
		await flushPromises()

		expect(modal.vm.draft.attributes[index]).toMatchObject({
			id: 'pbdf.gemeente.bsn.bsn',
			claim: 'bsn',
			label: 'BSN',
			carriesBsn: true,
		})

		await line
			.findAll('.NcButton')
			.find((b) => b.text() === 'Remove')
			.trigger('click')
		expect(modal.vm.draft.attributes).toHaveLength(before)
	})

	it('closes when the dialog asks to', async () => {
		const { modal } = await opened()
		modal.findComponent({ name: 'NcDialog' }).vm.$emit('closing')
		await flushPromises()
		expect(modal.props('open')).toBe(false)
	})
})
