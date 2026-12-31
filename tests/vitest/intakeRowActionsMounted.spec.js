// @vitest-environment jsdom

/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The intake inbox's row actions and the bulk "route again" dialog, mounted:
 * which actions a handler sees, what assigning, replying and routing again
 * tell the handler, and how the bulk dialog answers each message. The HTTP
 * helpers, toasts and the inbox refresh are mocked.
 *
 * @spec openspec/changes/messaging-intake-routing-rules/specs/intake-channels/spec.md#requirement-a-held-message-is-routed-again-on-request-with-its-files-req-ire-003
 * @spec openspec/specs/intake-channels/spec.md#requirement-a-handler-works-a-message-from-the-shared-inbox-req-ic-021
 */

import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import IntakeMessageRowActions from '@/components/intake/IntakeMessageRowActions.vue'
import IntakeRouteAgainModal from '@/modals/Intake/IntakeRouteAgainModal.vue'

const api = vi.hoisted(() => ({
	fetchInboxRights: vi.fn(),
	fetchReplyChannels: vi.fn(),
	assignMessage: vi.fn(),
	replyToMessage: vi.fn(),
	routeAgain: vi.fn(),
	routeAgainMany: vi.fn(),
	fetchWaitingMessages: vi.fn(),
	refreshLogPage: vi.fn(),
	showError: vi.fn(),
	showSuccess: vi.fn(),
}))

vi.mock('@nextcloud/dialogs', () => ({
	showError: api.showError,
	showSuccess: api.showSuccess,
}))
vi.mock('@/components/callLog/refreshLogPage.js', () => ({
	refreshLogPage: api.refreshLogPage,
}))
vi.mock('@/components/intake/inboxActions.js', async (importOriginal) => ({
	...(await importOriginal()),
	fetchInboxRights: api.fetchInboxRights,
	fetchReplyChannels: api.fetchReplyChannels,
	assignMessage: api.assignMessage,
	replyToMessage: api.replyToMessage,
}))
vi.mock('@/modals/v2/intakeRuleApi.js', async (importOriginal) => ({
	...(await importOriginal()),
	routeAgain: api.routeAgain,
	routeAgainMany: api.routeAgainMany,
	fetchWaitingMessages: api.fetchWaitingMessages,
}))

vi.mock('@nextcloud/vue', async () => {
	const { defineComponent, h } = await import('vue')
	const stub = (name, props = []) =>
		defineComponent({
			name,
			props,
			emits: ['click', 'update:modelValue'],
			render() {
				return h(
					'div',
					{
						class: name,
						'data-disabled': this.disabled ? 'true' : null,
						onClick: () => this.$emit('click'),
					},
					[this.$slots.default?.()],
				)
			},
		})
	return {
		NcActions: stub('NcActions'),
		NcActionButton: stub('NcActionButton', ['disabled', 'closeAfterClick']),
		NcButton: stub('NcButton', ['variant', 'disabled']),
		NcCheckboxRadioSwitch: stub('NcCheckboxRadioSwitch', [
			'modelValue',
			'disabled',
		]),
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
				return h('section', { class: 'CnDialog' }, [
					this.$slots.default?.(),
					this.$slots.actions?.(),
				])
			},
		}),
	}
})
vi.mock('@/modals/Intake/IntakeMessageActionDialog.vue', async () => {
	const { defineComponent, h } = await import('vue')
	return {
		default: defineComponent({
			name: 'IntakeMessageActionDialog',
			props: ['kind', 'sending'],
			emits: ['submit', 'close'],
			render() {
				return h('p', { class: 'action-dialog' }, this.kind)
			},
		}),
	}
})

enableAutoUnmount(afterEach)

/**
 * Mount the row actions for one message.
 *
 * @param {object} row The intake message.
 * @return {Promise<object>} The wrapper, after the rights are in.
 */
async function rowActions(row) {
	const wrapper = mount(IntakeMessageRowActions, { props: { row } })
	await flushPromises()
	return wrapper
}

beforeEach(() => {
	vi.clearAllMocks()
	api.fetchInboxRights.mockResolvedValue({ assign: true, reply: true })
	api.fetchReplyChannels.mockResolvedValue(new Set(['teams']))
})

describe('IntakeMessageRowActions mounted', () => {
	it('shows route again, assign and reply on a held message from a reply channel', async () => {
		const wrapper = await rowActions({
			id: 'm1',
			status: 'held',
			channelId: 'teams',
		})

		expect(
			wrapper.find('[data-testid="intake-message-route-again"]').exists(),
		).toBe(true)
		expect(wrapper.find('[data-testid="intake-message-assign"]').exists()).toBe(
			true,
		)
		expect(wrapper.find('[data-testid="intake-message-reply"]').exists()).toBe(
			true,
		)
		expect(api.fetchReplyChannels).toHaveBeenCalledTimes(1)
	})

	it('renders nothing for a user without rights on a routed message', async () => {
		api.fetchInboxRights.mockResolvedValue({ assign: false, reply: false })
		const wrapper = await rowActions({
			id: 'm1',
			status: 'routed',
			channelId: 'teams',
		})

		expect(wrapper.find('.intakeMessageRowActions').exists()).toBe(false)
		expect(api.fetchReplyChannels).not.toHaveBeenCalled()
	})

	it('hides every action on a message without an id', async () => {
		const wrapper = await rowActions({ status: 'held', channelId: 'teams' })

		expect(wrapper.find('.intakeMessageRowActions').exists()).toBe(false)
	})

	it('routes again and says where the message went', async () => {
		api.routeAgain.mockResolvedValue({
			id: 'm1',
			status: 'routed',
			ruleName: 'Teams',
			targetRef: 'ZAAK-1',
		})
		const wrapper = await rowActions({ id: 'm1', status: 'failed' })

		await wrapper
			.find('[data-testid="intake-message-route-again"]')
			.trigger('click')
		await flushPromises()

		expect(api.routeAgain).toHaveBeenCalledWith('m1')
		expect(api.showSuccess).toHaveBeenCalledWith('Routed by "Teams" to ZAAK-1')
		expect(api.refreshLogPage).toHaveBeenCalledTimes(1)
		expect(wrapper.vm.routing).toBe(false)
	})

	it('reports the server refusal when routing again fails', async () => {
		api.routeAgain.mockRejectedValue({
			response: { data: { error: 'Rule is disabled' } },
		})
		const wrapper = await rowActions({ id: 'm1', status: 'held' })

		const routed = await wrapper.vm.onRouteAgain()

		expect(routed).toBe(false)
		expect(api.showError).toHaveBeenCalledWith('Rule is disabled')
		expect(api.showSuccess).not.toHaveBeenCalled()
	})

	it('opens the assign dialog and assigns the message to the named case', async () => {
		api.assignMessage.mockResolvedValue({ targetRef: 'ZAAK-9' })
		const wrapper = await rowActions({ id: 'm1', status: 'held' })

		await wrapper.find('[data-testid="intake-message-assign"]').trigger('click')
		expect(wrapper.find('.action-dialog').text()).toBe('assign')

		const done = await wrapper.vm.onSubmit('  ZAAK-9  ')

		expect(done).toBe(true)
		expect(api.assignMessage).toHaveBeenCalledWith('m1', 'ZAAK-9')
		expect(api.showSuccess).toHaveBeenCalledWith('Assigned to ZAAK-9')
		expect(wrapper.vm.dialog).toBe('')
		expect(api.refreshLogPage).toHaveBeenCalledTimes(1)
	})

	it('falls back to the typed case when the server does not name one, and keeps the dialog on a refusal', async () => {
		const wrapper = await rowActions({ id: 'm1', status: 'held' })
		wrapper.vm.openDialog('assign')

		api.assignMessage.mockResolvedValueOnce(null)
		await wrapper.vm.onSubmit('ZAAK-3')
		expect(api.showSuccess).toHaveBeenCalledWith('Assigned to ZAAK-3')

		wrapper.vm.openDialog('assign')
		api.assignMessage.mockRejectedValueOnce(new Error('network'))
		const done = await wrapper.vm.onSubmit('ZAAK-4')

		expect(done).toBe(false)
		expect(api.showError).toHaveBeenCalledWith(
			'The message could not be assigned.',
		)
		expect(wrapper.vm.dialog).toBe('assign')
	})

	it('ignores an empty submit', async () => {
		const wrapper = await rowActions({ id: 'm1', status: 'held' })
		wrapper.vm.openDialog('reply')

		expect(await wrapper.vm.onSubmit('   ')).toBe(false)
		expect(await wrapper.vm.onSubmit(undefined)).toBe(false)
		expect(api.replyToMessage).not.toHaveBeenCalled()
	})

	it('sends a reply, and reports an unsent reply or a refusal', async () => {
		const wrapper = await rowActions({
			id: 'm1',
			status: 'routed',
			channelId: 'teams',
		})
		await wrapper.find('[data-testid="intake-message-reply"]').trigger('click')

		api.replyToMessage.mockResolvedValueOnce({ status: 'sent' })
		expect(await wrapper.vm.onSubmit('Dank u')).toBe(true)
		expect(api.replyToMessage).toHaveBeenCalledWith('m1', 'Dank u')
		expect(api.showSuccess).toHaveBeenCalledWith('Reply sent')

		wrapper.vm.openDialog('reply')
		api.replyToMessage.mockResolvedValueOnce({
			status: 'failed',
			detail: 'Channel offline',
		})
		expect(await wrapper.vm.onSubmit('Nog eens')).toBe(false)
		expect(api.showError).toHaveBeenLastCalledWith('Channel offline')

		api.replyToMessage.mockResolvedValueOnce({ status: 'failed' })
		await wrapper.vm.onSubmit('Nog eens')
		expect(api.showError).toHaveBeenLastCalledWith('The reply was not sent.')

		api.replyToMessage.mockRejectedValueOnce({
			response: { data: { message: 'Not allowed' } },
		})
		await wrapper.vm.onSubmit('Nog eens')
		expect(api.showError).toHaveBeenLastCalledWith('Not allowed')
		expect(wrapper.vm.dialog).toBe('reply')
	})

	it('closes the dialog only while nothing is being sent', async () => {
		const wrapper = await rowActions({ id: 'm1', status: 'held' })
		wrapper.vm.openDialog('assign')
		wrapper.vm.sending = true
		wrapper.vm.closeDialog()
		expect(wrapper.vm.dialog).toBe('assign')

		wrapper.vm.sending = false
		wrapper.vm.closeDialog()
		expect(wrapper.vm.dialog).toBe('')
	})
})

describe('IntakeRouteAgainModal mounted', () => {
	it('renders nothing while closed and loads nothing', () => {
		const wrapper = mount(IntakeRouteAgainModal, { props: { open: false } })

		expect(
			wrapper.find('[data-testid="intake-route-again-modal"]').exists(),
		).toBe(false)
		expect(api.fetchWaitingMessages).not.toHaveBeenCalled()
	})

	it('says there is nothing to route when no message is held', async () => {
		api.fetchWaitingMessages.mockResolvedValue([])
		const wrapper = mount(IntakeRouteAgainModal, { props: { open: true } })
		await flushPromises()

		expect(
			wrapper.find('[data-testid="intake-route-again-empty"]').exists(),
		).toBe(true)
		expect(
			wrapper
				.find('[data-testid="intake-route-again-send"]')
				.attributes('data-disabled'),
		).toBe('true')
	})

	it('shows the refusal when the held messages cannot be loaded', async () => {
		api.fetchWaitingMessages.mockRejectedValue(new Error('down'))
		const wrapper = mount(IntakeRouteAgainModal, { props: { open: true } })
		await flushPromises()

		expect(wrapper.find('[role="alert"]').text()).toBe(
			'The held messages could not be loaded.',
		)
		expect(wrapper.vm.messages).toEqual([])
	})

	it('lists each message by channel and text, routes the selection and shows each outcome', async () => {
		api.fetchWaitingMessages.mockResolvedValue([
			{ id: 'a', channelId: 'teams', text: 'Vraag over vergunning' },
			{ id: 'b', externalId: 'ext-7' },
		])
		api.routeAgainMany.mockResolvedValue([
			{ id: 'a', status: 'routed', ruleName: 'Teams', targetRef: 'ZAAK-1' },
			{ id: 'b', status: 'held', reason: 'No routing rule matched' },
		])
		const wrapper = mount(IntakeRouteAgainModal, { props: { open: true } })
		await flushPromises()

		const items = wrapper.findAll('[data-testid="intake-route-again-list"] li')
		expect(
			items.map((item) => item.find('.NcCheckboxRadioSwitch').text()),
		).toEqual(['[teams] Vraag over vergunning', '[?] ext-7'])

		wrapper.vm.toggle('a', true)
		wrapper.vm.toggle('b', true)
		await wrapper.vm.$nextTick()
		await wrapper
			.find('[data-testid="intake-route-again-send"]')
			.trigger('click')
		await flushPromises()

		expect(api.routeAgainMany).toHaveBeenCalledWith(['a', 'b'])
		const outcomes = wrapper.findAll(
			'[data-testid="intake-route-again-item-outcome"]',
		)
		expect(outcomes.map((o) => o.classes())).toEqual([
			expect.arrayContaining(['intakeRouteAgain__outcome--ok']),
			expect.arrayContaining(['intakeRouteAgain__outcome--held']),
		])
		expect(
			wrapper.find('[data-testid="intake-route-again-summary"]').text(),
		).toBe('1 message routed, 1 still waiting')
		expect(wrapper.vm.selected).toEqual(['b'])
		expect(wrapper.emitted('routed')).toHaveLength(1)
	})

	it('reports a refused bulk route and keeps the selection', async () => {
		api.fetchWaitingMessages.mockResolvedValue([{ id: 'a', channelId: 'mail' }])
		api.routeAgainMany.mockRejectedValue({
			response: { data: { error: 'Forbidden' } },
		})
		const wrapper = mount(IntakeRouteAgainModal, { props: { open: true } })
		await flushPromises()

		wrapper.vm.toggle('a', true)
		await wrapper.vm.routeSelected()
		await wrapper.vm.$nextTick()

		expect(wrapper.find('[role="alert"]').text()).toBe('Forbidden')
		expect(wrapper.vm.selected).toEqual(['a'])
		expect(wrapper.vm.busy).toBe(false)
		expect(wrapper.emitted('routed')).toBeUndefined()
	})

	it('loads again when it is opened later, and closes on request', async () => {
		api.fetchWaitingMessages.mockResolvedValue([])
		const wrapper = mount(IntakeRouteAgainModal, { props: { open: false } })
		await wrapper.setProps({ open: true })
		await flushPromises()

		expect(api.fetchWaitingMessages).toHaveBeenCalledTimes(1)
		await wrapper.findAll('.NcButton')[1].trigger('click')
		expect(wrapper.emitted('close')).toHaveLength(1)
	})
})
