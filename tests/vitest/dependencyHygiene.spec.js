/*!
 * SPDX-FileCopyrightText: 2026 Conduction / Integriq Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The frontend declares no library it does not use, and takes lodash one
 * function at a time (openconnector-frontend-vue-rewrite, REQ-OCFE dead
 * dependencies): a chart or icon package in package.json needs an import
 * under src/, and no source file imports the whole of lodash.
 *
 * @spec openspec/specs/openconnector-frontend-vue-rewrite/spec.md
 */

import { readdirSync, readFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', '..')
const pkg = JSON.parse(readFileSync(join(ROOT, 'package.json'), 'utf8'))
const declared = Object.keys({
	...(pkg.dependencies || {}),
	...(pkg.devDependencies || {}),
})

/**
 * Every .js, .ts and .vue file under src/, with its text.
 *
 * @param {string} dir The directory to walk.
 * @return {Array<{path: string, text: string}>} The files.
 */
function sources(dir = join(ROOT, 'src')) {
	return readdirSync(dir, { withFileTypes: true }).flatMap((entry) => {
		const path = join(dir, entry.name)
		if (entry.isDirectory()) {
			return sources(path)
		}
		return /\.(js|ts|vue)$/.test(entry.name)
			? [{ path, text: readFileSync(path, 'utf8') }]
			: []
	})
}

const SRC = sources()

/**
 * The declared packages matching a test, each with whether src/ names it.
 *
 * @param {RegExp} pattern The package-name pattern.
 * @param {string} needle What a use under src/ contains.
 * @return {Array<{name: string, used: boolean}>} The packages.
 */
function declaredAndUsed(pattern, needle) {
	return declared
		.filter((name) => pattern.test(name))
		.map((name) => ({
			name,
			used: SRC.some((file) => file.text.includes(needle)),
		}))
}

describe('dependency hygiene', () => {
	it('declares a chart library only when src/ uses it', () => {
		const unused = declaredAndUsed(/apexcharts/, 'apexcharts').filter(
			(entry) => !entry.used,
		)
		expect(unused).toEqual([])
	})

	it('declares an @fortawesome package only when src/ uses it', () => {
		const unused = declaredAndUsed(/^@fortawesome\//, 'fortawesome').filter(
			(entry) => !entry.used,
		)
		expect(unused).toEqual([])
	})

	it('imports lodash per function, never the whole package', () => {
		const wholesale = SRC.filter((file) =>
			/from\s+['"]lodash['"]|require\(\s*['"]lodash['"]\s*\)/.test(file.text),
		).map((file) => file.path.slice(ROOT.length + 1))
		expect(wholesale).toEqual([])
	})

	it('reads real source files', () => {
		// Guards the walk itself: an empty list would pass every check above.
		expect(SRC.length).toBeGreaterThan(50)
		expect(SRC.some((file) => file.text.includes("from 'lodash/"))).toBe(true)
	})
})
