/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec coverage: openspec/specs/app-shell-and-logs-ui/spec.md
 * (REQ-SHELLUI-005, every column a `logs` page renders resolves against a real
 * property of its schema; the generic timestamp / actor / action / target / details
 * set is never used for an OpenRegister-backed log schema that declares none of them).
 *
 * The page's declared columns come from src/manifest.json, the schema's properties
 * from OpenRegister's installed schema, and the header row from the rendered page.
 * One row per log schema is seeded as admin (an empty page renders no header); the
 * log schemas are append-only, so the rows stay, marked with a run-unique message.
 */

import type { ApiClient } from './workflows/_fixture.ts'

import { expect, test } from '@playwright/test'
import { readFileSync } from 'fs'
import * as path from 'path'
import { APP_BASE } from './spec-coverage/_helpers.ts'
import { createObject, makeApiClient, makeRunId } from './workflows/_fixture.ts'

interface Column {
	key: string
	label: string
}
interface Page {
	id: string
	route: string
	type: string
	config: { schema: string; columns?: Column[] }
}

const MANIFEST = JSON.parse(
	readFileSync(path.resolve(__dirname, '../../src/manifest.json'), 'utf8'),
) as { pages: Page[] }
const LOG_PAGES = [
	'SourceLogs',
	'EndpointLogs',
	'JobLogs',
	'SynchronizationLogs',
	'CloudEventLogs',
	'Traces',
].map((id) => MANIFEST.pages.find((page) => page.id === id)!)
// What an object carries outside its schema's properties (the `@self` block).
const SELF = new Set([
	'id',
	'uuid',
	'created',
	'updated',
	'owner',
	'organisation',
	'register',
	'schema',
])
const GENERIC = ['timestamp', 'actor', 'action', 'target', 'details']

const RUN = makeRunId()

let api: ApiClient
const properties = new Map<string, Set<string>>()

test.beforeAll(async ({ browser, baseURL }) => {
	api = await makeApiClient(browser, baseURL!)
	const resp = await api.request.get(
		'/index.php/apps/openregister/api/schemas?_limit=1000',
	)
	expect(resp.ok()).toBe(true)
	for (const schema of (await resp.json()).results as Array<{
		slug: string
		properties?: Record<string, unknown>
	}>) {
		const known = properties.get(schema.slug) ?? new Set<string>()
		Object.keys(schema.properties ?? {}).forEach((key) => known.add(key))
		properties.set(schema.slug, known)
	}

	const now = new Date().toISOString()
	await createObject(api, 'call_log', {
		direction: 'outbound',
		statusCode: 200,
		statusMessage: `e2e out ${RUN}`,
		request: { method: 'GET', url: 'https://example.invalid/' },
		response: { responseTime: 5 },
	})
	await createObject(api, 'call_log', {
		direction: 'inbound',
		statusCode: 200,
		statusMessage: `e2e in ${RUN}`,
		responseTime: 5,
	})
	await createObject(api, 'job_log', {
		jobId: `e2e-columns-${RUN}`,
		level: 'INFO',
		message: `e2e columns ${RUN}`,
		executionTime: 5,
	})
	await createObject(api, 'synchronization_log', {
		message: `e2e columns ${RUN}`,
		result: { objects: { found: 1, invalid: 0 } },
		executionTime: 5,
	})
	await createObject(api, 'execution_trace', {
		traceId: crypto.randomUUID(),
		entryPoint: 'sync',
		entryPointId: `e2e-columns-${RUN}`,
		status: 'success',
		triggeredBy: 'manual',
		startedAt: now,
		finishedAt: now,
		durationMs: 5,
		steps: [],
	})
})

test.afterAll(async () => {
	await api?.dispose()
})

test.describe('app-shell-and-logs-ui: logs page columns', () => {
	// @e2e app-shell-and-logs-ui::every-rendered-column-exists-on-the-schema
	test('each logs page renders only columns its schema declares', async ({
		page,
	}) => {
		for (const logPage of LOG_PAGES) {
			const { schema, columns } = logPage.config
			const known = properties.get(schema)
			expect(
				known,
				`schema ${schema} of ${logPage.id} is installed`,
			).toBeDefined()
			expect(
				columns?.length,
				`${logPage.id} declares its columns`,
			).toBeGreaterThan(0)

			for (const column of columns!) {
				const root = column.key.split('.')[0]
				expect(
					known!.has(root) || SELF.has(root),
					`${logPage.id}: column ${column.key} on ${schema}`,
				).toBe(true)
			}

			await page.goto(`${APP_BASE}${logPage.route}`)
			const logs = page.getByTestId('cn-logs-page')
			await expect(logs, logPage.id).toBeVisible({ timeout: 30_000 })
			const header = logs.locator('thead th')
			await expect(header.first()).toBeVisible({ timeout: 30_000 })
			const rendered = (await header.allInnerTexts())
				.map((text) => text.trim())
				.filter((text) => text !== '')

			// The page renders exactly the declared, schema-backed columns, in order (the
			// label may come back re-cased through the translation catalogue).
			expect(
				rendered.map((label) => label.toLowerCase()),
				logPage.id,
			).toEqual(columns!.map((column) => column.label.toLowerCase()))
			for (const label of rendered) {
				expect(
					GENERIC,
					`${logPage.id} renders a generic column`,
				).not.toContain(label.toLowerCase())
			}
		}
	})
})
