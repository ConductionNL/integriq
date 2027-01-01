/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The record handling the API product editing sections share: loading the
 * product, PATCHing one field and reloading, and the failure toast.
 *
 * @spec openspec/specs/api-product-gateway/spec.md#requirement-api-product-groups-endpoints-into-a-named-versioned-bundle-req-apg-001
 */

import { beforeEach, describe, expect, it, vi } from 'vitest'
import productRecord, {
	listEndpoints,
	productUrl,
	updateFailureMessage,
} from '@/mixins/productRecord.js'

const http = vi.hoisted(() => ({ get: vi.fn(), patch: vi.fn() }))
vi.mock('@nextcloud/axios', () => ({ default: http }))
const toast = vi.hoisted(() => ({ showError: vi.fn() }))
vi.mock('@nextcloud/dialogs', () => toast)

const URL = '/index.php/apps/openregister/api/objects/integriq/api_product/p%201'

/**
 * A component-like object carrying the mixin's data and methods for product "p 1".
 *
 * @return {object}
 */
function host() {
	const vm = { resolvedId: 'p 1', ...productRecord.data() }
	for (const [name, fn] of Object.entries(productRecord.methods))
		vm[name] = fn.bind(vm)
	return vm
}

beforeEach(() => {
	http.get.mockReset()
	http.patch.mockReset()
	toast.showError.mockReset()
})

describe('productUrl', () => {
	it('encodes the id into the object URL', () => {
		expect(productUrl('p 1')).toBe(URL)
	})
})

describe('updateFailureMessage', () => {
	it('names the server message, else the transport message, else nothing', () => {
		expect(
			updateFailureMessage({ response: { data: { message: 'Locked' } } }),
		).toBe('Failed to update API product: Locked')
		expect(updateFailureMessage(new Error('Network Error'))).toBe(
			'Failed to update API product: Network Error',
		)
		expect(updateFailureMessage({})).toBe('Failed to update API product')
	})
})

describe('the productRecord mixin', () => {
	it('loads the product, and empties it when the read fails', async () => {
		const vm = host()
		http.get.mockResolvedValueOnce({ data: { id: 'p 1' } })
		await vm.loadProduct()
		expect(http.get).toHaveBeenCalledWith(URL)
		expect(vm.product).toEqual({ id: 'p 1' })
		http.get.mockRejectedValueOnce(new Error('404'))
		await vm.loadProduct()
		expect(vm.product).toBeNull()
	})

	it('PATCHes one field, reloads and reports success', async () => {
		const vm = host()
		http.patch.mockResolvedValue({ data: {} })
		http.get.mockResolvedValue({ data: { tiers: {} } })
		expect(await vm.saveProductField('tiers', {})).toBe(true)
		expect(http.patch).toHaveBeenCalledWith(URL, { tiers: {} })
		expect(http.get).toHaveBeenCalledTimes(1)
		expect(vm.saving).toBe(false)
	})

	it('toasts a failed save and reports it', async () => {
		const vm = host()
		http.patch.mockRejectedValue({ response: { data: { message: 'Locked' } } })
		expect(await vm.saveProductField('endpoints', [])).toBe(false)
		expect(toast.showError).toHaveBeenCalledWith(
			'Failed to update API product: Locked',
		)
		expect(http.get).not.toHaveBeenCalled()
		expect(vm.saving).toBe(false)
	})
})

describe('listEndpoints', () => {
	it('reads up to 500 endpoints, and none when the read fails', async () => {
		http.get.mockResolvedValueOnce({ data: [{ id: 'e1' }] })
		expect(await listEndpoints()).toEqual([{ id: 'e1' }])
		expect(http.get).toHaveBeenCalledWith(
			'/index.php/apps/openregister/api/objects/integriq/endpoint',
			{ params: { _limit: 500 } },
		)
		http.get.mockRejectedValueOnce(new Error('500'))
		expect(await listEndpoints()).toEqual([])
	})
})

describe('loadProductFor', () => {
	it('loads only once there is an id', async () => {
		const vm = host()
		http.get.mockResolvedValue({ data: {} })
		vm.loadProductFor('')
		expect(http.get).not.toHaveBeenCalled()
		vm.loadProductFor('p 1')
		expect(http.get).toHaveBeenCalledWith(URL)
	})
})
