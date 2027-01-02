/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The developer portal is manifest config over the shared index page, not a
 * hand-written view. This pins where every function of the old page is
 * reachable now: the product list over the portal endpoint, the tiers column
 * and the applications widget after the list.
 *
 * @spec openspec/changes/declarative-pages-g2-developer-portal/specs/api-product-gateway/spec.md
 */

import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it, vi } from 'vitest'
import { portalTiers } from '../../src/formatters.js'

vi.mock('@nextcloud/dialogs', () => ({ showError: vi.fn(), showSuccess: vi.fn() }))
vi.mock('@nextcloud/axios', () => ({ default: {} }))
vi.mock('@conduction/nextcloud-vue', () => ({
	lazyComponent: (loader, name) => ({ lazy: true, loader, name }),
}))

const manifest = JSON.parse(
	readFileSync(resolve(__dirname, '../../src/manifest.json'), 'utf8'),
)
const page = manifest.pages.find((candidate) => candidate.id === 'DeveloperPortal')

describe('the developer portal page', () => {
	it('is an index page over the portal products endpoint, not a custom page', () => {
		expect(page.route).toBe('/developer-portal')
		expect(page.type).toBe('index')
		expect(page.component).toBeUndefined()
		expect(page.config.entitySource).toBe('endpoint')
		expect(page.config.sourceConfig.url).toBe(
			'/apps/integriq/api/portal/products',
		)
		expect(page.config.sourceConfig.rowsPath).toBe('results')
		expect(page.config.readOnly).toBe(true)
	})

	it('lists what the old product cards showed', () => {
		expect(page.config.columns.map((column) => column.key)).toEqual([
			'name',
			'version',
			'status',
			'sunsetDate',
			'tiers',
			'description',
			'openApiUrl',
		])
		const tiers = page.config.columns.find((column) => column.key === 'tiers')
		expect(tiers.formatter).toBe('portalTiers')
	})

	it('mounts the applications widget after the list, and the registry resolves it', async () => {
		expect(page.config.afterList.map((entry) => entry.type)).toEqual([
			'DeveloperPortalApplicationsWidget',
		])
		const { default: customComponents, registry } = await import('@/registry.js')
		expect(registry.DeveloperPortalApplicationsWidget.kind).toBe('widget')
		expect(customComponents.DeveloperPortalApplicationsWidget).toBeTruthy()
		expect(registry.DeveloperPortalPage).toBeUndefined()
		expect(customComponents.DeveloperPortalPage).toBeUndefined()
	})
})

describe('the portalTiers formatter', () => {
	it('marks the tiers that need approval', () => {
		expect(
			portalTiers([
				{ name: 'free' },
				{ name: 'gold', requiresApproval: true },
			]),
		).toBe('free, gold (needs approval)')
	})

	it('is empty without tiers', () => {
		expect(portalTiers(undefined)).toBe('')
		expect(portalTiers([])).toBe('')
	})
})
