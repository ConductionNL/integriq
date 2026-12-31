/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * A package folder is joined in the browser exactly as the server's
 * ConfigurationDirectoryCodec::join() joins it.
 *
 * @spec openspec/changes/integrations-as-flow-configuration/specs/configuration-export-import/spec.md#requirement-a-package-folder-of-any-size-imports-from-the-browser
 */

import { describe, expect, it } from 'vitest'
import { joinFolder, listedPath, packageFiles } from '@/configurationFolder.js'

/**
 * A chosen folder file with text content, under its path in the folder.
 *
 * @param {string} path the path in the chosen folder
 * @param {string} text the content
 * @return {object} a File-like value
 */
function file(path, text) {
	return {
		name: path.split('/').pop(),
		webkitRelativePath: path,
		text: () => Promise.resolve(text),
	}
}

const INDEX = 'pkg/integriq-configuration.json'

describe('joinFolder', () => {
	it('keys each listed entity by its slug, or by its file name without one', async () => {
		const joined = await joinFolder([
			file(
				INDEX,
				JSON.stringify({
					files: {
						sources: ['sources/a.json', 'sources/b.json'],
						flows: [],
					},
				}),
			),
			file('pkg/sources/a.json', '{"slug":"alpha"}'),
			file('pkg/sources/b.json', '{"location":"x"}'),
		])

		expect(joined.components.sources).toEqual({
			alpha: { slug: 'alpha' },
			b: { location: 'x' },
		})
		expect(joined.components.flows).toEqual({})
	})

	it('leaves flows out when the index does not list them', async () => {
		const joined = await joinFolder([file(INDEX, '{"files":{}}')])

		expect(Object.keys(joined.components)).toEqual([
			'sources',
			'mappings',
			'rules',
			'endpoints',
			'synchronizations',
			'jobs',
		])
	})

	it("ignores files outside the index file's folder", () => {
		const own = packageFiles([
			file('outer/notes.json', '{}'),
			file('outer/pkg/integriq-configuration.json', '{}'),
			file('outer/pkg/sources/a.json', '{}'),
		])

		expect([...own.keys()]).toEqual([
			'integriq-configuration.json',
			'sources/a.json',
		])
	})

	it('refuses a listed file that is missing', async () => {
		await expect(
			joinFolder([file(INDEX, '{"files":{"sources":["sources/a.json"]}}')]),
		).rejects.toThrow(
			'The index lists sources/a.json, which is not in the directory.',
		)
	})

	it('refuses a listed path outside its component folder', () => {
		expect(() => listedPath('sources', '../secrets.json')).toThrow(
			'outside sources/<name>.json',
		)
		expect(() => listedPath('sources', 'mappings/a.json')).toThrow(
			'outside sources/<name>.json',
		)
		expect(listedPath('sources', 'sources/a-1.json')).toBe('sources/a-1.json')
	})

	it('refuses a file that is not a JSON object', async () => {
		await expect(
			joinFolder([
				file(INDEX, '{"files":{"sources":["sources/a.json"]}}'),
				file('pkg/sources/a.json', 'not json'),
			]),
		).rejects.toThrow('sources/a.json is not valid JSON.')
	})
})
