/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The subscriptions page is a manifest index over the subscriber endpoints,
 * not a bespoke component. If it drifts back to the object API, a create or
 * delete stops registering the abonnement at the remote Notificaties API.
 *
 * Spec coverage: openspec/specs/notificaties-api-subscriber/spec.md
 */

import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'

const root = join(__dirname, '..', '..')
const manifest = JSON.parse(readFileSync(join(root, 'src/manifest.json'), 'utf8'))
const page = manifest.pages.find(
	(candidate) => candidate.id === 'NotificatiesAbonnementen',
)
const BASE = '/apps/integriq/api/notificaties/abonnementen'

describe('notificaties abonnementen manifest page', () => {
	it('is an index page over the subscriber endpoints', () => {
		expect(page.type).toBe('index')
		expect(page.route).toBe('/notificaties/abonnementen')
		expect(page.component).toBeUndefined()
		expect(page.config.entitySource).toBe('endpoint')
		expect(page.config.sourceConfig.url).toBe(BASE)
		expect(page.config.sourceConfig.deleteEndpoint).toBe(`${BASE}/{id}`)
	})

	it('saves through the subscriber endpoint with PUT for an update', () => {
		const save = page.config.saveEndpoint

		expect(save.create).toBe(BASE)
		expect(save.update).toBe(`${BASE}/{id}`)
		expect(save.updateMethod).toBe('PUT')
		expect(save.fields).toContain('channelNames')
		expect(save.fields).not.toContain('kanalen')
	})

	it('edits channel names as tags and requires a name, a source and a kanaal', () => {
		const fields = Object.fromEntries(
			page.config.form.fields.map((field) => [field.key, field]),
		)

		expect(fields.channelNames.widget).toBe('tags')
		expect(fields.channelNames.required).toBe(true)
		expect(fields.name.required).toBe(true)
		expect(fields.sourceId.optionsFrom.schema).toBe('source')
	})
})
