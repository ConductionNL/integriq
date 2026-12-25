/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * connectors-course-marketplace on a live instance: the three provider sets
 * imported, a demo deployment per provider, and a marketplace run that stops
 * before it fetches anything while its deployment is not set (REQ-CMKT-001).
 *
 * WHAT THIS ASSERTS THAT PHPUNIT CANNOT
 * -------------------------------------
 * `CourseMarketplaceSetsTest`, `RunPrerequisiteGuardTest` and
 * `SynchronizationServiceRunPrerequisiteTest` run the sets and the guard over
 * the fragment's JSON. Only an instance shows that the register import really
 * created the sources, mappings and synchronizations, and that the run route,
 * with the real engine and the real store, refuses a run whose deployment id is
 * empty and says in its log what to set.
 *
 * It also fills the selection (Languages, Text filter) on the synchronization
 * form, opened from a flow's synchronization step, and reads back that the
 * synchronization stored exactly the conditions `CourseMarketplaceSetsTest`
 * runs through the engine (fixture selections.json, REQ-CMKT-002). The
 * synchronization's conditions are put back and the flow deleted afterwards.
 *
 * WHAT IT DOES NOT COVER, AND WHY. A run that imports courses needs a provider
 * catalogue the instance can reach. There is no mock catalogue source yet
 * (Task 6's mock source), and the real providers need contracts, so the
 * selection and retirement runs stay with PHPUnit
 * (`CourseMarketplaceSetsTest`, `SynchronizationServiceRetireValuesTest`).
 *
 * Read-only apart from the refused run: the run is answered before any fetch
 * or write, so there is nothing to clean up.
 *
 * @spec openspec/changes/archive/2026-12-12-connectors-course-marketplace/specs/course-marketplace-connectors/spec.md#requirement-a-providers-catalogue-arrives-in-learniq-as-draft-courses-that-launch-through-lti-req-cmkt-001
 */

import type { APIRequestContext } from '@playwright/test'

import { expect, test } from '@playwright/test'
import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { gotoAppRoute } from './support/appRoot.ts'
import { withRequestToken } from './support/requestToken.ts'

/** OpenRegister's objects in integriq's register. */
const OBJECTS = '/index.php/apps/openregister/api/objects/integriq'

/** OpenRegister's API. */
const OR = '/index.php/apps/openregister/api'

/** The selections the form writes, as the engine tests run them. */
const SELECTIONS = JSON.parse(
	readFileSync(
		join(__dirname, '..', 'fixtures', 'course-marketplace', 'selections.json'),
		'utf8',
	),
)

/** The three providers, by the slug their set shares. */
const PROVIDERS = ['go1', 'linkedin-learning', 'udemy-business']

/**
 * The objects of one schema, by slug.
 *
 * @param request The admin's request context.
 * @param schema  The schema.
 * @return The objects keyed by their slug.
 */
async function bySlug(
	request: APIRequestContext,
	schema: string,
): Promise<Record<string, any>> {
	const res = await request.get(`${OBJECTS}/${schema}?_limit=500`, {
		headers: { Accept: 'application/json' },
	})
	expect(res.ok(), `list ${schema} -> ${res.status()}`).toBe(true)
	const body = await res.json()
	const rows: any[] = Array.isArray(body) ? body : (body.results ?? [])
	const out: Record<string, any> = {}
	for (const row of rows) {
		const slug = String(row?.slug ?? row?.['@self']?.slug ?? '')
		if (slug !== '') {
			out[slug] = row
		}
	}
	return out
}

/**
 * The OpenRegister id of an object.
 *
 * @param row The object.
 * @return Its id.
 */
function idOf(row: any): string {
	return String(row?.id ?? row?.['@self']?.id ?? row?.uuid ?? '')
}

test.describe('Course marketplace connectors', () => {
	test('each provider ships a source, three mappings and three synchronizations', async ({
		request,
	}) => {
		const sources = await bySlug(request, 'source')
		const mappings = await bySlug(request, 'mapping')
		const synchronizations = await bySlug(request, 'synchronization')

		for (const provider of PROVIDERS) {
			const base = `course-marketplace-${provider}`
			expect(sources[base], `the ${provider} source is imported`).toBeTruthy()
			for (const part of ['course', 'lesson', 'placement']) {
				expect(
					mappings[`${base}-${part}`],
					`the ${provider} ${part} mapping is imported`,
				).toBeTruthy()
				expect(
					synchronizations[`${base}-${part}`],
					`the ${provider} ${part} synchronization is imported`,
				).toBeTruthy()
			}
		}
	})

	test('the demo data carries one deployment per provider, each on its own tool', async ({
		request,
	}) => {
		const deployments = await bySlug(request, 'lti_deployment')
		test.skip(
			deployments['lti-deployment-course-marketplace-go1'] === undefined,
			'the demo data (integriq_mock_register.json) is not loaded on this instance',
		)
		const tools = await bySlug(request, 'lti_tool')
		const toolIds = new Set<string>()
		for (const provider of PROVIDERS) {
			expect(
				deployments[`lti-deployment-course-marketplace-${provider}`],
				`a ${provider} deployment`,
			).toBeTruthy()
			const tool = tools[`lti-tool-course-marketplace-${provider}`]
			expect(tool, `a ${provider} tool`).toBeTruthy()
			toolIds.add(idOf(tool))
		}
		expect(toolIds.size, 'three different tools').toBe(3)
	})

	// @e2e course-marketplace-connectors::no-deployment-no-run
	test('a run without its deployment stops before fetching and says what to set', async ({
		request,
	}) => {
		const mapping = (await bySlug(request, 'mapping'))[
			'course-marketplace-udemy-business-placement'
		]
		expect(
			mapping,
			'the Udemy Business placement mapping is imported',
		).toBeTruthy()
		test.skip(
			String(mapping?.mapping?.openconnectorDeploymentId ?? '').trim() !== '',
			'this instance has the Udemy Business deployment set, so the run would call the provider',
		)

		const synchronization = (await bySlug(request, 'synchronization'))[
			'course-marketplace-udemy-business-course'
		]
		const run = await request.post(
			`/index.php/apps/integriq/api/synchronizations/${idOf(synchronization)}/run`,
			{
				headers: {
					...(await withRequestToken(request)),
					'Content-Type': 'application/json',
					'OCS-APIRequest': 'true',
				},
				data: {},
			},
		)
		const text = await run.text()
		expect(run.status(), text).toBeLessThan(500)
		expect(text, 'the answer names what to set').toContain(
			'openconnectorDeploymentId',
		)
		expect(text).toContain('course-marketplace-udemy-business-placement')
		expect(text).toContain('Nothing was fetched or written')
	})

	// @e2e course-marketplace-connectors::the-selection-is-filled-on-the-synchronization-form
	test('the selection is filled on the synchronization form and saved as conditions', async ({
		page,
		request,
	}) => {
		test.setTimeout(180_000)
		const synchronization = (await bySlug(request, 'synchronization'))[
			'course-marketplace-go1-course'
		]
		expect(
			synchronization,
			'the Go1 course synchronization is imported',
		).toBeTruthy()
		const syncId = idOf(synchronization)
		const original = synchronization.conditions ?? []
		const dutchAvg = SELECTIONS.cases.find(
			(c: any) => c.name === 'Dutch courses on AVG',
		)
		const headers = {
			...(await withRequestToken(request)),
			'Content-Type': 'application/json',
		}

		const created = await request.post(`${OR}/flows`, {
			headers,
			data: {
				name: 'e2e course marketplace selection',
				app: 'openconnector',
				enabled: false,
				nodes: [
					{
						id: 'trigger',
						type: 'openregister.trigger-manual',
						config: {},
					},
					{
						id: 'step-10',
						type: 'openconnector.synchronization-run',
						config: { synchronization: syncId },
					},
				],
				edges: [{ id: 'trigger-step-10', from: 'trigger', to: 'step-10' }],
			},
		})
		expect(created.status(), await created.text()).toBeLessThan(300)
		const flow = await created.json()
		const flowId = String(flow.id ?? flow.uuid)

		try {
			await page.addInitScript(() => {
				const original = Storage.prototype.getItem
				Storage.prototype.getItem = function patched(key: string) {
					return typeof key === 'string'
						&& key.startsWith('cn-support-dialog-shown:')
						? '1'
						: original.call(this, key)
				}
			})
			await page.setViewportSize({ width: 1920, height: 1080 })
			await gotoAppRoute(page, `/flows/${flowId}`)
			// The flow sidebar may lie over the canvas; the step's own
			// double-click handler opens its editor.
			const step = page
				.locator('.cn-flow-detail__node--openconnector-synchronization-run')
				.first()
			await expect(
				step,
				'the flow draws the synchronization step',
			).toBeVisible({ timeout: 30_000 })
			await step.dispatchEvent('dblclick')

			const selection = page.getByTestId('sync-selection')
			await expect(
				selection,
				'the Conditions tab offers the selection',
			).toBeVisible({
				timeout: 30_000,
			})
			for (const label of ['Collections', 'Languages', 'Text filter']) {
				await expect(
					selection.getByLabel(label, { exact: true }),
				).toBeVisible()
			}
			await selection.getByLabel('Languages', { exact: true }).fill('nl')
			await selection.getByLabel('Text filter', { exact: true }).fill('AVG')
			await page
				.getByRole('dialog')
				.filter({ has: selection })
				.getByRole('button', { name: 'Save', exact: true })
				.click()

			await expect
				.poll(
					async () =>
						(await bySlug(request, 'synchronization'))[
							'course-marketplace-go1-course'
						]?.conditions,
					{
						message:
							'the synchronization stores the selection as its conditions',
						timeout: 30_000,
					},
				)
				.toEqual(dutchAvg.conditions.go1)
		} finally {
			await request.put(`${OBJECTS}/synchronization/${syncId}`, {
				headers,
				data: { ...synchronization, conditions: original },
			})
			await request.delete(`${OR}/flows/${flowId}`, { headers })
		}
	})
})
