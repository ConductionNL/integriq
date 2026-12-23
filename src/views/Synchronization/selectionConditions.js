/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * A synchronization's selection: the fields a synchronization declares in
 * `sourceConfig.selectionFields` (collection, language, text filter), turned
 * into JsonLogic `conditions` entries and read back out of them.
 *
 * The conditions are the only stored form of a selection (Ruben, 10 Dec 2026,
 * decision 6: the fields live on the synchronization form and write
 * `conditions`, which stay with the receiver when a set is shared). The
 * declaration only says where each field sits on the source's item, so the
 * same form works for every source whose items differ in shape.
 *
 * A declared field:
 *   { "kind": "language", "path": "locale.locale" }
 *       the first two letters of the value, compared with each given code
 *   { "kind": "text", "paths": ["title", "description"] }
 *       the text appears in any of the paths (capitals count)
 *   { "kind": "collection", "path": "tags" }
 *       the list (or text) at the path holds any of the given names
 *   { "kind": "collection", "path": "classifications", "itemPath": "name" }
 *       any item of the list at the path has one of the given names
 *
 * @spec openspec/changes/archive/2026-12-12-connectors-course-marketplace/specs/course-marketplace-connectors/spec.md#requirement-an-administrator-imports-a-selection-not-the-whole-catalogue-req-cmkt-002
 */

/** The field kinds a selection knows, in the order the form shows them. */
export const SELECTION_KINDS = ['collection', 'language', 'text']

/**
 * The usable selection fields a synchronization declares.
 *
 * @param {object|null|undefined} sourceConfig The synchronization's sourceConfig.
 * @return {Array<object>} The declared fields with a known kind and a path, form order.
 */
export function selectionFieldsOf(sourceConfig) {
	const declared = Array.isArray(sourceConfig?.selectionFields)
		? sourceConfig.selectionFields
		: []
	const usable = declared.filter(
		(field) =>
			SELECTION_KINDS.includes(field?.kind) && pathsOf(field).length > 0,
	)
	return SELECTION_KINDS.flatMap((kind) =>
		usable.filter((field) => field.kind === kind).slice(0, 1),
	)
}

/**
 * The item paths one field reads.
 *
 * @param {object} field A declared field.
 * @return {Array<string>} Its paths.
 */
function pathsOf(field) {
	const paths = field?.kind === 'text' ? field.paths : [field?.path]
	return (Array.isArray(paths) ? paths : []).filter(
		(path) => typeof path === 'string' && path !== '',
	)
}

/**
 * The values a form entry stands for: text as one value, the others as a
 * comma-separated list.
 *
 * @param {string} kind  The field kind.
 * @param {string} entry What the administrator typed.
 * @return {Array<string>} The values, empty when nothing usable was typed.
 */
export function valuesOf(kind, entry) {
	const text = typeof entry === 'string' ? entry.trim() : ''
	if (text === '') return []
	if (kind === 'text') return [text]
	const parts = text
		.split(',')
		.map((part) => part.trim())
		.filter((part) => part !== '')
	return kind === 'language' ? parts.map((part) => part.toLowerCase()) : parts
}

/**
 * The JsonLogic test of one value against one field.
 *
 * @param {object} field A declared field.
 * @param {string} value One value.
 * @return {Array<object>} One test per path the field reads.
 */
function testsFor(field, value) {
	if (field.kind === 'language') {
		return [{ '==': [{ substr: [{ var: [field.path, ''] }, 0, 2] }, value] }]
	}
	if (field.kind === 'text') {
		return pathsOf(field).map((path) => ({ in: [value, { var: [path, ''] }] }))
	}
	if (typeof field.itemPath === 'string' && field.itemPath !== '') {
		return [
			{
				some: [
					{ var: [field.path, []] },
					{ '==': [{ var: field.itemPath }, value] },
				],
			},
		]
	}
	return [{ in: [value, { var: [field.path, []] }] }]
}

/**
 * The conditions entry of one field: one test, or any of several.
 *
 * @param {object} field  A declared field.
 * @param {string} entry  What the administrator typed.
 * @return {object|null} The entry, null when the field is empty.
 */
function clauseFor(field, entry) {
	const tests = valuesOf(field.kind, entry).flatMap((value) =>
		testsFor(field, value),
	)
	if (tests.length === 0) return null
	return tests.length === 1 ? tests[0] : { or: tests }
}

/**
 * The conditions entries of a selection, one per filled field, in form order.
 *
 * @param {Array<object>} fields The declared fields (selectionFieldsOf).
 * @param {object}        values What was typed, by kind.
 * @return {Array<object>} JsonLogic entries for the `conditions` list.
 */
export function compileSelection(fields, values) {
	return (fields || [])
		.map((field) => clauseFor(field, values?.[field.kind]))
		.filter((clause) => clause !== null)
}

/**
 * The top-level entries of stored conditions: a list as it is, an `and`
 * group's members, anything else as one entry.
 *
 * @param {unknown} raw The stored conditions.
 * @return {Array<unknown>} The entries.
 */
function entriesOf(raw) {
	if (raw === null || raw === undefined || raw === '') return []
	if (typeof raw === 'string') {
		try {
			return entriesOf(JSON.parse(raw))
		} catch {
			return []
		}
	}
	if (Array.isArray(raw)) return raw
	if (
		typeof raw === 'object'
		&& Object.keys(raw).length === 1
		&& Array.isArray(raw.and)
	)
		return raw.and
	return [raw]
}

/**
 * The values one field's entry stands for, or null when the entry is not
 * exactly what this field would write.
 *
 * @param {object} field A declared field.
 * @param {unknown}      entry One stored conditions entry.
 * @return {string|null} The form text, null when it is not this field's.
 */
function entryOf(field, entry) {
	const tests = testsOf(entry)
	const perValue = field.kind === 'text' ? pathsOf(field).length : 1
	if (tests.length === 0 || tests.length % perValue !== 0) return null
	const values = []
	for (let index = 0; index < tests.length; index += perValue) {
		const value = valueIn(field, tests[index])
		if (value === null) return null
		values.push(value)
	}
	if (field.kind === 'text' && values.length !== 1) return null
	const text = field.kind === 'text' ? values[0] : values.join(', ')
	return same(compileSelection([field], { [field.kind]: text }), [entry])
		? text
		: null
}

/**
 * The tests an entry holds: the branches of a lone `or`, else the entry itself.
 *
 * @param {unknown} entry One stored conditions entry.
 * @return {Array} The tests.
 */
function testsOf(entry) {
	const isLoneOr =
		entry
		&& typeof entry === 'object'
		&& Object.keys(entry).length === 1
		&& Array.isArray(entry.or)
	return isLoneOr ? entry.or : [entry]
}

/**
 * The value one test compares with, read from where this field's tests put it.
 *
 * @param {object} field A declared field.
 * @param {unknown}      test  One JsonLogic test.
 * @return {string|null} The value, null when the test has another shape.
 */
function valueIn(field, test) {
	if (!test || typeof test !== 'object') return null
	let value
	if (field.kind === 'language') {
		value = test['==']?.[1]
	} else if (
		field.kind === 'collection'
		&& typeof field.itemPath === 'string'
		&& field.itemPath !== ''
	) {
		value = test.some?.[1]?.['==']?.[1]
	} else {
		value = test.in?.[0]
	}
	return typeof value === 'string' ? value : null
}

/**
 * Whether two JSON values are the same.
 *
 * @param {unknown} left  One value.
 * @param {unknown} right The other.
 * @return {boolean} True when they serialise alike.
 */
function same(left, right) {
	return JSON.stringify(left) === JSON.stringify(right)
}

/**
 * Read a selection back out of stored conditions: each declared field takes
 * the first top-level entry that is exactly what it would write; everything
 * else is left for the condition builder.
 *
 * @param {Array<object>} fields The declared fields (selectionFieldsOf).
 * @param {unknown}             raw    The stored conditions.
 * @return {{values: object, rest: Array<*>}} The form values by kind and the remaining entries.
 */
export function extractSelection(fields, raw) {
	const rest = [...entriesOf(raw)]
	const values = {}
	for (const field of fields || []) {
		const index = rest.findIndex((entry) => entryOf(field, entry) !== null)
		if (index === -1) continue
		values[field.kind] = entryOf(field, rest[index])
		rest.splice(index, 1)
	}
	return { values, rest }
}
