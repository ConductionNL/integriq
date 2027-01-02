// @vitest-environment jsdom

/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The sync dead-letter detail reads for a person: the error without its PHP
 * class and file prefix (the full text under Details), the synchronization as
 * a link by name, and attempt times in the reader's locale.
 *
 * @spec openspec/specs/dead-letter-replay/spec.md#requirement-sync-item-dead-letter-inspection-req-dlr-008
 */

import { mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import SyncDeadLetterDetailModal from '@/modals/Synchronization/SyncDeadLetterDetailModal.vue'

vi.mock('@nextcloud/axios', () => ({ default: { post: vi.fn(), get: vi.fn() } }))
vi.mock('@nextcloud/dialogs', () => ({ showError: vi.fn(), showSuccess: vi.fn() }))
vi.mock('@conduction/nextcloud-vue', async () => ({
	CnDialog: (await import('@nextcloud/vue')).CnDialog,
}))
vi.mock('@nextcloud/vue', async () => {
	const { defineComponent, h } = await import('vue')
	const stub = (name, tag = 'div') =>
		defineComponent({
			name,
			props: ['variant', 'disabled', 'name', 'size'],
			emits: ['close'],
			render() {
				return h(tag, { class: name }, [this.$slots.default?.(), this.$slots.actions?.()])
			},
		})
	return { CnDialog: stub('CnDialog'), NcAppContent: stub('NcAppContent'), NcButton: stub('NcButton', 'button') }
})

const PREFIXED = 'OCA\\Integriq\\Exception\\SyncFailed: Target refused the item in /var/www/lib/Service/Sync.php:88 Stack trace: #0'

/**
 * Mount the modal open on an entry.
 *
 * @param {object} entry the dead-letter row
 * @return {object} the wrapper
 */
function mountOn(entry) {
	return mount(SyncDeadLetterDetailModal, { props: { open: true, entry } })
}

describe('sync dead-letter detail readability', () => {
	it('shows the error without the class and file prefix and keeps the full text under Details', () => {
		const wrapper = mountOn({ status: 'failed', synchronization: 'sync-1', error: PREFIXED })

		expect(wrapper.vm.errorMessage).toBe('Target refused the item')
		const details = wrapper.find('details')
		expect(details.exists()).toBe(true)
		expect(details.text()).toContain(PREFIXED)
	})

	it('offers no Details for an error that has no prefix', () => {
		const wrapper = mountOn({ status: 'failed', synchronization: 'sync-1', error: 'boom' })

		expect(wrapper.vm.errorMessage).toBe('boom')
		expect(wrapper.find('details').exists()).toBe(false)
	})

	it('links the synchronization by its name, falling back to its id', () => {
		const named = mountOn({ status: 'failed', synchronization: 'sync-1', synchronizationName: 'Ubuntu cycles', error: 'x' })
		const link = named.find('[data-testid="dead-letter-synchronization"] a')
		expect(link.text()).toBe('Ubuntu cycles')
		expect(link.attributes('href')).toContain('/apps/integriq/synchronizations/sync-1')

		const unnamed = mountOn({ status: 'failed', synchronization: 'sync-2', error: 'x' })
		expect(unnamed.find('[data-testid="dead-letter-synchronization"] a').text()).toBe('sync-2')
	})

	it('writes an attempt time in the reader locale, a dash for none, and an unreadable value as it came', () => {
		const wrapper = mountOn({ status: 'failed', error: 'x' })
		const at = '2026-12-01T10:30:00+00:00'

		expect(wrapper.vm.formatTime(at)).toBe(new Date(at).toLocaleString())
		expect(wrapper.vm.formatTime(null)).toBe('—')
		expect(wrapper.vm.formatTime('not a date')).toBe('not a date')
	})
})
