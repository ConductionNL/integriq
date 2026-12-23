/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * An environment added on a Source's page is created through integriq's own
 * POST /api/environments, which refuses a sourceRef that does not resolve.
 * OpenRegister's generic object route skips that check for an admin
 * (reference_validation_admin_bypass), and the environment schema is
 * admin-only, so the generic route saved a dangling sourceRef (#2174 row
 * plt-environments).
 *
 * @spec openspec/specs/environments-and-promotion/spec.md#scenario-an-environment-created-from-the-source-page-is-checked-like-one-created-through-the-api
 */

import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'

const root = join(__dirname, '..', '..')
const page = JSON.parse(
	readFileSync(join(root, 'src/manifest.json'), 'utf8'),
).pages.find((p) => p.id === 'SourceDetail')
const widget = page.config.widgets.find((w) => w.id === 'src-environments')
const routes = readFileSync(join(root, 'appinfo/routes.php'), 'utf8')

describe('environments on the source page', () => {
	it('creates through the checked environment endpoint', () => {
		expect(widget.content.allowCreate).toBe(true)
		expect(widget.content.createEndpoint).toEqual({
			url: '/apps/integriq/api/environments',
		})
		expect(routes).toMatch(
			/'name' => 'environment#create', 'url' => '\/api\/environments', 'verb' => 'POST'/,
		)
	})

	it('takes the sourceRef from this source, not from the form', () => {
		expect(widget.content.filter).toEqual({ sourceRef: '@objectId' })
		expect(widget.content.formExcludeFields).toContain('sourceRef')
	})
})
