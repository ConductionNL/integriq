/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The browser join of the shared package fixture gives the same document as
 * the server join: tests/Unit/Command/Integration/ConfigurationDirectoryCodecParityTest.php
 * holds ConfigurationDirectoryCodec::join() to the same joined.json.
 *
 * @spec openspec/changes/integrations-as-flow-configuration/specs/configuration-export-import/spec.md#scenario-one-fixture-pins-both-joins
 */

import { readdirSync, readFileSync, statSync } from 'node:fs'
import { join, relative } from 'node:path'
import { describe, expect, it } from 'vitest'
import { joinFolder } from '@/configurationFolder.js'

const FIXTURE = join(__dirname, '..', 'fixtures', 'configuration-package')

/**
 * Every file below a folder, as the browser hands a chosen folder over.
 *
 * @param {string} folder the folder on disk
 * @return {object[]} File-like values with their path inside the chosen folder
 */
function chosenFolder(folder) {
	const walk = (dir) =>
		readdirSync(dir).flatMap((name) => {
			const path = join(dir, name)
			return statSync(path).isDirectory() ? walk(path) : [path]
		})
	return walk(folder).map((path) => ({
		name: path.split('/').pop(),
		webkitRelativePath: `package/${relative(folder, path)}`,
		text: () => Promise.resolve(readFileSync(path, 'utf8')),
	}))
}

describe('the browser and the server join a package folder alike', () => {
	it('joins the shared fixture into joined.json, key for key and in order', async () => {
		const expected = JSON.parse(
			readFileSync(join(FIXTURE, 'joined.json'), 'utf8'),
		)

		const joined = await joinFolder(chosenFolder(join(FIXTURE, 'package')))

		expect(joined).toEqual(expected)
		expect(JSON.stringify(joined)).toBe(JSON.stringify(expected))
	})
})
