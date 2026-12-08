/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec coverage: openspec/specs/outbound-call-log/spec.md
 *
 * What an administrator does with the call log: find the failure without a
 * container log, look at what a replay would send, replay it, fire one by
 * hand, and choose which mapping version a replay runs under.
 *
 * The scenarios carrying `@e2e exclude` in the spec (redaction before the
 * write, the permission refusal, the signature on a replayed delivery, the
 * dead-letter hand-off, mapping version creation, the inbound verdict and
 * both pre-check paths) are covered by PHPUnit and Newman.
 */

import type { APIRequestContext } from '@playwright/test'

import { expect, test } from '@playwright/test'
import { APP_BASE } from './spec-coverage/_helpers.ts'

const OR_BASE = '/index.php/apps/openregister/api/objects/integriq'
const API_BASE = '/index.php/apps/integriq/api'

/**
 * Seed one failed call.
 *
 * @param request The Playwright request context.
 * @param overrides What this call should say.
 * @return The call's OpenRegister id.
 */
async function seedCall(
	request: APIRequestContext,
	overrides: Record<string, unknown> = {},
): Promise<string> {
	const resp = await request.post(`${OR_BASE}/call_log`, {
		failOnStatusCode: false,
		headers: { 'OCS-APIRequest': 'true' },
		data: {
			target: 'e2e-stuf-partner',
			traceId: 'e2e-trace-1',
			direction: 'outbound',
			request: { method: 'POST', endpoint: '/stuf', body: '<Lk01/>' },
			response: { body: '<Fo01/>' },
			// The schema defaults bodyCaptured to false (bodies are kept only
			// inside an investigation window), and a replay refuses such a record.
			bodyCaptured: true,
			statusCode: 500,
			statusMessage: 'E2E fout van de partner',
			durationMs: 340,
			kind: 'triggered',
			retryPolicy: { maxAttempts: 6 },
			mapping: 'e2e-zaak-naar-stuf',
			mappingVersion: '3',
			created: new Date().toISOString(),
			attempts: [
				{
					at: new Date().toISOString(),
					kind: 'triggered',
					statusCode: 500,
					outcome: 'failed',
					detail: 'E2E fout van de partner',
					mappingVersion: '3',
				},
			],
			...overrides,
		},
	})
	expect(resp.status(), 'seeding a call must succeed').toBeLessThan(300)
	const body = await resp.json()

	return String(body.id ?? body.uuid)
}

test.describe('outbound call log', () => {
	test('a failed call is found without a container log', async ({
		page,
		request,
	}) => {
		await seedCall(request, { statusMessage: 'E2E StUF fout op de partner' })

		await page.goto(`${APP_BASE}/sources/logs`, {
			waitUntil: 'domcontentloaded',
		})
		await expect(
			page.getByText('E2E StUF fout op de partner').first(),
			'the failure is on the screen, with the fault the partner returned',
		).toBeVisible({ timeout: 20_000 })
	})

	test('a replay shows what it would send before it sends it', async ({
		request,
	}) => {
		const id = await seedCall(request)

		const preview = await request.get(`${API_BASE}/calls/${id}/preview`, {
			failOnStatusCode: false,
			headers: { 'OCS-APIRequest': 'true' },
		})
		expect(preview.status()).toBe(200)

		const body = await preview.json()
		expect(body.request.method).toBe('POST')
		expect(
			body.versions.recorded,
			'the version the call ran under is what a replay defaults to',
		).toBe('3')
	})

	test('a dry run changes nothing', async ({ request }) => {
		const id = await seedCall(request)

		const resp = await request.post(`${API_BASE}/calls/${id}/replay`, {
			failOnStatusCode: false,
			headers: { 'OCS-APIRequest': 'true' },
			data: { dryRun: true },
		})
		expect(resp.status()).toBe(200)

		const body = await resp.json()
		expect(body.items[0].sent, 'a dry run sends nothing').toBe(false)

		const after = await (await request.get(`${OR_BASE}/call_log/${id}`)).json()
		expect(
			after.attempts?.length ?? 0,
			'and it appends no attempt, because looking must not change what is looked at',
		).toBe(1)
	})

	// A replay is a row of its own, linked by replayOf: the call log is append-only,
	// so the record that failed first stays exactly as it was (decision 29 Nov 2026).
	test('a replay is a new record linked to the call, and leaves the first untouched', async ({
		request,
	}) => {
		const id = await seedCall(request)

		const resp = await request.post(`${API_BASE}/calls/${id}/replay`, {
			failOnStatusCode: false,
			headers: { 'OCS-APIRequest': 'true' },
			data: {},
		})
		expect(resp.status(), 'the replay must answer, not error').toBeLessThan(500)
		const item = (await resp.json()).items[0]
		expect(
			item.replay,
			`the replay names its own record: ${JSON.stringify(item)}`,
		).toBeTruthy()

		const replay = await (
			await request.get(`${OR_BASE}/call_log/${item.replay}`)
		).json()
		expect(replay.replayOf, 'the replay names the call it replays').toBe(id)
		expect(replay.attempts[0].kind).toBe('replayed')

		const original = await (
			await request.get(`${OR_BASE}/call_log/${id}`)
		).json()
		expect(
			original.attempts.length,
			'the call that failed first is unchanged',
		).toBe(1)
		expect(
			original.attempts[0].outcome,
			'and its failed attempt is still there, because it is why somebody looked',
		).toBe('failed')
	})

	test('a replay can be asked to run under the current mapping version', async ({
		request,
	}) => {
		const id = await seedCall(request)

		const resp = await request.post(`${API_BASE}/calls/${id}/replay`, {
			failOnStatusCode: false,
			headers: { 'OCS-APIRequest': 'true' },
			data: { mappingVersion: '4' },
		})
		expect(resp.status()).toBeLessThan(500)

		const body = await resp.json()
		expect(
			body.items[0].mappingVersion,
			'the chosen version is recorded, and neither version is applied silently',
		).toBe('4')
	})

	test('a call can be fired by hand', async ({ request }) => {
		const resp = await request.post(`${API_BASE}/calls/fire`, {
			failOnStatusCode: false,
			headers: { 'OCS-APIRequest': 'true' },
			data: {
				target: 'e2e-notificaties-partner',
				request: {
					method: 'POST',
					endpoint: '/notificaties',
					body: { kanaal: 'zaken' },
				},
				dryRun: true,
			},
		})

		expect(resp.status()).toBe(201)
		const body = await resp.json()
		expect(
			body.sent,
			'a dry run of a hand-fired call sends nothing either',
		).toBe(false)
		expect(body.request.endpoint).toBe('/notificaties')
	})

	test('an external verdict is visible, and changes nothing', async ({
		page,
		request,
	}) => {
		const seed = await request.post(`${OR_BASE}/verdict`, {
			failOnStatusCode: false,
			headers: { 'OCS-APIRequest': 'true' },
			data: {
				objectRef: 'zaak/e2e-verdict',
				state: 'fail',
				source: 'e2e-ketenpartner',
				reason: 'E2E ontbrekende bijlage',
				receivedAt: new Date().toISOString(),
			},
		})
		expect(seed.status(), 'seeding a verdict must succeed').toBeLessThan(300)

		await page.goto(`${APP_BASE}/verdicts`, { waitUntil: 'domcontentloaded' })
		await expect(page.getByText('E2E ontbrekende bijlage').first()).toBeVisible({
			timeout: 20_000,
		})
	})

	test('an investigation window stores bodies until it is stopped early', async ({
		page,
		request,
	}) => {
		// A source the server can reach on itself: Nextcloud's own status.php.
		const created = await request.post(`${OR_BASE}/source`, {
			failOnStatusCode: false,
			headers: { 'OCS-APIRequest': 'true' },
			data: {
				name: `E2E investigation window ${Date.now()}`,
				location: 'http://localhost/status.php',
				type: 'api',
				isEnabled: true,
			},
		})
		expect(created.status(), 'seeding a source must succeed').toBeLessThan(300)
		const source = await created.json()
		const sourceId = String(source.id ?? source.uuid)

		const sync = await request.post(`${OR_BASE}/synchronization`, {
			failOnStatusCode: false,
			headers: { 'OCS-APIRequest': 'true' },
			data: {
				name: `E2E investigation window sync ${Date.now()}`,
				sourceId,
				sourceType: 'api',
				sourceConfig: {
					endpoint: '',
					resultsPosition: '_root',
					idPosition: 'version',
					usesPagination: false,
				},
				targetType: 'register/schema',
				targetId: 'integriq/event',
			},
		})
		expect(sync.status(), 'seeding a synchronization must succeed').toBeLessThan(
			300,
		)
		const syncBody = await sync.json()
		const syncId = String(syncBody.id ?? syncBody.uuid)

		const seen = new Set<string>()
		const runAndReadLog = async () => {
			const run = await request.post(
				`${API_BASE}/synchronizations/${syncId}/run`,
				{
					failOnStatusCode: false,
					headers: { 'OCS-APIRequest': 'true' },
					data: { test: true },
				},
			)
			expect(run.status(), 'the synchronization run must answer').toBe(200)
			const list =
				await // Ask for this source's calls only: an instance that has run
				// the suite holds far more than one page of call logs, and the
				// fresh row was not always among the first 200 of them.
				(
					await request.get(
						`${OR_BASE}/call_log?source=${sourceId}&_limit=200`,
						{
							headers: { 'OCS-APIRequest': 'true' },
						},
					)
				).json()
			const fresh = (list.results ?? []).filter(
				(row) => row.source === sourceId && !seen.has(String(row.id)),
			)
			expect(fresh.length, 'one run records one call').toBe(1)
			seen.add(String(fresh[0].id))
			return fresh[0]
		}

		// Point the source at an origin where the server reaches itself:
		// http://localhost on a rig behind a web server, :8080 under CI's
		// php -S. Each probe's call is marked seen, so the runs below count
		// only their own call.
		let reached = ''
		for (const origin of ['http://localhost', 'http://localhost:8080']) {
			const patched = await request.patch(`${OR_BASE}/source/${sourceId}`, {
				failOnStatusCode: false,
				headers: { 'OCS-APIRequest': 'true' },
				data: { location: `${origin}/status.php` },
			})
			expect(
				patched.status(),
				'pointing the source must succeed',
			).toBeLessThan(300)
			const probe = await runAndReadLog()
			if (Number(probe.statusCode) === 200) {
				reached = origin
				break
			}
		}
		expect(
			reached,
			'the server reaches its own status.php on one origin',
		).not.toBe('')

		await page.goto(`${APP_BASE}/sources/${sourceId}`, {
			waitUntil: 'domcontentloaded',
		})
		await expect(page.getByTestId('body-capture-state')).toHaveText(
			/No investigation window is open/,
			{ timeout: 20_000 },
		)

		await page.getByTestId('body-capture-open').click()
		await page.getByTestId('body-capture-hours').fill('1')
		await page
			.getByTestId('body-capture-reason')
			.fill('E2E onderzoek naar een fout')
		await page.getByTestId('body-capture-submit').click()
		await expect(page.getByTestId('body-capture-state')).toHaveText(
			/Bodies are stored until/,
			{
				timeout: 10_000,
			},
		)

		const captured = await runAndReadLog()
		expect(
			captured,
			'the call inside the window is on the call log',
		).toBeTruthy()
		expect(
			captured.bodyCaptured,
			'a call inside the window keeps its bodies',
		).toBe(true)
		expect(String(captured.response?.body ?? '')).toContain('installed')

		await page.getByTestId('body-capture-stop').click()
		await expect(page.getByTestId('body-capture-state')).toHaveText(
			/No investigation window is open/,
			{ timeout: 10_000 },
		)

		const after = await runAndReadLog()
		expect(
			after.bodyCaptured,
			'a call after the window is stopped keeps no bodies',
		).toBe(false)
	})
})
