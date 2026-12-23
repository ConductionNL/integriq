/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Every walkthrough step points at something the merged menu still has.
 *
 * The getting-started tour named a Traces menu entry after Traces had left the
 * menu, and nothing failed: CnWalkthrough just fell back to a centred card. This
 * test builds the manifest the way src/main.js does (base, every manifest.d
 * fragment, menu-layout.json) and checks each step's target and route against it,
 * so a menu change cannot silently break the tour again.
 */

import { buildManifest } from '@conduction/nextcloud-vue/src/utils/buildManifest.js'
import { readdirSync, readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'

const root = join(__dirname, '..', '..')
const read = (rel) => JSON.parse(readFileSync(join(root, rel), 'utf8'))

const fragments = readdirSync(join(root, 'src/manifest.d'))
	.filter((file) => file.endsWith('.json'))
	.sort()
	.map((file) => read(`src/manifest.d/${file}`))
const manifest = buildManifest(
	read('src/manifest.json'),
	fragments,
	read('src/menu-layout.json'),
)

const menuEntries = []
function walk(items, parent) {
	for (const item of items || []) {
		menuEntries.push({ ...item, parent })
		walk(item.children, item)
	}
}
walk(manifest.menu, null)

const menuById = new Map(menuEntries.map((entry) => [entry.id, entry]))
const pageIds = new Set(manifest.pages.map((page) => page.id))
const steps = manifest.walkthrough.tours.flatMap((tour) =>
	tour.steps.map((step) => ({ tour: tour.id, ...step })),
)

describe('walkthrough targets', () => {
	it('has steps to check', () => {
		expect(steps.length).toBeGreaterThan(0)
	})

	it.each(
		steps
			.filter((step) => step.target?.kind === 'nav-item')
			.map((step) => [step.id, step]),
	)('step %s points at a menu entry that exists', (_id, step) => {
		expect(
			menuById.has(step.target.ref),
			`menu has no entry "${step.target.ref}"`,
		).toBe(true)
	})

	it.each(
		steps
			.filter((step) => step.target?.kind === 'page')
			.map((step) => [step.id, step]),
	)('step %s points at a page that exists', (_id, step) => {
		expect(pageIds.has(step.target.ref), `no page "${step.target.ref}"`).toBe(
			true,
		)
	})

	it.each(
		steps
			.filter((step) => step.target?.ref?.startsWith('cn-nav-entry-'))
			.map((step) => [step.id, step]),
	)('step %s highlights a menu entry that exists', (_id, step) => {
		const id = step.target.ref.slice('cn-nav-entry-'.length)
		expect(menuById.has(id), `menu has no entry "${id}"`).toBe(true)
	})

	it.each(
		steps
			.filter((step) => step.advanceOn?.type === 'route-match')
			.map((step) => [step.id, step]),
	)('step %s advances on a route the app has', (_id, step) => {
		expect(
			pageIds.has(step.advanceOn.route),
			`no page "${step.advanceOn.route}"`,
		).toBe(true)
	})

	it.each(
		steps
			.filter((step) => step.target?.kind === 'nav-item' && step.task)
			.map((step) => [step.id, step]),
	)('step %s names the menu group its entry sits in', (_id, step) => {
		const entry = menuById.get(step.target.ref)
		if (entry?.parent) {
			expect(step.task).toContain(`under ${entry.parent.label}`)
		}
	})
})
