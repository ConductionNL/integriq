/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec coverage: openspec/specs/outbound-call-log/spec.md (an exhausted call
 * is dead-lettered, not lost). A failed outbound call that has one retry left
 * is replayed from the source logs page; that last attempt fails too, and the
 * call shows up in the synchronization dead-letter queue, where it can still
 * be replayed.
 */

import { expect, test } from '@playwright/test'
import { BASE_URL } from './support/baseUrl.ts'

const OBJECTS = '/index.php/apps/openregister/api/objects/integriq'

// A cookie-session API call without this header fails Nextcloud's CSRF check (412).
test.use({ extraHTTPHeaders: { 'OCS-APIRequest': 'true' } })

test.describe('outbound call dead letter', () => {
	const cleanup: string[] = []

	test.afterEach(async ({ request }) => {
		for (const path of cleanup.splice(0)) {
			await request.delete(`${OBJECTS}/${path}`, { failOnStatusCode: false })
		}
	})

	// @e2e outbound-call-log::an-exhausted-call-is-dead-lettered-not-lost
	test('the last failed attempt puts the call in the dead-letter queue', async ({
		page,
		request,
	}) => {
		// The instance under test answers an unknown app route with 404 (ci-seed
		// puts this host on egress_allowed_hosts), so every attempt fails.
		const source = await request.post(`${OBJECTS}/source`, {
			data: {
				name: `E2E dead letter target ${Date.now()}`,
				version: '1.0.0',
				location: `${new URL(BASE_URL).origin}/index.php/apps/integriq/api`,
				type: 'api',
				isEnabled: true,
			},
			failOnStatusCode: false,
		})
		expect(source.status(), 'seeding a source must succeed').toBeLessThan(300)
		const sourceBody = await source.json()
		const sourceId = String(sourceBody.id ?? sourceBody.uuid)
		cleanup.push(`source/${sourceId}`)

		// One attempt already failed; the policy allows two.
		const message = `E2E uitgeputte levering ${Date.now()}`
		const call = await request.post(`${OBJECTS}/call_log`, {
			data: {
				target: sourceId,
				source: sourceId,
				direction: 'outbound',
				kind: 'triggered',
				statusCode: 500,
				statusMessage: message,
				bodyCaptured: false,
				request: { method: 'GET', endpoint: '/e2e-dead-letter-route' },
				response: {},
				replayRequest: { method: 'GET', endpoint: '/e2e-dead-letter-route' },
				retryPolicy: { maxAttempts: 2 },
				attempts: [
					{
						at: new Date().toISOString(),
						kind: 'triggered',
						statusCode: 500,
						outcome: 'failed',
					},
				],
				mapping: '',
				mappingVersion: '',
				durationMs: 12,
				created: new Date().toISOString(),
			},
			failOnStatusCode: false,
		})
		expect(call.status(), 'seeding a call must succeed').toBeLessThan(300)
		const callBody = await call.json()
		const callId = String(callBody.id ?? callBody.uuid)
		cleanup.push(`call_log/${callId}`)

		await page.goto('/index.php/apps/integriq/sources/logs')
		const row = page.getByRole('row').filter({ hasText: message }).first()
		await expect(row).toBeVisible({ timeout: 30_000 })
		await row.getByRole('button', { name: 'Replay' }).click()
		const modal = page.getByTestId('call-replay-modal')
		await modal.getByTestId('call-replay-send').click()
		await expect(modal.getByTestId('call-replay-outcome')).toContainText(
			'The replay failed',
			{
				timeout: 30_000,
			},
		)

		const letters = await request.get(
			`${OBJECTS}/sync_item_dead_letter?originId=${callId}&_limit=10`,
		)
		expect(letters.ok()).toBeTruthy()
		const entries = ((await letters.json()).results ?? []).filter(
			(entry: { originId?: string }) => entry.originId === callId,
		)
		expect(entries, 'the exhausted call is dead-lettered once').toHaveLength(1)
		expect(entries[0].phase).toBe('outbound-call')
		expect(entries[0].status).toBe('failed')
		cleanup.push(`sync_item_dead_letter/${entries[0].id ?? entries[0].uuid}`)

		await page.goto('/index.php/apps/integriq/dead-letters?queue=sync')
		const letter = page.getByRole('row').filter({ hasText: callId }).first()
		await expect(letter).toBeVisible({ timeout: 30_000 })
		await expect(letter).toContainText('failed')
		await letter.getByRole('button', { name: 'Inspect' }).click()
		await expect(
			page
				.getByRole('dialog')
				.getByRole('button', { name: /Replay/ })
				.first(),
		).toBeEnabled()
	})
})
