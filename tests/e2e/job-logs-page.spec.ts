/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec coverage: openspec/specs/app-shell-and-logs-ui/spec.md
 * (REQ-SHELLUI-003, the five log routes are manifest `logs` pages;
 * REQ-SHELLUI-005, the Job logs page lands scoped to one job and a nested
 * stack trace or argument map is reachable rather than truncated into a cell).
 *
 * Two job_log rows for two different jobs are seeded through OpenRegister's
 * object API as admin (the run-records lockdown leaves admin writes open); the
 * schema is append-only, so they are not deleted afterwards. Their `jobId` values are unique to the run, so the scoped list
 * can be asserted exactly however many other log rows the instance holds.
 */

import type { ApiClient } from './workflows/_fixture.ts'

import { expect, test } from '@playwright/test'
import { APP_BASE } from './spec-coverage/_helpers.ts'
import { appDialog } from './support/dialogs.ts'
import { createObject, makeApiClient, makeRunId } from './workflows/_fixture.ts'

const RUN = makeRunId()
const JOB_A = `e2e-job-a-${RUN}`
const JOB_B = `e2e-job-b-${RUN}`
const MESSAGE_A = `e2e job log A ${RUN}`
const MESSAGE_B = `e2e job log B ${RUN}`
const FRAMES = [
	'#0 /var/www/apps/integriq/lib/Service/JobService.php(212): run()',
	'#1 /var/www/apps/integriq/lib/BackgroundJob/ActionJob.php(48): executeJob()',
	'#2 {main}',
]

let api: ApiClient

test.beforeAll(async ({ browser, baseURL }) => {
	api = await makeApiClient(browser, baseURL!)
	const rows = [
		{
			jobId: JOB_A,
			level: 'ERROR',
			message: MESSAGE_A,
			jobClass: 'OCA\\Integriq\\Service\\Job\\SynchronizationAction',
			executionTime: 1250,
			// The object API validates stackTrace as an object and PHP turns index keys back into
			// a list, so the frames are seeded under '#n' keys; the cell counts entries either way.
			stackTrace: Object.fromEntries(
				FRAMES.map((frame, i) => [`#${i}`, frame]),
			),
			arguments: { synchronizationId: `sync-${RUN}`, batchSize: 25 },
		},
		{
			jobId: JOB_B,
			level: 'INFO',
			message: MESSAGE_B,
			jobClass: 'OCA\\Integriq\\Service\\Job\\SynchronizationAction',
			executionTime: 80,
		},
	]
	for (const row of rows) {
		await createObject(api, 'job_log', row)
	}
})

test.afterAll(async () => {
	// job_log is append-only (SCHEMA_APPEND_ONLY refuses deletes), so the two seeded
	// rows stay; their run-unique jobId keeps them out of every other assertion.
	await api?.dispose()
})

test.describe('app-shell-and-logs-ui: the Job logs page', () => {
	// @e2e app-shell-and-logs-ui::the-logs-page-lands-scoped-to-one-job
	test('/jobs/logs?jobId= filters the request and lists only that job', async ({
		page,
	}) => {
		// The list is read through OpenRegister's batched POST /api/v1/objects/reads.
		const reads: string[] = []
		page.on('request', (req) => {
			if (
				req.method() === 'POST'
				&& req.url().includes('/apps/openregister/api/v1/objects/reads')
			) {
				reads.push(req.postData() ?? '')
			}
		})

		await page.goto(`${APP_BASE}/jobs/logs?jobId=${encodeURIComponent(JOB_A)}`)
		await expect(page.locator('tr', { hasText: MESSAGE_A })).toBeVisible({
			timeout: 30_000,
		})
		await expect(page.locator('tr', { hasText: MESSAGE_B })).toHaveCount(0)
		await expect(page.locator('tbody tr')).toHaveCount(1)
		const jobLogQueries = reads
			.flatMap(
				(body) =>
					(JSON.parse(body).reads ?? []) as Array<{
						schema: string
						query: string
					}>,
			)
			.filter((read) => read.schema === 'job_log')
			.map((read) => new URLSearchParams(read.query))
		expect(jobLogQueries.length, reads.join('\n')).toBeGreaterThan(0)
		expect(jobLogQueries.every((query) => query.get('jobId') === JOB_A)).toBe(
			true,
		)
	})

	// @e2e app-shell-and-logs-ui::a-nested-log-payload-is-reachable-not-truncated-into-a-cell
	test('the stack trace cell is a frame count and the full payload opens from the row', async ({
		page,
	}) => {
		await page.goto(`${APP_BASE}/jobs/logs?jobId=${encodeURIComponent(JOB_A)}`)
		const row = page.locator('tr', { hasText: MESSAGE_A })
		await expect(row).toBeVisible({ timeout: 30_000 })

		// The cell summarises; it does not print the frames.
		await expect(row).toContainText('3 frames')
		await expect(row).not.toContainText('JobService.php')

		await row.getByText(MESSAGE_A).click()
		const detail = appDialog(page)
		await expect(detail).toBeVisible()
		for (const frame of FRAMES) {
			await expect(detail).toContainText(frame)
		}
		await expect(detail).toContainText(`sync-${RUN}`)
		await expect(detail).toContainText(/batch ?size/i)
	})

	// @e2e app-shell-and-logs-ui::all-five-log-routes-resolve-through-the-manifest-not-a-bespoke-wrapper
	test('the five log routes each render the shared logs page with the filters their manifest page declares', async ({
		page,
	}) => {
		// One shared CnLogsPage; what differs per route is only what the manifest
		// page declares: its title and its filter controls.
		const routes = [
			{ path: 'sources/logs', title: 'Source logs', filter: 'MCP method' },
			{
				path: 'endpoints/logs',
				title: 'Endpoint logs',
				filter: 'GraphQL operation',
			},
			{ path: 'jobs/logs', title: 'Job logs', filter: 'Level' },
			{
				path: 'synchronizations/logs',
				title: 'Synchronization logs',
				filter: 'Test run',
			},
			{
				path: 'cloud-events/logs',
				title: 'Cloud event logs',
				filter: 'Direction',
			},
		]
		for (const route of routes) {
			await page.goto(`${APP_BASE}/${route.path}`)
			const logs = page.locator('.cn-logs-page')
			await expect(logs, route.path).toBeVisible({ timeout: 30_000 })
			await expect(
				page.getByRole('heading', {
					level: 1,
					name: new RegExp(`^${route.title}$`, 'i'),
				}),
				route.path,
			).toBeVisible({ timeout: 15_000 })
			await expect(
				logs.getByText(route.filter, { exact: true }).first(),
				`${route.path} declares a ${route.filter} filter`,
			).toBeVisible({ timeout: 15_000 })
			// Only the source page declares an MCP method filter: the others do not
			// inherit another log page's controls.
			if (route.path !== 'sources/logs') {
				await expect(
					logs.getByText('MCP method', { exact: true }),
				).toHaveCount(0)
			}
		}
	})
})
