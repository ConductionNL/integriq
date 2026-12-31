// @vitest-environment jsdom

/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * SynchronizationDetailPage's guards: before a record is loaded every draft
 * editor does nothing, a live refresh never overwrites unsaved edits, an
 * emptied source setting is dropped, and an unprintable condition tree
 * leaves the raw editor empty instead of throwing.
 *
 * @spec openspec/specs/sync-editor-ui/spec.md
 */

import { translate } from '@nextcloud/l10n'
import { describe, expect, it, vi } from 'vitest'

const { trace, post } = vi.hoisted(() => ({ trace: [], post: vi.fn() }))
vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn(), post } }))
vi.mock('@nextcloud/dialogs', () => ({
	showError: (text) => trace.push(['error', text]),
	showSuccess: (text) => trace.push(['success', text]),
}))
vi.mock('@nextcloud/vue', () => anyExport())
vi.mock('@conduction/nextcloud-vue', () => anyExport())

/**
 * A module mock whose every export, property and call result is itself.
 *
 * @return {object} the module
 */
function anyExport() {
	const any = new Proxy(function () {}, {
		get: (_target, name) => (name === 'then' ? undefined : any),
		has: () => true,
		apply: () => any,
	})
	return new Proxy(
		{},
		{
			get: (_target, name) => (name === 'then' ? undefined : any),
			has: () => true,
		},
	)
}

globalThis.t = translate

const page = (await import('@/views/Synchronization/SynchronizationDetailPage.vue'))
	.default

/**
 * A plain context with the page's data, computed getters and methods.
 *
 * @param {object} store the scripted object store
 * @param {string} id the route id
 * @return {object} the context
 */
function context(store, id = 'sync-1') {
	const ctx = { id, register: '', schema: '', objectStore: store }
	const layers = [...(page.mixins || []), page]
	for (const layer of layers) {
		Object.assign(ctx, layer.data ? layer.data.call(ctx) : {})
	}
	for (const layer of layers) {
		for (const [name, def] of Object.entries(layer.computed || {})) {
			const getter = typeof def === 'function' ? def : def.get
			Object.defineProperty(ctx, name, {
				configurable: true,
				get: () => getter.call(ctx),
			})
		}
		for (const [name, fn] of Object.entries(layer.methods || {})) {
			ctx[name] = fn.bind(ctx)
		}
	}
	ctx.syncLiveSubscription = (...args) => trace.push(['subscribe', ...args])
	return ctx
}

describe('SynchronizationDetailPage guards', () => {
	it('ignores every draft editor before a record is loaded', () => {
		const ctx = context({})
		ctx.draft = null
		expect(ctx.dirty).toBe(false)
		ctx.updateDraft('name', 'x')
		ctx.onSourceTypeChange({ id: 'api' })
		ctx.onTargetTypeChange({ id: 'register' })
		ctx.onSyncModeChange({ id: 'incremental' })
		ctx.updateSourceConfigField('endpoint', '/x')
		expect(ctx.draft).toBeNull()
	})

	it('ignores an empty pick in the type and mode selectors', () => {
		const ctx = context({})
		ctx.draft = { sourceType: 'api', targetType: 'register', syncMode: 'full' }
		ctx.onSourceTypeChange(null)
		ctx.onTargetTypeChange({})
		ctx.onSyncModeChange({ id: '' })
		expect(ctx.draft).toEqual({
			sourceType: 'api',
			targetType: 'register',
			syncMode: 'full',
		})
	})

	it('drops a source setting that is emptied and keeps a filled one', () => {
		const ctx = context({})
		ctx.draft = { sourceConfig: { endpoint: '/a', page: 2 } }
		ctx.updateSourceConfigField('endpoint', '')
		ctx.updateSourceConfigField('page', null)
		ctx.updateSourceConfigField('cursor', 'c1')
		expect(ctx.draft.sourceConfig).toEqual({ cursor: 'c1' })
	})

	// @spec openspec/specs/realtime-updates/spec.md#scenario-sync-edited-elsewhere-refreshes-a-clean-detail-page
	it('refreshes the visible fields when a live update arrives on a clean page', () => {
		const ctx = context({})
		ctx.original = { id: 'sync-1', name: 'Nightly' }
		ctx.draft = ctx.normalizeForDiff(ctx.original)
		ctx.applyLiveObject({ id: 'sync-1', name: 'Remote' })
		expect(ctx.original.name).toBe('Remote')
		expect(ctx.draft.name).toBe('Remote')
	})

	// @spec openspec/specs/realtime-updates/spec.md#scenario-live-event-never-clobbers-a-dirty-draft
	it('keeps unsaved edits and an ongoing save when a live update arrives', () => {
		const ctx = context({})
		ctx.original = { id: 'sync-1', name: 'Nightly' }
		ctx.draft = ctx.normalizeForDiff(ctx.original)
		ctx.draft.name = 'Edited'
		ctx.applyLiveObject({ id: 'sync-1', name: 'Remote' })
		expect(ctx.draft.name).toBe('Edited')

		ctx.draft = ctx.normalizeForDiff(ctx.original)
		ctx.saving = true
		ctx.applyLiveObject({ id: 'sync-1', name: 'Remote' })
		expect(ctx.original.name).toBe('Nightly')
	})

	it('does not reset edits when there is no loaded record', () => {
		const ctx = context({})
		ctx.original = null
		ctx.draft = { name: 'kept' }
		ctx.saveError = 'still shown'
		ctx.resetEdits()
		expect([ctx.draft, ctx.saveError]).toEqual([{ name: 'kept' }, 'still shown'])
	})

	it('leaves the raw condition editor empty when the tree cannot be printed', () => {
		const ctx = context({})
		const cyclic = {}
		cyclic.self = cyclic
		Object.defineProperty(ctx, 'rootConditionGroup', {
			configurable: true,
			get: () => cyclic,
		})
		ctx.rawConditionsDraft = 'old'
		page.watch.rawConditions.call(ctx, true)
		expect(ctx.rawConditionsDraft).toBe('')
	})
})
