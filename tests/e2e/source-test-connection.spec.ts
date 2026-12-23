/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec coverage: openspec/specs/endpoint-job-editor-ui/spec.md
 * (REQ-EPJOBUI-005, testing a source).
 *
 * The Sources index row action "Test connection" opens TestSourceModal, which
 * POSTs { method, endpoint, type[, body] } to /api/sources/test/{id} and shows
 * the CallLog's `response`: a success or non-2xx note, the status line, the
 * response time and size, and the headers and body prettified as JSON. A
 * failed call answers { error } and the modal shows that message.
 *
 * The source is seeded through OpenRegister's object API and deleted again.
 * The test call itself is answered by a route stub, so the assertions are on
 * what the modal sends and renders, not on whether an outside host answers.
 */

import type { Page, Route } from '@playwright/test'
import type { ApiClient } from './workflows/_fixture.ts'

import { expect, test } from '@playwright/test'
import { APP_BASE } from './spec-coverage/_helpers.ts'
import { appDialog } from './support/dialogs.ts'
import {
	createObject,
	deleteObject,
	idOf,
	makeApiClient,
	makeRunId,
} from './workflows/_fixture.ts'

const RUN = makeRunId()
const NAME = `e2e-test-connection-${RUN}`
const TEST_ROUTE = '**/apps/integriq/api/sources/test/**'

let api: ApiClient
let sourceId = ''

test.beforeAll(async ({ browser, baseURL }) => {
	api = await makeApiClient(browser, baseURL!)
	const source = await createObject(api, 'source', {
		name: NAME,
		description: 'Seeded by source-test-connection.spec.ts',
		location: 'https://example.invalid',
		type: 'api',
	})
	sourceId = idOf(source)
})

test.afterAll(async () => {
	if (sourceId) {
		await deleteObject(api, 'source', sourceId).catch(() => undefined)
	}
	await api?.dispose()
})

/**
 * Open the seeded source's "Test connection" modal from the Sources index.
 *
 * @param page The page under test.
 */
async function openTestConnection(page: Page): Promise<void> {
	await page.goto(`${APP_BASE}/sources`)
	// The seeded row can sit on any page of the list, so narrow it with the Name column filter.
	await page.getByRole('button', { name: 'Filter by Name' }).click()
	await page.getByTestId('cn-column-filter-text').fill(NAME)
	await page.keyboard.press('Enter')
	const row = page.locator('tr', { hasText: NAME })
	await expect(row).toBeVisible({ timeout: 30_000 })
	await row.getByRole('button', { name: /actions/i }).click()
	await page.getByRole('menuitem', { name: 'Test connection' }).click()
	await expect(appDialog(page).getByText(`Testing source: ${NAME}`)).toBeVisible()
}

test.describe('endpoint-job-editor-ui: testing a source', () => {
	// @e2e endpoint-job-editor-ui::testing-a-source
	test('the test call is sent and its response is shown prettified', async ({
		page,
	}) => {
		let sent: Record<string, unknown> | null = null
		let sentUrl = ''
		await page.route(TEST_ROUTE, async (route: Route) => {
			sentUrl = route.request().url()
			sent = route.request().postDataJSON()
			await route.fulfill({
				json: {
					response: {
						statusCode: 200,
						statusMessage: 'OK',
						responseTime: 42,
						size: 27,
						remoteIp: '192.0.2.7',
						headers: { 'content-type': ['application/json'] },
						body: '{"ok":true,"items":[1,2]}',
					},
				},
			})
		})

		await openTestConnection(page)
		const dialog = appDialog(page)
		await expect(
			dialog.getByText('Run the test to see the response here.'),
		).toBeVisible()

		await dialog.getByRole('textbox', { name: 'Endpoint' }).fill('/health')
		await dialog.locator('#cn-test-source-body').fill('{"ping":1}')
		await dialog.getByRole('button', { name: 'Run test' }).click()

		await expect(
			dialog.getByText('The connection to the source was successful.'),
		).toBeVisible()
		expect(sentUrl).toContain(`/api/sources/test/${sourceId}`)
		expect(sent).toEqual({
			method: 'GET',
			endpoint: '/health',
			type: 'json',
			body: '{"ping":1}',
		})

		await expect(dialog.getByText('OK (200)')).toBeVisible()
		await expect(dialog.getByText('192.0.2.7')).toBeVisible()
		await expect(dialog.getByText('27 bytes')).toBeVisible()
		// prettifyJson: the body string is parsed and re-printed with indentation.
		const pres = dialog.locator('pre')
		await expect(pres.nth(1)).toContainText(
			'"ok": true,\n  "items": [\n    1,\n    2\n  ]',
		)
		await expect(pres.nth(0)).toContainText('"content-type": [')
	})

	// @e2e endpoint-job-editor-ui::testing-a-source
	test('a non-2xx answer is flagged and a failed call surfaces its error', async ({
		page,
	}) => {
		let calls = 0
		await page.route(TEST_ROUTE, async (route: Route) => {
			calls++
			if (calls === 1) {
				await route.fulfill({
					json: {
						response: {
							statusCode: 503,
							statusMessage: 'Service Unavailable',
							responseTime: 5,
							size: 0,
							headers: {},
							body: '',
						},
					},
				})
				return
			}
			await route.fulfill({
				json: { error: 'Could not resolve host example.invalid' },
			})
		})

		await openTestConnection(page)
		const dialog = appDialog(page)
		const run = dialog.getByRole('button', { name: 'Run test' })

		await run.click()
		await expect(
			dialog.getByText('The source responded with a non-2xx status.'),
		).toBeVisible()
		await expect(dialog.getByText('Service Unavailable (503)')).toBeVisible()
		await expect(
			dialog.getByText('The connection to the source was successful.'),
		).toHaveCount(0)

		await run.click()
		await expect(
			dialog
				.locator('.notecard--error, [class*="error"]')
				.getByText('Could not resolve host example.invalid'),
		).toBeVisible()
		await expect(dialog.getByText('Service Unavailable (503)')).toHaveCount(0)
	})
})
