/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * A joined folder too large for the server's request limit is refused before
 * it is posted.
 *
 * @spec openspec/changes/integrations-as-flow-configuration/specs/configuration-export-import/spec.md#scenario-a-folder-too-large-to-post-is-refused-in-the-browser
 */

import { describe, expect, it } from 'vitest'
import { megabytes, postedSize, tooLargeToPost } from '@/configurationFolder.js'

const DOCUMENT = { components: { sources: { crm: { slug: 'crm', name: 'Café' } } } }

describe('postedSize', () => {
	it('counts the bytes of the posted body, multi-byte characters included', () => {
		const body = JSON.stringify({ document: DOCUMENT })
		expect(postedSize(DOCUMENT)).toBe(body.length + 1)
	})
})

describe('tooLargeToPost', () => {
	it('names the size and the limit when the body is larger than the limit', () => {
		const size = postedSize(DOCUMENT)
		expect(tooLargeToPost(DOCUMENT, size - 1)).toEqual({ size, limit: size - 1 })
	})

	it('lets a body of exactly the limit through', () => {
		expect(tooLargeToPost(DOCUMENT, postedSize(DOCUMENT))).toBeNull()
	})

	it('refuses nothing while the limit is unknown', () => {
		expect(tooLargeToPost(DOCUMENT, 0)).toBeNull()
		expect(tooLargeToPost(DOCUMENT, -1)).toBeNull()
		expect(tooLargeToPost(DOCUMENT, Number.NaN)).toBeNull()
		expect(tooLargeToPost(DOCUMENT, undefined)).toBeNull()
	})
})

describe('megabytes', () => {
	it('names a byte count in megabytes with one decimal', () => {
		expect(megabytes(8 * 1024 * 1024)).toBe('8.0 MB')
		expect(megabytes(1536 * 1024)).toBe('1.5 MB')
	})
})
