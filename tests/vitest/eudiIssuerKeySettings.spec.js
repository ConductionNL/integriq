// @vitest-environment jsdom
/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * EudiIssuerKeySettings: an administrator sees the EUDI issuer key and
 * rotates it after a confirmation (#2174, row id-eudi-keys).
 *
 * @spec openspec/specs/eudi-wallet-credential-issuance/spec.md#requirement-an-administrator-sees-and-rotates-the-issuer-key-from-the-settings-page
 */

import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const { http } = vi.hoisted(() => ({ http: { get: vi.fn(), post: vi.fn() } }))

vi.mock('@nextcloud/axios', () => ({ default: http }))
vi.mock('@nextcloud/vue', async () => {
	const { defineComponent, h } = await import('vue')
	return {
		NcButton: defineComponent({
			name: 'NcButton',
			props: ['disabled', 'variant'],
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

const EudiIssuerKeySettings = (
	await import('@/views/admin/EudiIssuerKeySettings.vue')
).default

describe('EudiIssuerKeySettings', () => {
	beforeEach(() => {
		http.get.mockReset()
		http.post.mockReset()
	})

	it('shows the active key and rotates it only after the confirmation', async () => {
		http.get.mockResolvedValueOnce({
			data: { kid: 'kid-old', algorithm: 'ES256' },
		})
		http.post.mockResolvedValueOnce({
			data: { kid: 'kid-new', algorithm: 'ES256' },
		})
		const wrapper = mount(EudiIssuerKeySettings)
		await flushPromises()

		expect(http.get).toHaveBeenCalledWith(
			'/index.php/apps/integriq/api/admin/eudi/keys',
		)
		expect(
			wrapper.find('[data-testid="admin-eudi-issuer-key-kid"]').text(),
		).toBe('kid-old')
		expect(wrapper.text()).toContain('ES256')

		await wrapper
			.find('[data-testid="admin-eudi-issuer-key-rotate"]')
			.trigger('click')
		expect(http.post).not.toHaveBeenCalled()
		expect(
			wrapper.find('[data-testid="admin-eudi-issuer-key-confirm"]').exists(),
		).toBe(true)

		await wrapper
			.find('[data-testid="admin-eudi-issuer-key-rotate-now"]')
			.trigger('click')
		await flushPromises()

		expect(http.post).toHaveBeenCalledWith(
			'/index.php/apps/integriq/api/admin/eudi/keys/rotate',
		)
		expect(
			wrapper.find('[data-testid="admin-eudi-issuer-key-kid"]').text(),
		).toBe('kid-new')
		expect(
			wrapper.find('[data-testid="admin-eudi-issuer-key-confirm"]').exists(),
		).toBe(false)
		expect(
			wrapper.find('[data-testid="admin-eudi-issuer-key-rotated"]').text(),
		).toBe('The issuer key was rotated.')
	})

	it('says so when the key cannot be read or rotated, and keeps the old one', async () => {
		http.get.mockRejectedValueOnce(new Error('500'))
		const failed = mount(EudiIssuerKeySettings)
		await flushPromises()
		expect(failed.find('[role="alert"]').text()).toBe(
			'The issuer key could not be read.',
		)
		expect(
			failed.find('[data-testid="admin-eudi-issuer-key-rotate"]').exists(),
		).toBe(false)

		http.get.mockResolvedValueOnce({
			data: { kid: 'kid-old', algorithm: 'ES256' },
		})
		http.post.mockRejectedValueOnce(new Error('400'))
		const wrapper = mount(EudiIssuerKeySettings)
		await flushPromises()
		await wrapper
			.find('[data-testid="admin-eudi-issuer-key-rotate"]')
			.trigger('click')
		await wrapper
			.find('[data-testid="admin-eudi-issuer-key-rotate-now"]')
			.trigger('click')
		await flushPromises()

		expect(wrapper.find('[role="alert"]').text()).toBe(
			'The issuer key could not be rotated.',
		)
		expect(
			wrapper.find('[data-testid="admin-eudi-issuer-key-kid"]').text(),
		).toBe('kid-old')
	})
})
