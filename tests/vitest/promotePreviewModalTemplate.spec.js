// @vitest-environment jsdom

import { translate } from '@nextcloud/l10n'
/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The rendered template of PromotePreviewModal: the handlers wired in the
 * markup (rebind input, override checkbox, dialog dismissal) and the loading
 * icons shown while a request runs.
 *
 * @spec openspec/specs/environments-and-promotion/spec.md#requirement-promotion-requires-explicit-confirmation-and-the-same-action-matrix-authorization-as-export-import-req-005
 */
import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import PromotePreviewModal from '@/modals/PromotePreviewModal.vue'

const { get, post, showSuccess } = vi.hoisted(() => ({
	get: vi.fn(),
	post: vi.fn(),
	showSuccess: vi.fn(),
}))
vi.mock('@nextcloud/axios', () => ({ default: { get, post } }))
vi.mock('@nextcloud/dialogs', () => ({ showSuccess }))
vi.mock('@conduction/nextcloud-vue', async () => ({
	CnDialog: (await import('@nextcloud/vue')).CnDialog,
}))
vi.mock('@nextcloud/vue', async () => {
	const { defineComponent, h } = await import('vue')
	const stub = (name, props) =>
		defineComponent({
			name,
			props,
			emits: ['click', 'closing', 'update:modelValue'],
			render() {
				return h(
					'div',
					{
						class: name,
						'data-disabled': this.disabled ? 'yes' : undefined,
						onClick: () => this.$emit('click'),
					},
					[
						this.$slots.icon?.(),
						this.$slots.default?.(),
						this.$slots.actions?.(),
					],
				)
			},
		})
	return {
		CnDialog: stub('CnDialog', ['name', 'size']),
		NcButton: stub('NcButton', ['variant', 'disabled']),
		NcSelect: stub('NcSelect', ['modelValue', 'options', 'loading']),
		NcLoadingIcon: stub('NcLoadingIcon', ['size']),
		NcNoteCard: stub('NcNoteCard', ['type']),
		NcCheckboxRadioSwitch: stub('NcCheckboxRadioSwitch', ['modelValue']),
	}
})

globalThis.t = translate

const CONFIG_URL = '/index.php/apps/openregister/api/configurations'

beforeEach(() => {
	get.mockReset()
	post.mockReset()
	showSuccess.mockReset()
	get.mockImplementation((url) =>
		Promise.resolve(
			url === CONFIG_URL
				? { data: { results: [{ uuid: 'u-1', title: 'Group' }] } }
				: { data: { results: [{ slug: 'acc', name: 'Acceptance' }] } },
		),
	)
})

/**
 * Open the modal and pick both options through the select stubs.
 *
 * @return {Promise<object>} the wrapper
 */
async function openSelected() {
	const wrapper = mount(PromotePreviewModal, {
		props: { open: true },
		global: { mocks: { t: translate } },
	})
	await flushPromises()
	const selects = wrapper.findAllComponents({ name: 'NcSelect' })
	selects[0].vm.$emit('update:modelValue', { id: 'u-1', label: 'Group' })
	selects[1].vm.$emit('update:modelValue', { id: 'acc', label: 'Acceptance' })
	await flushPromises()
	return wrapper
}

/**
 * Run the preview with the given response body.
 *
 * @param {object} wrapper the opened modal
 * @param {object} data the preview response body
 * @return {Promise<void>}
 */
async function previewWith(wrapper, data) {
	post.mockResolvedValueOnce({ data })
	await wrapper.get('[data-testid="promote-run-preview"]').trigger('click')
	await flushPromises()
}

describe('PromotePreviewModal template', () => {
	it('dismissing the dialog closes without posting anything', async () => {
		const wrapper = await openSelected()
		wrapper.findComponent({ name: 'CnDialog' }).vm.$emit('closing')
		expect(wrapper.emitted('close')).toHaveLength(1)
		expect(post).not.toHaveBeenCalled()
	})

	it('the Cancel button on the select step closes the modal', async () => {
		const wrapper = await openSelected()
		const cancel = wrapper
			.findAllComponents({ name: 'NcButton' })
			.find((button) => button.text() === 'Cancel')
		await cancel.trigger('click')
		expect(wrapper.emitted('close')).toHaveLength(1)
	})

	it('shows the loading icon on the Preview button while the preview runs', async () => {
		const wrapper = await openSelected()
		post.mockReturnValue(new Promise(() => {}))
		await wrapper.get('[data-testid="promote-run-preview"]').trigger('click')
		expect(
			wrapper
				.get('[data-testid="promote-run-preview"]')
				.findComponent({
					name: 'NcLoadingIcon',
				})
				.exists(),
		).toBe(true)
		expect(
			wrapper
				.get('[data-testid="promote-run-preview"]')
				.attributes('data-disabled'),
		).toBe('yes')
	})

	it('typing a rebind lands in the confirmation body, trimmed', async () => {
		const wrapper = await openSelected()
		await previewWith(wrapper, {
			credentialRefsNeedingRebind: [{ slug: 'a', field: 'credentialName' }],
		})
		await wrapper
			.get('[data-testid="promote-rebind-input-a"]')
			.setValue('  target-a ')

		post.mockResolvedValueOnce({ data: {} })
		await wrapper.get('[data-testid="promote-confirm"]').trigger('click')
		await flushPromises()

		expect(post).toHaveBeenLastCalledWith(
			'/index.php/apps/integriq/api/promotions',
			expect.objectContaining({
				credentialBindings: [
					{
						sourceSlug: 'a',
						field: 'credentialName',
						credentialName: 'target-a',
					},
				],
				confirmed: true,
			}),
		)
		expect(wrapper.emitted('close')).toHaveLength(1)
	})

	it('failing test cases block Confirm until the override checkbox is ticked', async () => {
		const wrapper = await openSelected()
		await previewWith(wrapper, {
			failingTestCases: [
				{
					caseId: 'c-1',
					caseName: 'Vacature',
					subjectType: 'mapping',
					subjectId: 'm',
				},
				{ caseId: 'c-2', subjectType: 'rule', subjectId: 'r' },
			],
		})
		const failing = wrapper.get('[data-testid="promote-preview-failing-tests"]')
		expect(
			failing.get('[data-testid="promote-failing-test-c-1"]').text(),
		).toContain('Vacature')
		expect(
			failing.get('[data-testid="promote-failing-test-c-2"]').text(),
		).toContain('c-2')
		expect(
			wrapper
				.get('[data-testid="promote-confirm"]')
				.attributes('data-disabled'),
		).toBe('yes')

		wrapper
			.getComponent('[data-testid="promote-override-failing-tests"]')
			.vm.$emit('update:modelValue', true)
		await flushPromises()
		expect(
			wrapper
				.get('[data-testid="promote-confirm"]')
				.attributes('data-disabled'),
		).toBeUndefined()

		post.mockResolvedValueOnce({ data: {} })
		await wrapper.get('[data-testid="promote-confirm"]').trigger('click')
		await flushPromises()
		expect(post.mock.calls.at(-1)[1]).toMatchObject({
			confirmed: true,
			overrideFailingTests: true,
		})
	})

	it('shows the loading icon on Confirm while the promotion runs, and Back returns to the selection', async () => {
		const wrapper = await openSelected()
		await previewWith(wrapper, {})
		post.mockReturnValue(new Promise(() => {}))
		await wrapper.get('[data-testid="promote-confirm"]').trigger('click')
		expect(
			wrapper
				.get('[data-testid="promote-confirm"]')
				.findComponent({ name: 'NcLoadingIcon' })
				.exists(),
		).toBe(true)

		const back = wrapper
			.findAllComponents({ name: 'NcButton' })
			.find((button) => button.text() === 'Back')
		await back.trigger('click')
		expect(wrapper.find('[data-testid="promote-confirm"]').exists()).toBe(false)
		expect(wrapper.find('[data-testid="promote-run-preview"]').exists()).toBe(
			true,
		)
	})
})
