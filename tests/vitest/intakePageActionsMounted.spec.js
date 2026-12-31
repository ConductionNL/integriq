// @vitest-environment jsdom

/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The intake inbox's page actions, mounted inside a stand-in CnLogsPage: the
 * "Route held messages again" button opens its modal and a routing reloads
 * the inbox; the mail file import is offered only to a user with the import
 * right, under the mailboxes the server names, and an import reloads the
 * list. Also the case/reply dialog of one message: it starts empty for every
 * action, sends only a non-empty value, and stays open while sending.
 *
 * @spec openspec/changes/messaging-intake-routing-rules/specs/intake-channels/spec.md#requirement-a-held-message-is-routed-again-on-request-with-its-files-req-ire-003
 * @spec openspec/specs/mail-intake/spec.md#requirement-eml-and-msg-files-import-into-the-same-message-shape-req-mail-002
 * @spec openspec/specs/intake-channels/spec.md#requirement-a-handler-works-a-message-from-the-shared-inbox-req-ic-021
 */

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'

const { fetchMailImportOptions } = vi.hoisted(() => ({
	fetchMailImportOptions: vi.fn(),
}))
vi.mock('@/modals/v2/intakeRuleApi.js', () => ({ fetchMailImportOptions }))

vi.mock('@/modals/Intake/IntakeRouteAgainModal.vue', async () => {
	const { defineComponent: define, h: render } = await import('vue')
	return {
		default: define({
			name: 'IntakeRouteAgainModal',
			props: ['open'],
			emits: ['routed', 'close'],
			render: () => render('div'),
		}),
	}
})
vi.mock('@/modals/ImportMailFileModal.vue', async () => {
	const { defineComponent: define, h: render } = await import('vue')
	return {
		default: define({
			name: 'ImportMailFileModal',
			props: ['open', 'mailboxes'],
			emits: ['imported', 'close'],
			render: () => render('div'),
		}),
	}
})
vi.mock('@nextcloud/vue', async () => {
	const { defineComponent: define, h: render } = await import('vue')
	const field = (name) =>
		define({
			name,
			props: ['modelValue', 'label'],
			emits: ['update:modelValue'],
			render() {
				return render('input', {
					class: name,
					value: this.modelValue,
					onInput: (event) =>
						this.$emit('update:modelValue', event.target.value),
				})
			},
		})
	return {
		NcButton: define({
			name: 'NcButton',
			props: ['disabled', 'variant'],
			emits: ['click'],
			render() {
				return render(
					'button',
					{
						disabled: this.disabled || undefined,
						onClick: () => this.$emit('click'),
					},
					this.$slots.default?.(),
				)
			},
		}),
		NcTextField: field('NcTextField'),
		NcTextArea: field('NcTextArea'),
	}
})
vi.mock('@conduction/nextcloud-vue', async () => {
	const { defineComponent: define, h: render } = await import('vue')
	return {
		CnDialog: define({
			name: 'CnDialog',
			props: ['name', 'noClose'],
			emits: ['closing'],
			render() {
				return render('section', { 'data-name': this.name }, [
					this.$slots.default?.(),
					this.$slots.actions?.(),
				])
			},
		}),
	}
})

const IntakeMessageActions = (
	await import('@/components/intake/IntakeMessageActions.vue')
).default
const MailImportAction = (await import('@/components/intake/MailImportAction.vue'))
	.default
const IntakeMessageActionDialog = (
	await import('@/modals/Intake/IntakeMessageActionDialog.vue')
).default

/**
 * Mount a component inside a stand-in CnLogsPage that records its refreshes.
 *
 * @param {object} component The slot component.
 * @return {{wrapper: object, refresh: Function}} The page and its refresh spy.
 */
function inLogsPage(component) {
	const refresh = vi.fn()
	const CnLogsPage = defineComponent({
		name: 'CnLogsPage',
		methods: { refresh },
		render: () => h('div', [h(component)]),
	})
	return { wrapper: mount(CnLogsPage), refresh }
}

beforeEach(() => {
	fetchMailImportOptions.mockReset()
	fetchMailImportOptions.mockResolvedValue({ allowed: false, mailboxes: [] })
})

describe('the intake inbox page actions', () => {
	it('opens the route-again modal and reloads the inbox after a routing', async () => {
		const { wrapper, refresh } = inLogsPage(IntakeMessageActions)
		await flushPromises()
		const modal = wrapper.findComponent({ name: 'IntakeRouteAgainModal' })
		expect(modal.props('open')).toBe(false)

		await wrapper
			.find('[data-testid="intake-messages-route-again"]')
			.trigger('click')
		expect(modal.props('open')).toBe(true)

		modal.vm.$emit('routed')
		expect(refresh).toHaveBeenCalledTimes(1)

		modal.vm.$emit('close')
		await flushPromises()
		expect(modal.props('open')).toBe(false)
	})

	it('offers no file import to a user without the import right', async () => {
		const { wrapper } = inLogsPage(IntakeMessageActions)
		await flushPromises()

		expect(fetchMailImportOptions).toHaveBeenCalledTimes(1)
		expect(wrapper.find('[data-testid="mail-import-file"]').exists()).toBe(false)
		expect(wrapper.findComponent({ name: 'ImportMailFileModal' }).exists()).toBe(
			false,
		)
	})

	it('offers no file import when the options cannot be read', async () => {
		fetchMailImportOptions.mockRejectedValue(new Error('403'))
		const { wrapper } = inLogsPage(MailImportAction)
		await flushPromises()

		expect(wrapper.find('[data-testid="mail-import-file"]').exists()).toBe(false)
	})

	it('imports under the mailboxes the server names and lists the new message', async () => {
		const mailboxes = [{ id: 'mb-1', title: 'Post' }]
		fetchMailImportOptions.mockResolvedValue({ allowed: true, mailboxes })
		const { wrapper, refresh } = inLogsPage(MailImportAction)
		await flushPromises()

		const modal = wrapper.findComponent({ name: 'ImportMailFileModal' })
		expect(modal.props('mailboxes')).toEqual(mailboxes)
		expect(modal.props('open')).toBe(false)

		await wrapper.find('[data-testid="mail-import-file"]').trigger('click')
		expect(modal.props('open')).toBe(true)

		modal.vm.$emit('imported')
		expect(refresh).toHaveBeenCalledTimes(1)
		modal.vm.$emit('close')
		await flushPromises()
		expect(modal.props('open')).toBe(false)
	})
})

describe('the case or reply dialog of one message', () => {
	/**
	 * Mount the dialog.
	 *
	 * @param {object} props kind and sending
	 * @return {object} The wrapper.
	 */
	function dialog(props) {
		return mount(IntakeMessageActionDialog, { props })
	}

	const submit = (wrapper) =>
		wrapper.find('[data-testid="intake-message-action-submit"]')

	it('renders nothing while closed', () => {
		expect(dialog({ kind: '' }).html()).not.toContain('section')
	})

	it('asks a case reference for assign and sends only a non-empty one', async () => {
		const wrapper = dialog({ kind: 'assign' })
		expect(wrapper.find('section').attributes('data-name')).toBe(
			'Assign to case',
		)
		expect(submit(wrapper).text()).toBe('Assign')
		expect(submit(wrapper).attributes('disabled')).toBeDefined()

		wrapper.vm.onSubmit()
		expect(wrapper.emitted('submit')).toBeUndefined()

		await wrapper.find('[data-testid="intake-message-case-ref"]').setValue('  ')
		expect(submit(wrapper).attributes('disabled')).toBeDefined()

		await wrapper
			.find('[data-testid="intake-message-case-ref"]')
			.setValue('ZAAK-1')
		expect(submit(wrapper).attributes('disabled')).toBeUndefined()
		await submit(wrapper).trigger('click')
		expect(wrapper.emitted('submit')).toEqual([['ZAAK-1']])
	})

	it('asks the reply text for reply and starts empty when the action changes', async () => {
		const wrapper = dialog({ kind: 'reply' })
		expect(wrapper.find('section').attributes('data-name')).toBe('Reply')
		expect(submit(wrapper).text()).toBe('Send')
		await wrapper
			.find('[data-testid="intake-message-reply-text"]')
			.setValue('Thanks')

		await wrapper.setProps({ kind: 'assign' })
		expect(wrapper.vm.value).toBe('')
		expect(
			wrapper.find('[data-testid="intake-message-case-ref"]').element.value,
		).toBe('')
	})

	it('closes on Cancel or the dialog close, but not while sending', async () => {
		const wrapper = dialog({ kind: 'reply' })
		await wrapper.findAll('button')[0].trigger('click')
		wrapper.findComponent({ name: 'CnDialog' }).vm.$emit('closing')
		expect(wrapper.emitted('close')).toHaveLength(2)

		await wrapper.setProps({ sending: true })
		await wrapper
			.find('[data-testid="intake-message-reply-text"]')
			.setValue('Thanks')
		wrapper.vm.onClose()
		wrapper.vm.onSubmit()
		expect(wrapper.emitted('close')).toHaveLength(2)
		expect(wrapper.emitted('submit')).toBeUndefined()
		expect(submit(wrapper).attributes('disabled')).toBeDefined()
		expect(wrapper.findComponent({ name: 'CnDialog' }).props('noClose')).toBe(
			true,
		)
	})
})
