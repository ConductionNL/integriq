// @vitest-environment jsdom

/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The Woo starter set button as the admin sees it: the button label while it
 * runs, the counts line after it ran, and the refusal line when it failed.
 *
 * @spec openspec/specs/zgw-catalogi-facade/spec.md#requirement-a-woo-starter-set-gives-one-type-per-woo-information-category-req-zcs-003
 */

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const { post } = vi.hoisted(() => ({ post: vi.fn() }))

vi.mock('@nextcloud/axios', () => ({ default: { post } }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (url) => url }))
vi.mock('@nextcloud/vue', async () => {
	const { defineComponent, h } = await import('vue')
	return {
		NcButton: defineComponent({
			name: 'NcButton',
			props: ['variant', 'disabled'],
			emits: ['click'],
			render() {
				return h(
					'button',
					{ disabled: this.disabled, onClick: () => this.$emit('click') },
					this.$slots.default?.(),
				)
			},
		}),
	}
})

const InformationCategoryStarterSetSettings = (
	await import('@/views/admin/InformationCategoryStarterSetSettings.vue')
).default

/**
 * t() that fills the placeholders.
 *
 * @param {string} app The app id.
 * @param {string} text The text.
 * @param {object} vars The placeholders.
 * @return {string} The filled text.
 */
function t(app, text, vars = {}) {
	return text.replace(/\{(\w+)\}/g, (m, key) =>
		key in vars ? String(vars[key]) : m,
	)
}

/**
 * Mount the section.
 *
 * @return {object} The wrapper.
 */
function mounted() {
	return mount(InformationCategoryStarterSetSettings, {
		global: { mocks: { t } },
	})
}

beforeEach(() => {
	post.mockReset()
})

describe('InformationCategoryStarterSetSettings, mounted', () => {
	it('disables the button and says it is working while the set is created', async () => {
		let finish
		post.mockReturnValue(
			new Promise((resolve) => {
				finish = resolve
			}),
		)
		const wrapper = mounted()
		await wrapper.find('button').trigger('click')

		expect(wrapper.find('button').text()).toBe('Creating the document types…')
		expect(wrapper.find('button').attributes('disabled')).toBeDefined()

		finish({ data: { created: 16, skipped: 1 } })
		await flushPromises()
		expect(wrapper.find('button').text()).toBe('Create the Woo starter set')
		expect(
			wrapper.find('[data-testid="admin-woo-starter-set-result"]').text(),
		).toBe('Created: 16. Already present: 1.')
		expect(wrapper.find('[role="alert"]').exists()).toBe(false)
	})

	it('shows why it refused, without a counts line', async () => {
		post.mockRejectedValue({
			response: { data: { code: 'catalogue-not-configured' } },
		})
		const wrapper = mounted()
		await wrapper.find('button').trigger('click')
		await flushPromises()

		expect(wrapper.find('[role="alert"]').text()).toBe(
			'No catalogue is configured yet. Set one up first.',
		)
		expect(
			wrapper.find('[data-testid="admin-woo-starter-set-result"]').exists(),
		).toBe(false)
	})
})
