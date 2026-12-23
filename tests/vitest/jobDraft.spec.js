/*!
 * SPDX-FileCopyrightText: 2026 Conduction / Integriq Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Unit tests for the Jobs form helpers (src/modals/v2/jobDraft.js) and for the
 * cross-file consistency the Jobs form now depends on.
 *
 * Two reasons this suite carries more weight than usual:
 *
 *   1. `src/modals/v2/**` is silently unlinted — eslint.config.js intends to
 *      un-ignore it with `!src/modals/v2/**`, but `eslint src` prunes the
 *      `src/modals` directory before the negation can match. These tests are
 *      the only automated check over that code.
 *   2. The form's configuration is spread across three files on purpose (job
 *      schema fragment → field order + defaults, manifest → option list and
 *      layout groups, SFC → labels). That split is what makes the form
 *      declarative, but it also means a change in one file can silently
 *      contradict another. `FlowAction` going missing from the class picker
 *      while sitting in lib/Service/Job/ is exactly that failure, so the last
 *      describe block pins the three files against each other.
 */

import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { describe, expect, it, vi } from 'vitest'
import {
	coerceNumber,
	currentJobClass,
	dateValueFromStored,
	formatDateValue,
	groupFieldRuns,
	MOVED_JOB_CLASSES,
	needsSynchronizationPicker,
	readSynchronizationId,
	SYNCHRONIZATION_ACTION_CLASS,
	writeSynchronizationId,
} from '../../src/modals/v2/jobDraft.js'

const REPO_ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..')

describe('groupFieldRuns', () => {
	it('returns an empty list for anything that is not an array', () => {
		expect(groupFieldRuns(undefined)).toEqual([])
		expect(groupFieldRuns(null)).toEqual([])
		expect(groupFieldRuns('nope')).toEqual([])
	})

	it('emits one run per field, in order, when nothing is grouped', () => {
		const runs = groupFieldRuns([
			{ key: 'name' },
			{ key: 'description' },
			{ key: 'interval' },
		])
		expect(runs).toHaveLength(3)
		expect(runs.map((run) => run.fields[0].key)).toEqual([
			'name',
			'description',
			'interval',
		])
		expect(
			runs.every((run) => run.group === null && run.fields.length === 1),
		).toBe(true)
	})

	// @spec openspec/specs/endpoint-job-editor-ui/spec.md#scenario-order-and-grouping-are-declared-not-coded
	it('coalesces four consecutive same-group fields into a single run', () => {
		const runs = groupFieldRuns([
			{ key: 'interval' },
			{ key: 'timeSensitive', group: 'flags' },
			{ key: 'allowParallelRuns', group: 'flags' },
			{ key: 'isEnabled', group: 'flags' },
			{ key: 'singleRun', group: 'flags' },
			{ key: 'userId' },
		])
		expect(runs.map((run) => run.group)).toEqual([null, 'flags', null])
		expect(runs[1].fields.map((field) => field.key)).toEqual([
			'timeSensitive',
			'allowParallelRuns',
			'isEnabled',
			'singleRun',
		])
	})

	// @spec openspec/specs/endpoint-job-editor-ui/spec.md#scenario-order-and-grouping-are-declared-not-coded
	it('splits a non-contiguous group into separate runs rather than reordering', () => {
		// Consecutive-only is the contract: `order` stays the single source of
		// truth for sequence, so a split group must render as two visible runs
		// instead of silently teleporting a field back to its group.
		const runs = groupFieldRuns([
			{ key: 'timeSensitive', group: 'flags' },
			{ key: 'userId' },
			{ key: 'isEnabled', group: 'flags' },
		])
		expect(runs).toHaveLength(3)
		expect(runs.map((run) => run.fields[0].key)).toEqual([
			'timeSensitive',
			'userId',
			'isEnabled',
		])
	})

	it('does not merge two different adjacent groups', () => {
		const runs = groupFieldRuns([
			{ key: 'a', group: 'flags' },
			{ key: 'b', group: 'retention' },
		])
		expect(runs).toHaveLength(2)
	})

	it('treats an empty string or a non-string group as ungrouped', () => {
		const runs = groupFieldRuns([
			{ key: 'a', group: '' },
			{ key: 'b', group: 5 },
			{ key: 'c', group: null },
		])
		expect(runs).toHaveLength(3)
		expect(runs.every((run) => run.group === null)).toBe(true)
	})

	it('skips descriptors with no string key instead of breaking the v-for', () => {
		const runs = groupFieldRuns([
			{ key: 'name' },
			null,
			{},
			{ key: 42 },
			{ key: 'interval' },
		])
		expect(runs.map((run) => run.fields[0].key)).toEqual(['name', 'interval'])
	})

	it('emits unique keys, including when a group shares a field name', () => {
		const runs = groupFieldRuns([
			{ key: 'flags' },
			{ key: 'timeSensitive', group: 'flags' },
			{ key: 'isEnabled', group: 'flags' },
		])
		const keys = runs.map((run) => run.key)
		expect(new Set(keys).size).toBe(keys.length)
	})
})

describe('date round trip', () => {
	it('returns null for empty or unparseable input', () => {
		expect(dateValueFromStored(null)).toBeNull()
		expect(dateValueFromStored('')).toBeNull()
		expect(dateValueFromStored(undefined)).toBeNull()
		expect(dateValueFromStored('not a date')).toBeNull()
	})

	it('reads both the ISO and the space-separated persisted form as local time', () => {
		// The trailing Z is deliberately ignored — NcDateTimePickerNative is a
		// local-time control, and CnFormDialog's dateValueFor does the same.
		for (const raw of ['2026-10-15 14:30:00', '2026-10-15T14:30:00Z']) {
			const parsed = dateValueFromStored(raw)
			expect(parsed.getFullYear()).toBe(2026)
			expect(parsed.getMonth()).toBe(9)
			expect(parsed.getDate()).toBe(15)
			expect(parsed.getHours()).toBe(14)
			expect(parsed.getMinutes()).toBe(30)
		}
	})

	it('drops seconds — deliberately, to stay byte-identical to the library', () => {
		// CnFormDialog.normalizePersistedDates() has already applied this exact
		// lossy transform to formData before this form's slot renders. Parsing
		// seconds here would make an untouched field read as dirty on open, so
		// the loss is the correct behaviour, not an oversight.
		expect(dateValueFromStored('2026-10-15T14:30:45Z').getSeconds()).toBe(0)
	})

	it('serialises a date widget as a bare calendar date', () => {
		expect(formatDateValue('date', new Date(2026, 9, 15, 14, 30, 45))).toBe(
			'2026-10-15',
		)
	})

	it('serialises a datetime widget as RFC 3339 with seconds and an offset', () => {
		// The offset is mandatory: ajv-formats' `date-time` requires one and the
		// backend rejects a bare YYYY-MM-DDTHH:mm on save.
		const date = new Date(2026, 9, 15, 14, 30, 45)
		const serialised = formatDateValue('datetime', date)
		expect(serialised).toMatch(
			/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/,
		)
		expect(serialised.startsWith('2026-10-15T14:30:45')).toBe(true)

		// Compute the expected offset here rather than hardcoding one, so the
		// test passes in CI's UTC and on a developer machine in CEST alike.
		const offMin = -date.getTimezoneOffset()
		const sign = offMin >= 0 ? '+' : '-'
		const abs = Math.abs(offMin)
		const expected = `${sign}${String(Math.floor(abs / 60)).padStart(2, '0')}:${String(abs % 60).padStart(2, '0')}`
		expect(serialised.slice(-6)).toBe(expected)
	})

	it.each([
		[-120, '+02:00'],
		[0, '+00:00'],
		[300, '-05:00'],
		[-330, '+05:30'],
	])('writes a timezone %i minutes behind UTC as %s', (behind, expected) => {
		const date = new Date(2026, 9, 15, 14, 30, 45)
		vi.spyOn(date, 'getTimezoneOffset').mockReturnValue(behind)
		expect(formatDateValue('datetime', date).slice(-6)).toBe(expected)
	})

	it('round-trips to the same local minute', () => {
		const date = new Date(2026, 2, 29, 8, 5, 0)
		const back = dateValueFromStored(formatDateValue('datetime', date))
		expect(back.getFullYear()).toBe(date.getFullYear())
		expect(back.getMonth()).toBe(date.getMonth())
		expect(back.getDate()).toBe(date.getDate())
		expect(back.getHours()).toBe(date.getHours())
		expect(back.getMinutes()).toBe(date.getMinutes())
	})
})

describe('coerceNumber', () => {
	it('maps empty-ish input to null', () => {
		expect(coerceNumber('')).toBeNull()
		expect(coerceNumber(null)).toBeNull()
		expect(coerceNumber(undefined)).toBeNull()
	})

	it('returns a number, not the input string', () => {
		expect(coerceNumber('3600')).toBe(3600)
		expect(typeof coerceNumber('3600')).toBe('number')
	})

	it('preserves zero', () => {
		// A falsy check here would eat a legitimate 0.
		expect(coerceNumber('0')).toBe(0)
	})

	it('never yields NaN', () => {
		// NaN survives assignment and only degrades to null at JSON.stringify
		// time, so it would sit in formData and defeat min/max validation.
		expect(coerceNumber('abc')).toBeNull()
		expect(Number.isNaN(coerceNumber('abc'))).toBe(false)
	})
})

describe('synchronization argument round trip', () => {
	it('reads nothing out of a non-object or empty arguments value', () => {
		expect(readSynchronizationId(null)).toBeNull()
		expect(readSynchronizationId('a string')).toBeNull()
		expect(readSynchronizationId([])).toBeNull()
		expect(readSynchronizationId({})).toBeNull()
		expect(readSynchronizationId({ synchronizationId: '' })).toBeNull()
	})

	it('stringifies the id so it matches the picker option ids', () => {
		expect(readSynchronizationId({ synchronizationId: 42 })).toBe('42')
	})

	it('does not mutate the arguments object it is given', () => {
		// CnFormDialog tracks dirtiness against the item it cloned, so mutating
		// in place would change both sides of that comparison and lose the edit.
		const args = { foo: 'bar' }
		const snapshot = { ...args }
		const next = writeSynchronizationId(args, 'abc')
		expect(args).toEqual(snapshot)
		expect(next).not.toBe(args)
	})

	it('preserves unrelated arguments', () => {
		expect(writeSynchronizationId({ foo: 'bar' }, 'abc')).toEqual({
			foo: 'bar',
			synchronizationId: 'abc',
		})
	})

	it('removes the key when cleared, rather than storing null', () => {
		expect(
			writeSynchronizationId({ foo: 'bar', synchronizationId: 'x' }, null),
		).toEqual({ foo: 'bar' })
	})

	it('replaces a non-object arguments value with a fresh object', () => {
		for (const garbage of ['garbage', [], null, 7]) {
			expect(writeSynchronizationId(garbage, 'abc')).toEqual({
				synchronizationId: 'abc',
			})
		}
	})
})

describe('moved job class names', () => {
	const OLD_SYNCHRONIZATION = 'OCA\\Integriq\\Action\\SynchronizationAction'
	const OLD_FLOW = 'OCA\\Integriq\\Action\\FlowAction'

	it('reads an old action name as its current name', () => {
		expect(currentJobClass(OLD_SYNCHRONIZATION)).toBe(
			SYNCHRONIZATION_ACTION_CLASS,
		)
		expect(currentJobClass(OLD_FLOW)).toBe(
			'OCA\\Integriq\\Service\\Job\\FlowAction',
		)
	})

	it('leaves current, unknown and empty names as they are', () => {
		expect(currentJobClass(SYNCHRONIZATION_ACTION_CLASS)).toBe(
			SYNCHRONIZATION_ACTION_CLASS,
		)
		expect(currentJobClass('OCA\\Custom\\Action\\Other')).toBe(
			'OCA\\Custom\\Action\\Other',
		)
		expect(currentJobClass(undefined)).toBe(undefined)
		expect(currentJobClass('')).toBe('')
	})

	it('offers the synchronization picker for a synchronization job under either name', () => {
		expect(needsSynchronizationPicker(SYNCHRONIZATION_ACTION_CLASS)).toBe(true)
		expect(needsSynchronizationPicker(OLD_SYNCHRONIZATION)).toBe(true)
	})

	it('offers no synchronization picker for any other job', () => {
		expect(needsSynchronizationPicker(OLD_FLOW)).toBe(false)
		expect(
			needsSynchronizationPicker('OCA\\Integriq\\Service\\Job\\FlowAction'),
		).toBe(false)
		expect(needsSynchronizationPicker(undefined)).toBe(false)
		expect(needsSynchronizationPicker('')).toBe(false)
	})

	it('lets the form decide the picker through the name-aware helper', () => {
		// Read as text, like the label check above: vitest runs this spec
		// without mounting the SFC.
		const sfc = fs.readFileSync(
			path.join(REPO_ROOT, 'src/modals/v2/JobFormFields.vue'),
			'utf8',
		)
		expect(sfc).toMatch(
			/needsSynchronizationPicker\(\) \{\s*return needsSynchronizationPicker\(this\.formData\?\.jobClass\)\s*\}/,
		)
	})

	it('maps the same old action names as lib/Service/Job/MovedJobClasses.php', () => {
		// The PHP map is the authority; a moved action missing here would open
		// an old-name job with the wrong form again.
		const php = fs.readFileSync(
			path.join(REPO_ROOT, 'lib/Service/Job/MovedJobClasses.php'),
			'utf8',
		)
		const namespace = php.match(/^namespace ([^;]+);/m)[1]
		const imports = Object.fromEntries(
			[...php.matchAll(/^use ([^;]+\\(\w+));/gm)].map((m) => [m[2], m[1]]),
		)
		const fromPhp = {}
		for (const m of php.matchAll(/'(OCA\\[^']+)' => (\w+)::class,/g)) {
			if (m[1].startsWith('OCA\\Integriq\\Action\\')) {
				fromPhp[m[1]] = imports[m[2]] ?? `${namespace}\\${m[2]}`
			}
		}
		expect(Object.keys(fromPhp).length).toBeGreaterThan(0)
		expect(MOVED_JOB_CLASSES).toEqual(fromPhp)
	})
})
