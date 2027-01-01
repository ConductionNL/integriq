// @vitest-environment jsdom

/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The registry as a module, with nextcloud-vue's lazyComponent replaced by a
 * recorder (registryLazy.spec.js reads the same file as text and exercises
 * the real wrapper). Pins what the app shell resolves at runtime: every
 * `type:"custom"` page is a kind-`page` entry over the lazy component of its
 * own name, the legacy default export carries every lazy component under its
 * name and every row-action handler as the very function the handler modules
 * export, and no component is loaded while the registry is imported.
 */

import { describe, expect, it, vi } from 'vitest'
import * as actionHandlers from '@/handlers/actionHandlers.js'
import * as intakeRuleHandlers from '@/handlers/intakeRuleHandlers.js'

const { lazyComponent } = vi.hoisted(() => ({
	lazyComponent: vi.fn((loader, name) => ({ lazy: true, loader, name })),
}))
vi.mock('@conduction/nextcloud-vue', () => ({ lazyComponent }))
vi.mock('@nextcloud/dialogs', () => ({
	showError: vi.fn(),
	showSuccess: vi.fn(),
}))
vi.mock('@nextcloud/axios', () => ({ default: {} }))

const { default: customComponents, registry } = await import('@/registry.js')

const handlers = { ...actionHandlers, ...intakeRuleHandlers }
// Read once at import: the suite config clears mock calls before each test.
const wrapped = [...lazyComponent.mock.calls]

describe('the registry module', () => {
	it('wraps each component once, lazily, without loading any', () => {
		expect(wrapped.length).toBeGreaterThan(40)
		const names = wrapped.map(([, name]) => name)
		expect(new Set(names).size).toBe(names.length)
		for (const [loader] of wrapped) {
			expect(typeof loader).toBe('function')
		}
	})

	it('lists every custom page as a page entry over the lazy component', () => {
		expect(Object.keys(registry)).not.toContain('ApiProductDetail')
		expect(Object.keys(registry)).not.toContain('DeveloperPortalPage')
		expect(Object.keys(registry)).not.toContain('TraceDetailPage')
		for (const [key, entry] of Object.entries(registry)) {
			// The one widget an index page mounts through `afterList`.
			expect(entry.kind, key).toBe(
				key === 'DeveloperPortalApplicationsWidget' ? 'widget' : 'page',
			)
			expect(entry.component.lazy, key).toBe(true)
			expect(entry.component.name, key).toBe(key)
		}
	})

	it('exports every lazy component in the legacy map under its own name', () => {
		for (const [, name] of wrapped) {
			const inMap = customComponents[name]
			const inRegistry = registry[name]?.component
			expect(inMap ?? inRegistry, name).toBeDefined()
			expect((inMap ?? inRegistry).name, name).toBe(name)
		}
	})

	it('maps every handler name to the function its module exports', () => {
		const handlerKeys = Object.keys(customComponents).filter((key) =>
			key.endsWith('Handler'),
		)
		expect(handlerKeys.length).toBeGreaterThan(30)
		for (const key of handlerKeys) {
			expect(typeof customComponents[key], key).toBe('function')
			expect(customComponents[key], key).toBe(handlers[key])
		}
	})

	it('holds nothing but lazy components and handlers', () => {
		for (const [key, value] of Object.entries(customComponents)) {
			if (key.endsWith('Handler')) continue
			expect(value?.lazy, key).toBe(true)
		}
	})
})
