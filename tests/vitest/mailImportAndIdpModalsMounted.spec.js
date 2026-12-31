// @vitest-environment jsdom

/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Two admin dialogs, mounted: importing a saved .eml/.msg file under a
 * mailbox source, and adding or editing an identity provider registration
 * (which fields each protocol and provider shows, and what is saved).
 *
 * @spec openspec/specs/mail-intake/spec.md#requirement-eml-and-msg-files-import-into-the-same-message-shape-req-mail-002
 * @spec openspec/changes/archive/2026-11-30-portal-idp-broker-config/specs/idp-broker-configuration/spec.md#requirement-beheer-authenticatie-configures-the-registrations-req-idpc-008
 * @spec openspec/specs/idp-broker-yivi/spec.md#requirement-yivi-is-a-provider-on-the-broker-reached-as-an-oidc-registration-req-yivi-001
 */

import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import IdpRegistrationModal from '@/modals/IdpRegistrationModal.vue'
import ImportMailFileModal from '@/modals/ImportMailFileModal.vue'

const { importMailFile } = vi.hoisted(() => ({ importMailFile: vi.fn() }))
vi.mock('@/modals/v2/intakeRuleApi.js', async (importOriginal) => ({
	...(await importOriginal()),
	importMailFile,
}))

vi.mock('@nextcloud/vue', async () => {
	const { defineComponent, h } = await import('vue')
	const stub = (name, props = []) =>
		defineComponent({
			name,
			props: ['modelValue', ...props],
			emits: ['click', 'update:modelValue'],
			render() {
				return h(
					'div',
					{
						class: name,
						'data-disabled': this.disabled ? 'true' : null,
						onClick: () => this.$emit('click'),
					},
					[this.label ?? this.inputLabel ?? '', this.$slots.default?.()],
				)
			},
		})
	return {
		NcButton: stub('NcButton', ['variant', 'disabled']),
		NcCheckboxRadioSwitch: stub('NcCheckboxRadioSwitch', ['type']),
		NcNoteCard: stub('NcNoteCard', ['type']),
		NcSelect: stub('NcSelect', [
			'options',
			'inputLabel',
			'disabled',
			'clearable',
			'loading',
			'label',
		]),
		NcTextField: stub('NcTextField', ['label', 'helperText']),
	}
})
vi.mock('@conduction/nextcloud-vue', async () => {
	const { defineComponent, h } = await import('vue')
	return {
		CnDialog: defineComponent({
			name: 'CnDialog',
			props: ['name', 'size'],
			emits: ['closing'],
			render() {
				return h('section', { class: 'CnDialog', title: this.name }, [
					this.$slots.default?.(),
					this.$slots.actions?.(),
				])
			},
		}),
	}
})

enableAutoUnmount(afterEach)

/**
 * The stub component carrying a data-testid.
 *
 * @param {object} wrapper The mounted dialog.
 * @param {string} name The stub's component name.
 * @param {string} testId The data-testid.
 * @return {object} The component wrapper.
 */
function byTestId(wrapper, name, testId) {
	return wrapper
		.findAllComponents({ name })
		.find((c) => c.attributes('data-testid') === testId)
}

beforeEach(() => {
	vi.clearAllMocks()
})

describe('ImportMailFileModal mounted', () => {
	const mailboxes = [
		{ id: 7, name: 'Info' },
		{ id: 8, name: '' },
	]

	it('preselects the only mailbox, and none of several', async () => {
		const one = mount(ImportMailFileModal, {
			props: { open: true, mailboxes: [{ id: 7, name: 'Info' }] },
		})
		expect(one.vm.sourceId).toBe('7')
		expect(one.vm.selectedMailbox).toEqual({ id: '7', label: 'Info' })

		const two = mount(ImportMailFileModal, { props: { open: true, mailboxes } })
		expect(two.vm.sourceId).toBe('')
		expect(two.vm.mailboxOptions[1]).toEqual({ id: '8', label: '8' })
	})

	it('hints that a mailbox source is needed when there is none', () => {
		const wrapper = mount(ImportMailFileModal, { props: { open: true } })

		expect(wrapper.find('.importMailFile__hint').exists()).toBe(true)
		expect(
			wrapper
				.find('[data-testid="import-mail-file-send"]')
				.attributes('data-disabled'),
		).toBe('true')
	})

	it('imports the picked file under the chosen mailbox and names its subject and warning', async () => {
		importMailFile.mockResolvedValue({
			message: { subject: 'Aanvraag' },
			warning: 'No case reference found.',
		})
		const wrapper = mount(ImportMailFileModal, {
			props: { open: true, mailboxes },
		})
		wrapper
			.findComponent({ name: 'NcSelect' })
			.vm.$emit('update:modelValue', { id: '8' })
		const file = new File(['x'], 'mail.eml')
		wrapper.vm.onFilePicked({ target: { files: [file] } })
		await wrapper.vm.$nextTick()

		await wrapper.find('[data-testid="import-mail-file-send"]').trigger('click')
		await flushPromises()

		expect(importMailFile).toHaveBeenCalledWith('8', file)
		expect(wrapper.find('[data-testid="import-mail-file-result"]').text()).toBe(
			'Imported "Aanvraag". No case reference found.',
		)
		expect(wrapper.emitted('imported')).toHaveLength(1)
		expect(wrapper.vm.busy).toBe(false)
	})

	it('names the file when the message has no subject, and refuses without a file', async () => {
		importMailFile.mockResolvedValue({})
		const wrapper = mount(ImportMailFileModal, {
			props: { open: true, mailboxes: [{ id: 7 }] },
		})
		expect(await wrapper.vm.onImport()).toBe(false)
		expect(importMailFile).not.toHaveBeenCalled()

		wrapper.vm.onFilePicked({ target: { files: [new File(['x'], 'oud.msg')] } })
		expect(await wrapper.vm.onImport()).toBe(true)
		expect(wrapper.vm.result).toBe('Imported "oud.msg".')
	})

	it('shows the server reason when the file does not parse', async () => {
		importMailFile.mockRejectedValue({
			response: { data: { error: 'Not a message file' } },
		})
		const wrapper = mount(ImportMailFileModal, {
			props: { open: true, mailboxes: [{ id: 7 }] },
		})
		wrapper.vm.onFilePicked({ target: { files: [new File(['x'], 'a.txt')] } })

		expect(await wrapper.vm.onImport()).toBe(false)
		await wrapper.vm.$nextTick()
		expect(wrapper.find('[data-testid="import-mail-file-error"]').text()).toBe(
			'Not a message file',
		)
		expect(wrapper.emitted('imported')).toBeUndefined()
	})

	it('forgets the file and the outcome when it is opened again, and clears a picked file on an empty pick', async () => {
		const wrapper = mount(ImportMailFileModal, {
			props: { open: true, mailboxes: [{ id: 7 }] },
		})
		wrapper.vm.onFilePicked({ target: { files: [new File(['x'], 'a.eml')] } })
		wrapper.vm.result = 'Imported'
		await wrapper.setProps({ open: false })
		await wrapper.setProps({ open: true })
		expect(wrapper.vm.file).toBeNull()
		expect(wrapper.vm.result).toBe('')

		wrapper.vm.onFilePicked({ target: { files: [new File(['x'], 'a.eml')] } })
		wrapper.vm.onFilePicked(undefined)
		expect(wrapper.vm.file).toBeNull()

		await wrapper.findAll('.NcButton')[1].trigger('click')
		expect(wrapper.emitted('close')).toHaveLength(1)
	})
})

describe('IdpRegistrationModal mounted', () => {
	const credentials = [{ id: 'c1', label: 'Signing key' }]

	it('adds a SAML registration: metadata URL and EntityID, no OIDC fields', () => {
		const wrapper = mount(IdpRegistrationModal, {
			props: { open: true, credentials },
		})

		expect(wrapper.find('.CnDialog').attributes('title')).toBe(
			'Add registration',
		)
		expect(
			wrapper.find('[data-testid="idp-registration-metadata-url"]').exists(),
		).toBe(true)
		expect(
			wrapper.find('[data-testid="idp-registration-issuer"]').exists(),
		).toBe(false)
		expect(
			wrapper
				.find('[data-testid="idp-registration-pseudonymisation"]')
				.exists(),
		).toBe(true)
		expect(
			wrapper.find('[data-testid="idp-registration-subject-bsn"]').text(),
		).toContain('BSN')
	})

	it('shows the OIDC fields once the protocol is OIDC, and sets the client authentication', async () => {
		const wrapper = mount(IdpRegistrationModal, {
			props: { open: true, credentials },
		})
		byTestId(wrapper, 'NcSelect', 'idp-registration-kind').vm.$emit(
			'update:modelValue',
			{ id: 'oidc-rp' },
		)
		await wrapper.vm.$nextTick()

		expect(
			wrapper.find('[data-testid="idp-registration-issuer"]').exists(),
		).toBe(true)
		expect(
			wrapper.find('[data-testid="idp-registration-metadata-url"]').exists(),
		).toBe(false)

		byTestId(wrapper, 'NcSelect', 'idp-registration-client-auth').vm.$emit(
			'update:modelValue',
			null,
		)
		expect(wrapper.vm.draft.clientAuth).toBe('')
	})

	it('fixes Yivi to OIDC and shows its attributes instead of the mappings', async () => {
		const wrapper = mount(IdpRegistrationModal, {
			props: { open: true, credentials },
		})
		byTestId(wrapper, 'NcSelect', 'idp-registration-provider').vm.$emit(
			'update:modelValue',
			{ id: 'yivi' },
		)
		await wrapper.vm.$nextTick()

		expect(wrapper.vm.draft.kind).toBe('oidc-rp')
		expect(
			wrapper.find('[data-testid="idp-registration-kind-fixed"]').exists(),
		).toBe(true)
		expect(
			wrapper
				.find('[data-testid="idp-registration-pseudonymisation"]')
				.exists(),
		).toBe(false)
		expect(
			wrapper.find('[data-testid="idp-registration-subject-bsn"]').exists(),
		).toBe(false)

		await wrapper
			.find('[data-testid="idp-registration-add-attribute"]')
			.trigger('click')
		expect(wrapper.vm.draft.attributes).toEqual([
			{ id: '', claim: '', label: '', carriesBsn: false },
		])
		await wrapper
			.find('[data-testid="idp-registration-attribute-0"] .NcButton')
			.trigger('click')
		expect(wrapper.vm.draft.attributes).toEqual([])
	})

	it('adds and removes an assurance level line', async () => {
		const wrapper = mount(IdpRegistrationModal, { props: { open: true } })
		await wrapper
			.find('[data-testid="idp-registration-add-level"]')
			.trigger('click')
		expect(wrapper.vm.draft.assuranceMapping).toEqual([{ sent: '', level: '' }])

		await wrapper.find('.idp-registration__line .NcButton').trigger('click')
		expect(wrapper.vm.draft.assuranceMapping).toEqual([])
	})

	it('picks a credential per role by reference and hints when none is offered', async () => {
		const wrapper = mount(IdpRegistrationModal, {
			props: { open: true, credentials },
		})
		byTestId(
			wrapper,
			'NcSelect',
			'idp-registration-credential-signing',
		).vm.$emit('update:modelValue', { id: 'c1' })
		expect(wrapper.vm.draft.credentials.signing).toBe('c1')
		byTestId(
			wrapper,
			'NcSelect',
			'idp-registration-credential-signing',
		).vm.$emit('update:modelValue', null)
		expect(wrapper.vm.draft.credentials.signing).toBe('')

		const none = mount(IdpRegistrationModal, { props: { open: true } })
		expect(none.text()).toContain('No credential allows integriq yet.')
		const loading = mount(IdpRegistrationModal, {
			props: { open: true, credentialsLoading: true },
		})
		expect(loading.text()).not.toContain('No credential allows integriq yet.')
	})

	it('lists the problems instead of saving an incomplete draft, with the server error after them', async () => {
		const wrapper = mount(IdpRegistrationModal, {
			props: { open: true, error: 'Server said no' },
		})
		await wrapper.find('[data-testid="idp-registration-save"]').trigger('click')

		expect(wrapper.emitted('save')).toBeUndefined()
		const problems = wrapper.findAll(
			'[data-testid="idp-registration-problems"] li',
		)
		expect(problems.length).toBeGreaterThan(1)
		expect(problems.at(-1).text()).toBe('Server said no')
	})

	it('edits a copy of the initial registration and saves its payload', async () => {
		const initial = {
			id: 'r1',
			organisation: 'org-1',
			provider: 'digid',
			kind: 'saml-sp',
			enabled: true,
			label: 'DigiD',
			idpMetadataUrl: 'https://idp.example/metadata',
			spEntityId: '',
			issuer: '',
			clientId: '',
			clientAuth: 'private_key_jwt',
			pseudonymisation: 'hmac',
			subjectMapping: { bsn: 'urn:bsn' },
			assuranceMapping: [],
			attributes: [],
			credentials: {
				signing: 'c1',
				decryption: 'c1',
				clientSecret: '',
				pseudonymKeys: 'c1',
				salt: 'c1',
			},
		}
		const wrapper = mount(IdpRegistrationModal, {
			props: { open: true, initial, credentials, saving: true },
		})

		expect(wrapper.find('.CnDialog').attributes('title')).toBe(
			'Edit registration',
		)
		expect(wrapper.find('[data-testid="idp-registration-save"]').text()).toBe(
			'Saving…',
		)
		wrapper.vm.draft.label = 'Changed'
		expect(initial.label).toBe('DigiD')

		wrapper.vm.save()
		expect(wrapper.vm.problems).toEqual([])
		const [saved] = wrapper.emitted('save')[0]
		expect(saved.id).toBe('r1')
		expect(saved.payload).toMatchObject({
			organisation: 'org-1',
			kind: 'saml-sp',
			label: 'Changed',
			idpMetadataUrl: 'https://idp.example/metadata',
			credentials: { signing: 'c1', decryption: 'c1', salt: 'c1' },
		})
		expect(wrapper.vm.subjectLabel('unknown')).toBe('unknown')
		await wrapper
			.findAll('.NcButton')
			.find((b) => b.text() === 'Cancel')
			.trigger('click')
		expect(wrapper.emitted('close')).toHaveLength(1)
	})
})
