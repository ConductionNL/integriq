/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec coverage: openspec/specs/connection-run-monitoring/spec.md
 * (REQ-CRUN-006, a source shows how it performed in the last 24 hours).
 *
 * The connection monitor page (/connection-monitor/:id) reads the source's
 * calls of the last 24 hours from integriq's own call log. Calls are written
 * through OpenRegister's generic object API, the one the monitor reads, so the
 * test does not wait for a real partner. The sizes are scaled down from the
 * spec's 1,284 calls: what the scenario fixes is that the page counts the
 * calls, marks time-outs as time-outs and shows the average, not the volume.
 *
 * The two certificate scenarios of REQ-CRUN-007 are not run here. "A certificate
 * that expires soon links to keepiq" needs keepiq installed to answer the
 * expiry event. "Without an answer from keepiq the expiry is unknown" needs a
 * source whose `configuration.authentication.mtls.certificate.credentialRef`
 * is stored, and OpenRegister's object API drops `configuration.authentication`
 * on save, so a browser test cannot seed it. Both stay uncovered rather than
 * excluded; ConnectionCertificateReader is PHPUnit's.
 */

import { expect, test } from '@playwright/test'

const OBJECTS = '/index.php/apps/openregister/api/objects/integriq'

async function createObject(request, schema: string, data: Record<string, unknown>) {
	const resp = await request.post(`${OBJECTS}/${schema}`, {
		data,
		failOnStatusCode: false,
	})
	expect(resp.status(), `seeding a ${schema} must succeed`).toBeLessThan(300)
	const body = await resp.json()
	return String(body.id ?? body.uuid ?? body['@self']?.id)
}

// A cookie-session API call without this header fails Nextcloud's CSRF check (412).
test.use({ extraHTTPHeaders: { 'OCS-APIRequest': 'true' } })

test.describe('connection monitor', () => {
	// @e2e connection-run-monitoring::the-brp-source-shows-its-calls-and-errors
	test('the source shows its calls, its time-outs and the average response time', async ({
		page,
		request,
	}) => {
		const sourceId = await createObject(request, 'source', {
			name: `E2E BRP monitor ${Date.now()}`,
			location: 'https://brp.example.org',
			type: 'api',
		})
		// 9 calls in the last 24 hours: 6 answered at 200 ms, 3 never answered.
		for (let call = 0; call < 6; call++) {
			await createObject(request, 'call_log', {
				source: sourceId,
				statusCode: 200,
				statusMessage: 'OK',
				durationMs: 200,
				created: new Date().toISOString(),
			})
		}
		for (let call = 0; call < 3; call++) {
			await createObject(request, 'call_log', {
				source: sourceId,
				statusCode: 0,
				statusMessage: 'cURL error 28: Operation timed out',
				durationMs: 2000,
				created: new Date().toISOString(),
			})
		}

		const report = await (
			await request.get(
				`/index.php/apps/integriq/api/connection-monitor?source=${sourceId}`,
			)
		).json()
		expect(report.performance.calls).toBe(9)
		expect(report.performance.errors).toBe(3)
		expect(report.performance.errorsByKind.timeout).toBe(3)

		await page.goto(`/index.php/apps/integriq/connection-monitor/${sourceId}`)
		const calls = page.getByText('Calls', { exact: true }).first()
		await expect(calls).toBeVisible()
		await expect(page.locator('body')).toContainText('9')
		await expect(page.locator('body')).toContainText('all time-outs')
		// (6 x 200 ms + 3 x 2000 ms) / 9 = 800 ms.
		await expect(page.locator('body')).toContainText('800')
	})
})
