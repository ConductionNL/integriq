// @vitest-environment jsdom
/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The synchronization detail page reads a declared selection (collection,
 * language, text filter) out of the stored conditions and saves it back as
 * conditions, like the synchronization editor (REQ-CMKT-002).
 *
 * @spec openspec/changes/archive/2026-12-12-connectors-course-marketplace/specs/course-marketplace-connectors/spec.md#requirement-an-administrator-imports-a-selection-not-the-whole-catalogue-req-cmkt-002
 */
import { readFileSync } from 'node:fs'
import { join } from 'node:path'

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

const FIELDS = [
	'loading',
	'saving',
	'saveError',
	'loadError',
	'draft',
	'original',
	'rawConditions',
	'rawConditionsDraft',
	'rawConditionsError',
	'tablesEnabled',
	'formsEnabled',
	'resettingCursor',
]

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

/**
 * The page state as plain JSON.
 *
 * @param {object} ctx the context
 * @return {object} the state
 */
function state(ctx) {
	return JSON.parse(
		JSON.stringify(Object.fromEntries(FIELDS.map((f) => [f, ctx[f] ?? null]))),
	)
}

/**
 * A store that answers fetch and save as scripted.
 *
 * @param {object} script fetch and save answers (value or Error)
 * @return {object} the store
 */
function store(script) {
	const answer = (value) =>
		value instanceof Error ? Promise.reject(value) : Promise.resolve(value)
	return {
		errors: script.errors,
		fetchObject: (...args) => {
			trace.push(['fetch', ...args])
			return answer(script.fetch)
		},
		saveObject: (...args) => {
			trace.push(['save', JSON.parse(JSON.stringify(args))])
			return answer(script.save)
		},
	}
}

const root = join(__dirname, '..', '..')
const fragment = JSON.parse(readFileSync(join(root, 'lib/Settings/register.d/course-marketplace-connectors.json'), 'utf8'))
const udemyCourse = fragment.components.objects.find(
	(o) => o['@self'].schema === 'synchronization' && o['@self'].slug === 'course-marketplace-udemy-business-course',
)
const selections = JSON.parse(readFileSync(join(root, 'tests/fixtures/course-marketplace/selections.json'), 'utf8'))
const dutchAvg = selections.cases.find((c) => c.name === 'Dutch courses on AVG')

describe('the selection on the synchronization detail page', () => {
	it('reads a stored selection out of the conditions and leaves the builder the rest', () => {
		const ctx = context(store({}))
		const own = { '==': [{ var: 'id' }, 1] }
		const draft = ctx.normalizeForDiff({ ...udemyCourse, conditions: [own, ...dutchAvg.conditions['udemy-business']] })
		ctx.draft = draft
		expect(draft.selection).toEqual({ language: 'nl', text: 'AVG' })
		expect(draft.conditions).toEqual({ and: [own] })
		expect(ctx.selectionFields.map((f) => f.kind)).toEqual(['collection', 'language', 'text'])
	})

	it('saves the selection as conditions next to the builder\'s own, without a selection key', () => {
		const ctx = context(store({}))
		ctx.original = ctx.normalizeForDiff({ ...udemyCourse, conditions: [] })
		ctx.draft = ctx.normalizeForDiff({ ...udemyCourse, conditions: [] })
		ctx.draft.selection = { language: 'nl', text: 'AVG' }
		const payload = ctx.savePayload()
		expect(payload.conditions).toEqual(dutchAvg.conditions['udemy-business'])
		expect(payload).not.toHaveProperty('selection')
	})

	it('keeps a synchronization without declared fields exactly as before', () => {
		const ctx = context(store({}))
		const stored = { name: 'Plain', sourceConfig: {}, conditions: [{ '==': [{ var: 'a' }, 1] }] }
		ctx.original = ctx.normalizeForDiff(stored)
		ctx.draft = ctx.normalizeForDiff(stored)
		expect(ctx.selectionFields).toEqual([])
		expect(ctx.savePayload().conditions).toEqual([{ and: [{ '==': [{ var: 'a' }, 1] }] }])
	})
})
