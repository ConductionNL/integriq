/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The API product detail page is manifest config over the shared detail page,
 * not a hand-written view. This pins where every panel of the old page is
 * reachable now: each is a body section that the registry resolves, and the
 * two that take the product id get it from @objectId.
 *
 * @spec openspec/changes/declarative-pages-mixed-api-product-detail/specs/api-product-gateway/spec.md
 */

import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it, vi } from 'vitest'

vi.mock('@conduction/nextcloud-vue', () => ({
	lazyComponent: (loader, name) => ({ lazy: true, loader, name }),
}))
vi.mock('@nextcloud/dialogs', () => ({ showError: vi.fn(), showSuccess: vi.fn() }))
vi.mock('@nextcloud/axios', () => ({ default: {} }))

const manifest = JSON.parse(
	readFileSync(resolve(__dirname, '../../src/manifest.json'), 'utf8'),
)
const page = manifest.pages.find((candidate) => candidate.id === 'ApiProductDetail')

describe('the API product detail page', () => {
	it('is a detail page over api_product, not a custom page', () => {
		expect(page.route).toBe('/products/:id')
		expect(page.type).toBe('detail')
		expect(page.component).toBeUndefined()
		expect(page.config.register).toBe('integriq')
		expect(page.config.schema).toBe('api_product')
	})

	it('shows every panel of the old page as a body section, in order', () => {
		expect(page.config.bodyWidgets.map((section) => section.component)).toEqual([
			'ApiProductEndpointsWidget',
			'ApiProductTiersWidget',
			'ApiProductChannelsWidget',
			'ApiProductAnalyticsWidget',
			'ApiDesignFindingsPanel',
			'ApiProductSubscriptionsWidget',
			'ProductChangeNotices',
		])
	})

	it('gives the product id to the sections that take it as a prop', () => {
		const props = Object.fromEntries(
			page.config.bodyWidgets.map((section) => [
				section.component,
				section.props,
			]),
		)
		expect(props.ApiDesignFindingsPanel).toEqual({ productId: '@objectId' })
		expect(props.ProductChangeNotices).toEqual({ productId: '@objectId' })
	})

	it('has every section in the registry and no custom page component', async () => {
		const { default: customComponents, registry } = await import('@/registry.js')
		for (const section of page.config.bodyWidgets) {
			expect(
				customComponents[section.component],
				section.component,
			).toBeTruthy()
		}
		expect(registry.ApiProductDetail).toBeUndefined()
		expect(customComponents.ApiProductDetail).toBeUndefined()
	})

	it('keeps the audit trail in the sidebar', () => {
		expect(page.config.sidebar.tabs.map((tab) => tab.id)).toEqual(['audit'])
	})
})
