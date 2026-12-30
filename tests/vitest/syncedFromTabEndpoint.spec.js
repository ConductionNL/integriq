// @vitest-environment jsdom

import axios from '@nextcloud/axios'
/**
 * SPDX-FileCopyrightText: 2026 Conduction / Integriq Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Which endpoint the "Synced from" tab reads and what it does with the
 * answer: the injected API base wins, OpenRegister's path is the fallback,
 * the rows come from the response, and a failed read flags the tab as
 * unavailable without throwing.
 */
import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import SyncedFromTab from '@/integration/SyncedFromTab.vue'

vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn() } }))
vi.mock('@nextcloud/vue', () => ({
	NcLoadingIcon: { name: 'NcLoadingIcon', render: () => null },
}))
vi.mock('@nextcloud/l10n', () => ({ translate: (app, text) => text }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (path) => path }))

const row = {
	id: 'contract-1',
	title: 'Zaken API: read',
	subtitle: '',
	url: '/apps/integriq/synchronizations/sync-1',
	originId: 'https://zaken.example/zaken/1',
}

/**
 * Mount the tab for one object.
 *
 * @param {object} props Extra props, such as `apiBase`.
 * @return {Promise<object>} The mounted wrapper, settled.
 */
async function mountTab(props = {}) {
	const wrapper = mount(SyncedFromTab, {
		props: { objectId: 'object-7', register: 'cases', schema: 'case', ...props },
		global: { stubs: { NcLoadingIcon: true, SyncIcon: true } },
	})
	await flushPromises()
	return wrapper
}

describe('SyncedFromTab endpoint and fetch', () => {
	beforeEach(() => {
		axios.get.mockReset()
	})

	// @spec openspec/specs/synced-from-tab/spec.md#scenario-apibase-is-honoured-when-provided
	it('builds the endpoint from the injected apiBase and the object register, schema and id', async () => {
		axios.get.mockResolvedValueOnce({ data: { results: [] } })

		await mountTab({ apiBase: '/custom/api' })

		expect(axios.get).toHaveBeenCalledTimes(1)
		expect(axios.get).toHaveBeenCalledWith('/custom/api/objects/cases/case/object-7/integrations/sync-contract')
	})

	// @spec openspec/specs/synced-from-tab/spec.md#scenario-falls-back-to-openregister-api-path
	it('falls back to the OpenRegister API path when no apiBase is injected', async () => {
		axios.get.mockResolvedValueOnce({ data: { results: [] } })

		await mountTab()

		expect(axios.get).toHaveBeenCalledWith('/apps/openregister/api/objects/cases/case/object-7/integrations/sync-contract')
	})

	// @spec openspec/specs/synced-from-tab/spec.md#scenario-successful-fetch-populates-rows
	it('populates the rows from the response', async () => {
		axios.get.mockResolvedValueOnce({ data: { results: [row] } })

		const wrapper = await mountTab({ apiBase: '/api' })

		expect(wrapper.vm.rows).toEqual([row])
		expect(wrapper.vm.unavailable).toBe(false)
		expect(wrapper.text()).toContain('Zaken API: read')
	})

	// @spec openspec/specs/synced-from-tab/spec.md#scenario-failure-degrades-quietly
	it('flags the tab unavailable on a 5xx or network error and does not throw', async () => {
		axios.get.mockRejectedValueOnce(new Error('Request failed with status code 503'))

		const wrapper = await mountTab({ apiBase: '/api' })

		expect(wrapper.vm.unavailable).toBe(true)
		expect(wrapper.vm.rows).toEqual([])
		expect(wrapper.text()).toContain('Sync information is currently unavailable.')
	})
})
