/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec coverage: openspec/specs/http-call-engine/spec.md REQ-009 (manual
 * circuit breaker trip and reset). The Source detail page carries the
 * CircuitBreakerBadge body section; an admin trips a healthy source's breaker
 * and resets an open one from there, and the stored source and the next call
 * follow.
 */

import type { APIRequestContext } from '@playwright/test'

import { expect, test } from '@playwright/test'

const OBJECTS = '/index.php/apps/openregister/api/objects/integriq'
const SOURCES_API = '/index.php/apps/integriq/api/sources'

// A dispatched call to the closed port fails in cURL; a short-circuited one
// never reaches cURL and the test call reports the breaker's early-exit reason
// (http-call-engine REQ-008: the call log's statusMessage).
const DISPATCHED = 'Failed to connect'
const SHORT_CIRCUITED = 'Circuit breaker is open for this source'

// A cookie-session API call without this header fails Nextcloud's CSRF check (412).
test.use({ extraHTTPHeaders: { 'OCS-APIRequest': 'true' } })

/**
 * Seed a source that points at a closed local port, so a dispatched call
 * fails fast with a connection error while a short-circuited one never
 * leaves the engine.
 *
 * @param request The API context.
 * @param name The source name.
 * @return The source object id.
 */
async function seedSource(
	request: APIRequestContext,
	name: string,
): Promise<string> {
	const resp = await request.post(`${OBJECTS}/source`, {
		data: {
			name,
			version: '1.0.0',
			location: 'http://127.0.0.1:9/api',
			type: 'api',
			isEnabled: true,
			circuitBreakerState: 'closed',
			circuitBreakerFailureCount: 0,
			circuitBreakerCooldownSeconds: 3600,
		},
		failOnStatusCode: false,
	})
	expect(resp.status(), 'seeding a source must succeed').toBeLessThan(300)
	const body = await resp.json()
	return String(body.id ?? body.uuid ?? body['@self']?.id)
}

/**
 * Read the stored source object back through the OpenRegister API.
 *
 * @param request The API context.
 * @param id The source id.
 * @return The stored object.
 */
async function storedSource(
	request: APIRequestContext,
	id: string,
): Promise<Record<string, unknown>> {
	const resp = await request.get(`${OBJECTS}/source/${id}`)
	expect(resp.ok()).toBeTruthy()
	return resp.json()
}

/**
 * Fire the source's Test call and return its raw response text.
 *
 * @param request The API context.
 * @param id The source id.
 * @return The response body as text.
 */
async function testCall(request: APIRequestContext, id: string): Promise<string> {
	const resp = await request.post(`${SOURCES_API}/test/${id}`, {
		data: { method: 'GET', endpoint: '' },
		failOnStatusCode: false,
	})
	return resp.text()
}

test.describe('source circuit breaker (REQ-009)', () => {
	let sourceId = ''

	test.afterEach(async ({ request }) => {
		if (sourceId !== '') {
			await request.delete(`${OBJECTS}/source/${sourceId}`, {
				failOnStatusCode: false,
			})
			sourceId = ''
		}
	})

	// @e2e http-call-engine::an-admin-manually-trips-the-breaker-for-a-misbehaving-upstream
	test('an admin trips a healthy source breaker from its detail page', async ({
		page,
		request,
	}) => {
		const name = `E2E breaker trip ${Date.now()}`
		sourceId = await seedSource(request, name)
		expect(await testCall(request, sourceId)).toContain(DISPATCHED)

		await page.goto(`/index.php/apps/integriq/sources/${sourceId}`)
		const badge = page.locator('.circuitBreaker')
		await badge.scrollIntoViewIfNeeded({ timeout: 30_000 })
		await expect(page.locator('.circuitBreaker__badge')).toHaveText(
			'Circuit closed',
		)

		// Let the detail page load the source before it is written: its name
		// renders only once the object read is back (ADR-074 rule 4: networkidle
		// never settles on Nextcloud).
		await expect(page.getByText(name).first()).toBeVisible({ timeout: 30_000 })
		await badge.getByRole('button', { name: 'Trip breaker' }).click()

		await expect(page.locator('.circuitBreaker__badge')).toHaveText(
			'Circuit open',
		)
		await expect(
			badge.getByRole('button', { name: 'Reset breaker' }),
		).toBeVisible()
		await expect(page.locator('.circuitBreaker__cooldown')).toBeVisible()

		const stored = await storedSource(request, sourceId)
		expect(stored.circuitBreakerState).toBe('open')
		expect(Number(stored.circuitBreakerOpenedAt)).toBeGreaterThan(0)

		// Subsequent calls short-circuit while the cooldown runs (REQ-008).
		expect(await testCall(request, sourceId)).toContain(SHORT_CIRCUITED)
	})

	// @e2e http-call-engine::an-admin-manually-resets-an-open-breaker
	test('an admin resets an open breaker from the detail page', async ({
		page,
		request,
	}) => {
		const name = `E2E breaker reset ${Date.now()}`
		sourceId = await seedSource(request, name)
		const trip = await request.post(
			`${SOURCES_API}/${sourceId}/circuit-breaker/trip`,
		)
		expect(trip.ok(), 'tripping the seeded source must succeed').toBeTruthy()
		expect(await testCall(request, sourceId)).toContain(SHORT_CIRCUITED)

		await page.goto(`/index.php/apps/integriq/sources/${sourceId}`)
		const badge = page.locator('.circuitBreaker')
		await badge.scrollIntoViewIfNeeded({ timeout: 30_000 })
		await expect(page.locator('.circuitBreaker__badge')).toHaveText(
			'Circuit open',
		)

		// Let the detail page load the source before it is written: its name
		// renders only once the object read is back (ADR-074 rule 4: networkidle
		// never settles on Nextcloud).
		await expect(page.getByText(name).first()).toBeVisible({ timeout: 30_000 })
		await badge.getByRole('button', { name: 'Reset breaker' }).click()

		await expect(page.locator('.circuitBreaker__badge')).toHaveText(
			'Circuit closed',
		)
		await expect(badge).toContainText('Failures: 0')
		await expect(
			badge.getByRole('button', { name: 'Trip breaker' }),
		).toBeVisible()

		const stored = await storedSource(request, sourceId)
		expect(stored.circuitBreakerState).toBe('closed')
		expect(Number(stored.circuitBreakerFailureCount ?? 0)).toBe(0)

		// The next call dispatches normally again: no short-circuit.
		expect(await testCall(request, sourceId)).toContain(DISPATCHED)
	})
})
