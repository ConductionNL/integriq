// @vitest-environment jsdom
/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * SubscriptionActionFields as rendered: the schema fields it draws (event
 * types textarea, switches, text fields with their error), and what the
 * broker and retry policy inputs write back when the user changes them in
 * the form, not through the component's methods.
 *
 * @spec openspec/specs/events-cloudevents/spec.md#requirement-a-subscriptions-action-dispatch-must-support-webhook-synchronization-or-job-kinds-req-008
 * @spec openspec/specs/events-cloudevents/spec.md#requirement-a-subscriptions-retrybackoff-policy-must-be-independently-configurable-req-009
 */

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const get = vi.hoisted(() => vi.fn())
vi.mock('@nextcloud/axios', () => ({ default: { get } }))
vi.mock('@nextcloud/vue', async () => {
	const { defineComponent, h } = await import('vue')
	const stub = (name) =>
		defineComponent({
			name,
			props: [
				'modelValue',
				'label',
				'options',
				'loading',
				'type',
				'inputLabel',
			],
			emits: ['update:modelValue'],
			render() {
				return h(
					'div',
					{ class: name, 'data-label': this.label || this.inputLabel },
					this.$slots.default?.(),
				)
			},
		})
	return {
		NcSelect: stub('NcSelect'),
		NcTextField: stub('NcTextField'),
		NcCheckboxRadioSwitch: stub('NcCheckboxRadioSwitch'),
		NcNoteCard: stub('NcNoteCard'),
	}
})

const SubscriptionActionFields = (
	await import('@/modals/EventSubscription/SubscriptionActionFields.vue')
).default

beforeEach(() => {
	get.mockReset()
	get.mockResolvedValue({
		data: { results: [{ id: 'kafka', label: 'Kafka' }] },
	})
	const warn = vi.spyOn(console, 'warn').mockImplementation(() => {})
	return () => warn.mockRestore()
})

/**
 * Mount the action fields with a spy for updateField.
 *
 * @param {object} formData The form data.
 * @param {object} props    Further props (fields, errors).
 * @return {{wrapper: object, updateField: Function}} The wrapper and the spy.
 */
function actionFields(formData = {}, props = {}) {
	const updateField = vi.fn()
	const wrapper = mount(SubscriptionActionFields, {
		props: { formData, updateField, ...props },
		global: { stubs: { BrokerConnectionFields: true } },
	})
	return { wrapper, updateField }
}

/**
 * The rendered input of the given component with the given label.
 *
 * @param {object} wrapper The wrapper.
 * @param {string} name    NcTextField, NcSelect or NcCheckboxRadioSwitch.
 * @param {string} label   The label or input label.
 * @return {object} The component wrapper.
 */
function input(wrapper, name, label) {
	const found = wrapper
		.findAllComponents({ name })
		.find((c) => (c.props('label') || c.props('inputLabel')) === label)
	if (!found) throw new Error(`no ${name} labelled ${label}`)
	return found
}

describe('SubscriptionActionFields schema fields', () => {
	const FIELDS = [
		{ key: 'types', required: true },
		{ key: 'active', widget: 'checkbox', label: 'Active' },
		{
			key: 'name',
			label: 'Name',
			required: true,
			description: 'Shown in lists',
		},
		{ key: 'retries', label: 'Retries' },
	]

	it('draws a textarea for the types, a switch for a checkbox and text fields for the rest', () => {
		const { wrapper } = actionFields(
			{ types: ['a.created'], active: 1, retries: 3 },
			{ fields: FIELDS, errors: { name: 'Name is required' } },
		)

		const textarea = wrapper.find('textarea#cn-subscription-form-types')
		expect(textarea.element.value).toBe('a.created')
		expect(wrapper.find('label[for="cn-subscription-form-types"]').text()).toBe(
			'Event types *',
		)
		expect(
			input(wrapper, 'NcCheckboxRadioSwitch', undefined).props('modelValue'),
		).toBe(true)
		const name = input(wrapper, 'NcTextField', 'Name *')
		expect(name.props('modelValue')).toBe('')
		expect(name.attributes('helpertext')).toBe('Name is required')
		expect(input(wrapper, 'NcTextField', 'Retries').props('modelValue')).toBe(
			'3',
		)
	})

	it('writes what is typed in the textarea, switch and text field', async () => {
		const { wrapper, updateField } = actionFields({}, { fields: FIELDS })

		await wrapper
			.find('textarea#cn-subscription-form-types')
			.setValue('a.created\n\nb.updated ')
		expect(updateField).toHaveBeenLastCalledWith('types', [
			'a.created',
			'b.updated',
		])

		wrapper
			.findComponent({ name: 'NcCheckboxRadioSwitch' })
			.vm.$emit('update:modelValue', true)
		expect(updateField).toHaveBeenLastCalledWith('active', true)

		input(wrapper, 'NcTextField', 'Name *').vm.$emit(
			'update:modelValue',
			'Orders',
		)
		expect(updateField).toHaveBeenLastCalledWith('name', 'Orders')
	})
})

describe('SubscriptionActionFields broker and retry inputs', () => {
	it('writes the broker, topic and ordering key typed in the form as the broker action', async () => {
		const { wrapper, updateField } = actionFields({
			action: { kind: 'broker', brokerId: 'kafka' },
		})
		await flushPromises()

		input(wrapper, 'NcTextField', 'Topic').vm.$emit(
			'update:modelValue',
			' orders ',
		)
		expect(updateField).toHaveBeenLastCalledWith(
			'action',
			expect.objectContaining({
				kind: 'broker',
				brokerId: 'kafka',
				topic: 'orders',
			}),
		)

		input(wrapper, 'NcTextField', 'Ordering key').vm.$emit(
			'update:modelValue',
			'zaak',
		)
		expect(updateField).toHaveBeenLastCalledWith(
			'action',
			expect.objectContaining({ orderingKey: 'zaak' }),
		)

		input(wrapper, 'NcSelect', 'Content mode').vm.$emit('update:modelValue', {
			id: 'structured',
		})
		expect(updateField).toHaveBeenLastCalledWith(
			'action',
			expect.objectContaining({ contentMode: 'structured' }),
		)

		const calls = updateField.mock.calls.length
		input(wrapper, 'NcSelect', 'Broker').vm.$emit('update:modelValue', null)
		expect(updateField.mock.calls.length).toBe(calls + 1)
		expect(updateField.mock.calls[calls][1].brokerId ?? null).toBeNull()
	})

	it('writes each retry policy number typed in the form', () => {
		const { wrapper, updateField } = actionFields({ retryPolicy: {} })

		for (const [label, key, value] of [
			['Base seconds', 'baseSeconds', '5'],
			['Factor', 'factor', '2'],
			['Cap seconds', 'capSeconds', '600'],
			['Max retries', 'maxRetries', '8'],
		]) {
			input(wrapper, 'NcTextField', label).vm.$emit('update:modelValue', value)
			expect(updateField).toHaveBeenLastCalledWith('retryPolicy', {
				[key]: Number(value),
			})
		}
	})

	it('shows no retry inputs while the policy is off', () => {
		const { wrapper } = actionFields({})
		expect(() => input(wrapper, 'NcTextField', 'Factor')).toThrow()
	})
})
