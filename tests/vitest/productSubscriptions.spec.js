/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The subscription reads and decisions of an API product: list shapes, the
 * approve and reject calls, and the detail suffix of a failure toast.
 *
 * @spec openspec/specs/api-product-gateway/spec.md#requirement-subscription-approval-gate-reuses-the-hitl-approvalservice-req-apg-004
 */

import { beforeEach, describe, expect, it, vi } from 'vitest'
import {
	decideSubscription,
	failureSuffix,
	listSubscriptions,
	rowsOf,
} from '@/views/ApiProducts/productSubscriptions.js'

const http = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))
vi.mock('@nextcloud/axios', () => ({ default: http }))

beforeEach(() => {
	http.get.mockReset()
	http.post.mockReset()
})

describe('rowsOf', () => {
	it('takes paged results or a plain array, and nothing else', () => {
		expect(rowsOf({ results: [1] })).toEqual([1])
		expect(rowsOf([2])).toEqual([2])
		expect(rowsOf({ total: 0 })).toEqual([])
		expect(rowsOf(null)).toEqual([])
	})
})

describe('listSubscriptions', () => {
	it('filters on the product and asks for up to 100 rows', async () => {
		http.get.mockResolvedValue({ data: { results: [{ id: 's1' }] } })
		expect(await listSubscriptions('p1')).toEqual([{ id: 's1' }])
		expect(http.get).toHaveBeenCalledWith(
			'/index.php/apps/openregister/api/objects/integriq/api_product_subscription',
			{ params: { product: 'p1', _limit: 100 } },
		)
	})

	it('gives an empty list when the read fails', async () => {
		http.get.mockRejectedValue(new Error('500'))
		expect(await listSubscriptions('p1')).toEqual([])
	})
})

describe('decideSubscription', () => {
	it('approves without a body', async () => {
		await decideSubscription({ id: 's1' }, { verb: 'approve' })
		expect(http.post).toHaveBeenCalledWith(
			'/index.php/apps/integriq/api/products/subscriptions/s1/approve',
		)
	})

	it('rejects by uuid with the comment', async () => {
		await decideSubscription({ uuid: 'u9' }, { verb: 'reject', comment: 'No' })
		expect(http.post).toHaveBeenCalledWith(
			'/index.php/apps/integriq/api/products/subscriptions/u9/reject',
			{ comment: 'No' },
		)
	})

	it('passes a failure on', async () => {
		http.post.mockRejectedValue(new Error('403'))
		await expect(
			decideSubscription({ id: 's1' }, { verb: 'approve' }),
		).rejects.toThrow('403')
	})
})

describe('failureSuffix', () => {
	it('prefers the server error, then the message, else nothing', () => {
		expect(
			failureSuffix({ response: { data: { error: 'Not an approver' } } }),
		).toBe(': Not an approver')
		expect(failureSuffix(new Error('Network Error'))).toBe(': Network Error')
		expect(failureSuffix({})).toBe('')
	})
})
