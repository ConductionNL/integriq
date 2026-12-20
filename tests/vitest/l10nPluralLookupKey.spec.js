/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The l10n CI gate (tests/l10n/check-l10n.js) must require an n() call's
 * lookup key.
 *
 * @nextcloud/l10n 3 translatePlural reads an n() call's forms only from
 * `_<singular>_::_<plural>_`. A catalogue holding the forms array under the bare
 * singular alone renders English in every locale, and the gate used to call that
 * complete (integriq#4405 found seven such plurals). Each case runs the real
 * gate against a throwaway app directory: src/ with one n() call, l10n/en.js
 * plus en.json.
 */

import { spawnSync } from 'node:child_process'
import fs from 'node:fs'
import { createRequire } from 'node:module'
import os from 'node:os'
import path from 'node:path'
import { afterEach, describe, expect, it } from 'vitest'

const require = createRequire(import.meta.url)
const { serializeJs } = require('../../scripts/lib/l10n.js')

const REPO = path.resolve(__dirname, '../..')
const GATE = path.join(REPO, 'tests/l10n/check-l10n.js')
const SINGULAR = '%n apple picked'
const PLURAL = '%n apples picked'
const LOOKUP = `_${SINGULAR}_::_${PLURAL}_`
const FORMS = [SINGULAR, PLURAL]

const dirs = []

/**
 * Build a throwaway app with one n() call and the given en catalogue.
 *
 * @param {Record<string, string|string[]>} translations en catalogue entries
 * @return {string} the app directory
 */
function makeApp(translations) {
	const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'l10n-plural-'))
	dirs.push(dir)
	fs.mkdirSync(path.join(dir, 'src'))
	fs.mkdirSync(path.join(dir, 'l10n'))
	fs.writeFileSync(
		path.join(dir, 'src', 'Picker.js'),
		`export const label = (c) => n('integriq', '${SINGULAR}', '${PLURAL}', c)\n`,
	)
	const pluralForm = 'nplurals=2; plural=(n != 1);'
	fs.writeFileSync(
		path.join(dir, 'l10n', 'en.js'),
		serializeJs({ app: 'integriq', translations, pluralForm }),
	)
	fs.writeFileSync(
		path.join(dir, 'l10n', 'en.json'),
		JSON.stringify({ translations, pluralForm }, null, 4) + '\n',
	)
	return dir
}

/**
 * Run a script with the app directory as its working directory.
 *
 * @param {string} script absolute script path
 * @param {string} dir app directory
 * @param {string[]} args extra arguments
 * @return {import('node:child_process').SpawnSyncReturns<string>} the run
 */
function run(script, dir, args = []) {
	return spawnSync(process.execPath, [script, ...args], {
		cwd: dir,
		encoding: 'utf8',
	})
}

afterEach(() => {
	while (dirs.length) fs.rmSync(dirs.pop(), { recursive: true, force: true })
})

describe('test:l10n gate and n() lookup keys', () => {
	it('fails when the forms sit only under the bare singular', () => {
		const dir = makeApp({ [SINGULAR]: FORMS })
		const res = run(GATE, dir)
		expect(res.status).toBe(1)
		expect(res.stderr).toContain(JSON.stringify(LOOKUP))
	})

	it('passes when the lookup key holds the forms', () => {
		const dir = makeApp({ [SINGULAR]: FORMS, [LOOKUP]: FORMS })
		const res = run(GATE, dir)
		expect(res.status).toBe(0)
	})

	it('--write emits the lookup key with the forms array', () => {
		const dir = makeApp({})
		expect(run(GATE, dir, ['--write']).status).toBe(0)
		const written = JSON.parse(
			fs.readFileSync(path.join(dir, 'l10n', 'en.json'), 'utf8'),
		).translations
		expect(written[LOOKUP]).toEqual(FORMS)
		expect(written[SINGULAR]).toEqual(FORMS)
		expect(Object.hasOwn(written, PLURAL)).toBe(false)
	})
})
