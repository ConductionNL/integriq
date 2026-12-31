// @vitest-environment jsdom

/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The error sink admin setting: it shows what the server holds, switches the
 * address label and the collector login fields with the kind, keeps the app
 * list as ids, and saves the whole form.
 *
 * @spec openspec/changes/archive/2026-11-24-observability-opentelemetry-export-errors-and-app-spans/specs/execution-trace/spec.md#requirement-the-error-sink-is-configured-on-the-admin-page-req-otel-008
 */

import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import ErrorSinkSettings from '@/views/admin/ErrorSinkSettings.vue'

const { get, put, showSuccess } = vi.hoisted(() => ({
	get: vi.fn(),
	put: vi.fn(),
	showSuccess: vi.fn(),
}))
vi.mock('@nextcloud/axios', () => ({ default: { get, put } }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (url) => url }))
vi.mock('@nextcloud/dialogs', () => ({ showSuccess }))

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
					{ class: name, onClick: () => this.$emit('click') },
					[this.$slots.default?.()],
				)
			},
		})
	return {
		NcButton: stub('NcButton', ['variant', 'disabled']),
		NcCheckboxRadioSwitch: stub('NcCheckboxRadioSwitch', ['modelValue', 'type']),
		NcSelect: stub('NcSelect', [
			'modelValue',
			'options',
			'inputLabel',
			'clearable',
			'reduce',
		]),
		NcTextField: stub('NcTextField', ['modelValue', 'label', 'placeholder']),
	}
})

enableAutoUnmount(afterEach)

/**
 * The stubbed field, select, switch or button with this test id.
 *
 * @param {object} wrapper The mounted page.
 * @param {string} id The data-testid.
 * @return {object|undefined} The component wrapper.
 */
function byTestId(wrapper, id) {
	return ['NcTextField', 'NcSelect', 'NcCheckboxRadioSwitch', 'NcButton']
		.flatMap((name) => wrapper.findAllComponents({ name }))
		.find((c) => c.attributes('data-testid') === id)
}

describe('ErrorSinkSettings', () => {
	beforeEach(() => {
		get.mockReset()
		put.mockReset()
		showSuccess.mockReset()
	})

	it('shows the stored setting over the defaults', async () => {
		get.mockResolvedValue({
			data: {
				enabled: true,
				endpoint: 'https://key@sentry.example.org/42',
				apps: ['dossiq'],
			},
		})
		const wrapper = mount(ErrorSinkSettings)
		expect(wrapper.text()).toContain('Loading the setting')
		await flushPromises()

		expect(get).toHaveBeenCalledWith('/apps/integriq/api/admin/errorsink')
		expect(wrapper.vm.form).toEqual({
			enabled: true,
			kind: 'sentry',
			endpoint: 'https://key@sentry.example.org/42',
			allowLocal: false,
			minLevel: 3,
			apps: ['dossiq'],
			credentialName: '',
			headerName: '',
		})
		expect(byTestId(wrapper, 'admin-errorsink-endpoint').props('label')).toBe(
			'DSN of the error service',
		)
		expect(
			byTestId(wrapper, 'admin-errorsink-endpoint').props('placeholder'),
		).toBe('https://key@sentry.example.org/42')
		expect(byTestId(wrapper, 'admin-errorsink-credential')).toBeUndefined()
		expect(
			byTestId(wrapper, 'admin-errorsink-kind')
				.props('options')
				.map((o) => o.value),
		).toEqual(['sentry', 'otlp-logs'])
		expect(
			byTestId(wrapper, 'admin-errorsink-level')
				.props('options')
				.map((o) => o.value),
		).toEqual([2, 3, 4])
	})

	it('asks for the collector address and login for an OTLP collector', async () => {
		get.mockResolvedValue({ data: { kind: 'otlp-logs' } })
		const wrapper = mount(ErrorSinkSettings)
		await flushPromises()

		expect(byTestId(wrapper, 'admin-errorsink-endpoint').props('label')).toBe(
			'Collector address',
		)
		expect(
			byTestId(wrapper, 'admin-errorsink-endpoint').props('placeholder'),
		).toBe('https://otel.example.org:4318')
		expect(byTestId(wrapper, 'admin-errorsink-credential').exists()).toBe(true)
		expect(byTestId(wrapper, 'admin-errorsink-header').exists()).toBe(true)
	})

	it('keeps the typed app list as trimmed ids and shows it joined', async () => {
		get.mockResolvedValue({ data: {} })
		const wrapper = mount(ErrorSinkSettings)
		await flushPromises()

		expect(wrapper.vm.appsText).toBe('integriq, openregister, opencatalogi')
		wrapper.vm.appsText = ' pipelinq ,, dossiq ,'
		expect(wrapper.vm.form.apps).toEqual(['pipelinq', 'dossiq'])
		expect(wrapper.vm.appsText).toBe('pipelinq, dossiq')
	})

	it('saves the whole form and shows what the server stored', async () => {
		get.mockResolvedValue({ data: {} })
		put.mockResolvedValue({ data: { enabled: true, minLevel: 4 } })
		const wrapper = mount(ErrorSinkSettings)
		await flushPromises()
		wrapper.vm.form.enabled = true

		await byTestId(wrapper, 'admin-errorsink-save').trigger('click')
		await flushPromises()

		expect(put).toHaveBeenCalledWith(
			'/apps/integriq/api/admin/errorsink',
			expect.objectContaining({
				enabled: true,
				kind: 'sentry',
				apps: ['integriq', 'openregister', 'opencatalogi'],
			}),
		)
		expect(wrapper.vm.form.minLevel).toBe(4)
		expect(showSuccess).toHaveBeenCalledWith('Saved.')
		expect(wrapper.vm.busy).toBe(false)
	})

	it('saves what is typed and picked in the form itself', async () => {
		get.mockResolvedValue({ data: {} })
		put.mockResolvedValue({ data: {} })
		const wrapper = mount(ErrorSinkSettings)
		await flushPromises()

		const set = async (id, value) => {
			byTestId(wrapper, id).vm.$emit('update:modelValue', value)
			await flushPromises()
		}
		const kind = byTestId(wrapper, 'admin-errorsink-kind')
		expect(kind.props('reduce')({ value: 'otlp-logs' })).toBe('otlp-logs')
		expect(
			byTestId(wrapper, 'admin-errorsink-level').props('reduce')({ value: 3 }),
		).toBe(3)
		await set('admin-errorsink-enabled', true)
		await set('admin-errorsink-kind', 'otlp-logs')
		await set('admin-errorsink-endpoint', 'https://collector.example/v1/logs')
		await set('admin-errorsink-allow-local', true)
		await set('admin-errorsink-level', 2)
		await set('admin-errorsink-apps', ' integriq ,, keepiq ')
		await set('admin-errorsink-credential', 'collector-login')
		await set('admin-errorsink-header', 'X-Api-Key')

		await byTestId(wrapper, 'admin-errorsink-save').trigger('click')
		await flushPromises()

		expect(put).toHaveBeenCalledWith(
			'/apps/integriq/api/admin/errorsink',
			expect.objectContaining({
				enabled: true,
				kind: 'otlp-logs',
				endpoint: 'https://collector.example/v1/logs',
				allowLocal: true,
				minLevel: 2,
				apps: ['integriq', 'keepiq'],
				credentialName: 'collector-login',
				headerName: 'X-Api-Key',
			}),
		)
	})

	it('shows the server reason when reading or saving fails', async () => {
		get.mockRejectedValue({ response: { data: { error: 'Not allowed.' } } })
		const wrapper = mount(ErrorSinkSettings)
		await flushPromises()
		expect(wrapper.find('[role="alert"]').text()).toBe('Not allowed.')

		put.mockRejectedValue(new Error('network'))
		await byTestId(wrapper, 'admin-errorsink-save').trigger('click')
		await flushPromises()
		expect(wrapper.find('[role="alert"]').text()).toBe(
			'The setting could not be saved.',
		)
		expect(showSuccess).not.toHaveBeenCalled()
	})
})
