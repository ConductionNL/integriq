/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The synchronization form's selection (collection, language, text filter)
 * becomes `conditions` and is read back out of them unchanged, next to any
 * condition the builder holds. The conditions it writes for the seeded course
 * marketplace synchronizations are exactly the fixture CourseMarketplaceSetsTest
 * applies with the engine's JsonLogic.
 *
 * @spec openspec/changes/archive/2026-12-12-connectors-course-marketplace/specs/course-marketplace-connectors/spec.md#requirement-an-administrator-imports-a-selection-not-the-whole-catalogue-req-cmkt-002
 */

import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'
import {
	compileSelection,
	extractSelection,
	selectionFieldsOf,
	valuesOf,
} from '../../src/views/Synchronization/selectionConditions.js'

const root = resolve(__dirname, '../..')
const fragment = JSON.parse(
	readFileSync(
		resolve(root, 'lib/Settings/register.d/course-marketplace-connectors.json'),
		'utf8',
	),
)
const selections = JSON.parse(
	readFileSync(
		resolve(root, 'tests/fixtures/course-marketplace/selections.json'),
		'utf8',
	),
)

const synchronizations = fragment.components.objects.filter(
	(o) => o['@self'].schema === 'synchronization',
)
function courseSync(provider) {
	return synchronizations.find(
		(o) => o['@self'].slug === `course-marketplace-${provider}-course`,
	)
}

describe('selection fields', () => {
	it('every course marketplace synchronization declares collection, language and text', () => {
		expect(synchronizations).toHaveLength(9)
		for (const sync of synchronizations) {
			expect(selectionFieldsOf(sync.sourceConfig).map((f) => f.kind)).toEqual([
				'collection',
				'language',
				'text',
			])
		}
	})

	it('the three synchronizations of one provider declare the same fields', () => {
		for (const provider of ['go1', 'linkedin-learning', 'udemy-business']) {
			const declared = synchronizations
				.filter((o) => o.sourceId === `course-marketplace-${provider}`)
				.map((o) => JSON.stringify(o.sourceConfig.selectionFields))
			expect(new Set(declared).size).toBe(1)
		}
	})

	it('ignores unknown kinds, fields without a path and a second field of one kind', () => {
		const fields = selectionFieldsOf({
			selectionFields: [
				{ kind: 'text', paths: [] },
				{ kind: 'price', path: 'price' },
				{ kind: 'language', path: 'lang' },
				{ kind: 'language', path: 'other' },
				{ kind: 'text', paths: ['title'] },
			],
		})
		expect(fields).toEqual([
			{ kind: 'language', path: 'lang' },
			{ kind: 'text', paths: ['title'] },
		])
		expect(selectionFieldsOf(null)).toEqual([])
		expect(selectionFieldsOf({ selectionFields: 'x' })).toEqual([])
	})

	it('splits lists on commas, lowercases language codes and keeps text whole', () => {
		expect(valuesOf('language', ' NL, en ,')).toEqual(['nl', 'en'])
		expect(valuesOf('collection', 'Privacy, IT & Software')).toEqual([
			'Privacy',
			'IT & Software',
		])
		expect(valuesOf('text', ' AVG, BIO ')).toEqual(['AVG, BIO'])
		expect(valuesOf('text', '   ')).toEqual([])
	})
})

describe('selection to conditions', () => {
	for (const testCase of selections.cases) {
		it(`writes the fixture conditions for "${testCase.name}"`, () => {
			for (const provider of Object.keys(testCase.conditions)) {
				const fields = selectionFieldsOf(courseSync(provider).sourceConfig)
				expect(compileSelection(fields, testCase.values)).toEqual(
					testCase.conditions[provider],
				)
			}
		})

		it(`reads "${testCase.name}" back out of the conditions`, () => {
			for (const provider of Object.keys(testCase.conditions)) {
				const fields = selectionFieldsOf(courseSync(provider).sourceConfig)
				const written = compileSelection(fields, testCase.values)
				const { values, rest } = extractSelection(fields, written)
				expect(rest).toEqual([])
				expect(compileSelection(fields, values)).toEqual(written)
			}
		})
	}

	it('writes nothing for an empty selection', () => {
		const fields = selectionFieldsOf(courseSync('go1').sourceConfig)
		expect(compileSelection(fields, {})).toEqual([])
		expect(compileSelection(fields, { language: '', text: ' ' })).toEqual([])
	})

	it("leaves the builder's own conditions to the builder", () => {
		const fields = selectionFieldsOf(courseSync('go1').sourceConfig)
		const own = { and: [{ '==': [{ var: 'type' }, 'course'] }] }
		const stored = [
			own,
			...compileSelection(fields, { language: 'nl', text: 'AVG' }),
		]
		const { values, rest } = extractSelection(fields, stored)
		expect(values).toEqual({ language: 'nl', text: 'AVG' })
		expect(rest).toEqual([own])
	})

	it('reads a selection out of a stored and-group and out of JSON text', () => {
		const fields = selectionFieldsOf(courseSync('udemy-business').sourceConfig)
		const written = compileSelection(fields, { collection: 'Business' })
		expect(extractSelection(fields, { and: written }).values).toEqual({
			collection: 'Business',
		})
		expect(extractSelection(fields, JSON.stringify(written)).values).toEqual({
			collection: 'Business',
		})
		expect(extractSelection(fields, 'not json')).toEqual({
			values: {},
			rest: [],
		})
	})

	it('does not take a hand-written condition that only looks like a selection', () => {
		const fields = selectionFieldsOf(courseSync('go1').sourceConfig)
		const handWritten = { '==': [{ var: 'language' }, 'nl'] }
		const { values, rest } = extractSelection(fields, [handWritten])
		expect(values).toEqual({})
		expect(rest).toEqual([handWritten])
	})
})
