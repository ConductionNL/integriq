// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2026 Conduction B.V.

/**
 * Shared helpers for the bespoke per-action-type form SFCs under
 * src/views/Rule/actionForms. Each form receives a `value` prop (the
 * slice of `configuration[<type>]`) and emits `update:value` with the
 * next slice; RuleActionConfig wraps that back into the full
 * configuration blob.
 *
 * Picker helpers (`fetchOpenRegisterCollection`) follow the pattern
 * established by RuleActionConfig.vue's `fetchSynchronizations` — load
 * once on demand, no Vuex, no global cache.
 */

import axios from '@nextcloud/axios'
import { generateUrl } from '@nextcloud/router'

/**
 * The rows of an OpenRegister list response, `{ results: [] }` or a bare
 * array; anything else gives no rows.
 *
 * @param {unknown} data The response body.
 * @return {Array<object>} The rows.
 */
function rowsOf(data) {
	if (Array.isArray(data?.results)) {
		return data.results
	}
	return Array.isArray(data) ? data : []
}

/**
 * The NcSelect option for one OpenRegister object.
 *
 * @param {object} row The object.
 * @return {{ id: string, label: string, raw: object }} The option.
 */
function optionOf(row) {
	return {
		id: String(row.id || row.uuid),
		label: row.name || row.title || row.id || '(unnamed)',
		raw: row,
	}
}

/**
 * Request one page of an OpenRegister collection.
 *
 * @param {string} path The `register/schema` path.
 * @param {number} limit Max rows to load.
 * @return {Promise<object>} The axios response.
 */
function requestCollection(path, limit) {
	return axios.get(
		generateUrl(`/apps/openregister/api/objects/${path}`),
		// `_limit`, not `limit`. OpenRegister's object API treats every
		// UNPREFIXED query parameter as a PROPERTY FILTER, so `limit=500`
		// asked for objects whose `limit` property equals 500 and got
		// `total: 0` back under HTTP 200: an empty picker that looks
		// exactly like an empty register. Control params take the
		// underscore. This is the one place this is explained; other
		// pickers point here.
		{ params: { _limit: limit } },
	)
}

/**
 * Fetch a paginated list of OpenRegister objects for picker
 * components. Tolerates both `{ results: [] }` and bare arrays.
 *
 * @param {string} schema  OpenRegister schema slug (e.g. 'synchronization').
 * @param {string} register Register slug (defaults to 'integriq').
 * @param {number} limit   Max rows to load (default 500).
 * @return {Promise<Array<{ id: string, label: string, raw: object }>>}
 *   Resolved options ready for NcSelect.
 */
export async function fetchOpenRegisterCollection(
	schema,
	register = 'integriq',
	limit = 500,
) {
	try {
		const response = await requestCollection(`${register}/${schema}`, limit)
		return rowsOf(response.data).map(optionOf)
	} catch (err) {
		// eslint-disable-next-line no-console
		console.warn(`[actionForms] fetch ${register}/${schema} failed`, err)
		return []
	}
}

/**
 * Fetch the flows OpenRegister's engine can run, for a flow picker.
 *
 * Integriq's own step-list runner is retired, so a flow is always an
 * OpenRegister flow, addressed by its uuid (retire-integriq-flow-schema 3.2).
 *
 * @param {number} limit Max rows to load (OpenRegister caps it at 200).
 * @return {Promise<Array<{ id: string, label: string, raw: object }>>}
 *   Resolved options ready for NcSelect.
 * @spec openspec/changes/archive/2026-12-07-retire-integriq-flow-schema/tasks.md#3-retire-the-runner
 */
export async function fetchEngineFlows(limit = 200) {
	try {
		const response = await axios.get(
			generateUrl('/apps/openregister/api/flows'),
			{ params: { limit } },
		)
		return rowsOf(response.data)
			.filter((row) => row?.uuid)
			.map((row) => ({
				id: String(row.uuid),
				label: row.name || row.title || String(row.uuid),
				raw: row,
			}))
	} catch (err) {
		// eslint-disable-next-line no-console
		console.warn('[actionForms] fetch OpenRegister flows failed', err)
		return []
	}
}

/**
 * Mixin-like default behaviour: every action form uses the same
 * `value` ↔ `update:value` contract, so we centralise the props
 * declaration and the patch helper here. Components spread this into
 * their `props` / `methods` to stay terse.
 */
export const valueProp = {
	value: { type: Object, default: () => ({}) },
}

/**
 * Patch-helper factory — returns a closure that, when called from a
 * Vue component as `this.patch('field', newValue)`, emits an updated
 * copy of the form's `value` with that key/value pair applied.
 *
 * The returned function takes:
 *   - key  {string} Field name within the action's config slot.
 *   - next {*}      New value to write at that key.
 *
 * @return {Function} The patch closure to be installed on a component.
 */
export function patchMethod() {
	return function patch(key, next) {
		const base = this.value && typeof this.value === 'object' ? this.value : {}
		const merged = { ...base, [key]: next }
		this.$emit('update:value', merged)
	}
}
