/*!
 * SPDX-FileCopyrightText: 2026 Conduction / Integriq Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The approval detail page's loading and navigation: it loads on mount and
 * again when the route id changes, a failed load leaves no request on screen,
 * and Back returns to the approvals list.
 *
 * @spec openspec/specs/approval-workflow/spec.md
 */

import { beforeEach, describe, expect, it, vi } from 'vitest'

const { get } = vi.hoisted(() => ({ get: vi.fn() }))

vi.mock('@nextcloud/axios', () => ({ default: { get, post: vi.fn() } }))
vi.mock('@nextcloud/dialogs', () => ({
	showError: vi.fn(),
	showSuccess: vi.fn(),
	showWarning: vi.fn(),
}))
vi.mock('@nextcloud/vue', () => ({
	NcButton: {},
	NcEmptyContent: {},
	NcLoadingIcon: {},
}))

const page = (await import('@/views/Approvals/ApprovalDetail.vue')).default

/**
 * A plain context carrying the page's data, computed and methods.
 *
 * @param {string} id The route id.
 * @return {object} The context.
 */
function context(id = 'r-1') {
	const ctx = { ...page.data(), $route: { params: { id } }, pushed: [] }
	ctx.$router = { push: (to) => ctx.pushed.push(to) }
	for (const [name, fn] of Object.entries(page.methods)) {
		ctx[name] = fn.bind(ctx)
	}
	for (const [name, fn] of Object.entries(page.computed)) {
		Object.defineProperty(ctx, name, { get: fn.bind(ctx) })
	}
	return ctx
}

beforeEach(() => {
	get.mockReset()
})

describe('ApprovalDetail loading and navigation', () => {
	it('loads the request of the route on mount', async () => {
		get.mockResolvedValue({ data: { id: 'r-1', status: 'pending' } })
		const ctx = context('r-1')
		await page.mounted.call(ctx)
		await vi.waitFor(() => expect(ctx.loading).toBe(false))
		expect(get).toHaveBeenCalledWith(
			'/index.php/apps/integriq/api/approvals/r-1',
		)
		expect(ctx.request).toEqual({ id: 'r-1', status: 'pending' })
	})

	it('loads again when the route id changes', async () => {
		get.mockResolvedValue({ data: { id: 'r-2' } })
		const ctx = context('r-2')
		await page.watch.requestId.call(ctx)
		await vi.waitFor(() => expect(ctx.request).toEqual({ id: 'r-2' }))
		expect(get).toHaveBeenCalledWith(
			'/index.php/apps/integriq/api/approvals/r-2',
		)
	})

	it('shows no request when the load fails', async () => {
		get.mockRejectedValue(new Error('gone'))
		const ctx = context()
		ctx.request = { id: 'old' }
		await ctx.load()
		expect([ctx.request, ctx.loading]).toEqual([null, false])
	})

	it('goes back to the approvals list', () => {
		const ctx = context()
		ctx.goBack()
		expect(ctx.pushed).toEqual(['/approvals'])
	})
})
