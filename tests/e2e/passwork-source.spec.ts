/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec coverage: openspec/changes/passwork-source/specs/passwork-source/spec.md
 *   REQ-PWK-002, scenario "An administrator links Keepiq's Passwork connection".
 *
 * Keepiq declares the `passwork` connection with `sourceTemplate: passwork`.
 * The administrator opens Add integration on App connections, picks that
 * connection and creates its source from the Passwork template. The source
 * then gets its base URL and the credential that holds the token pair, the
 * connection is probed, and the probe reads `GET /api/v1/vaults` from a mock
 * Passwork with the access token, without keeping a body.
 *
 * The mock Passwork is a node http server in this process on 127.0.0.1. CI
 * serves Nextcloud with `php -S` on the same runner, and ci-seed.sh puts
 * 127.0.0.1 on integriq's `egress_allowed_hosts`, so the instance reaches it.
 *
 * Needs keepiq installed next to integriq (its connection declaration is what
 * the scenario links); without it the test is skipped with that reason.
 */

import type { APIRequestContext } from '@playwright/test'
import type { AddressInfo } from 'node:net'

import { expect, test } from '@playwright/test'
import http from 'node:http'
import { assertNoAppErrors, navTo, trackErrors } from './spec-coverage/_helpers.ts'
import { appDialog } from './support/dialogs.ts'
import { withRequestToken } from './support/requestToken.ts'

const OR_BASE = '/index.php/apps/openregister/api/objects/integriq'
const APP_API = '/index.php/apps/integriq/api'
const CREDENTIALS = '/index.php/apps/openregister/api/credentials'
const RUN = `e2e-passwork-${Date.now()}`
const ACCESS_TOKEN = `${RUN}-access`
const REFRESH_TOKEN = `${RUN}-refresh`
/** A value only the mock's response body carries: it must not be stored anywhere. */
const BODY_MARKER = `${RUN}-vault-body`

/** One request the mock Passwork received. */
interface SeenRequest {
	method: string
	path: string
	authorization: string
	responseFormat: string
}

const seen: SeenRequest[] = []
let mock: http.Server | null = null
let mockUrl = ''
let credentialId = ''
let connectionId = ''
let sourceId = ''

/**
 * The id of an OpenRegister object as the object API returns it.
 *
 * @param body The object body.
 * @return The id.
 */
function idOf(body: Record<string, unknown>): string {
	return String(
		body.id
			?? (body['@self'] as Record<string, string> | undefined)?.id
			?? body.uuid
			?? '',
	)
}

/**
 * Keepiq's passwork connection row, or null when keepiq declares none here.
 *
 * @param request The admin request context.
 * @return The row.
 */
async function passworkRow(
	request: APIRequestContext,
): Promise<Record<string, unknown> | null> {
	const resp = await request.get(`${OR_BASE}/app_connection?_limit=200`, {
		failOnStatusCode: false,
	})
	if (resp.status() !== 200) {
		return null
	}
	const rows = ((await resp.json()).results ?? []) as Array<
		Record<string, unknown>
	>
	return rows.find((row) => row.app === 'keepiq' && row.key === 'passwork') ?? null
}

test.describe('Passwork source template (passwork-source REQ-PWK-002)', () => {
	test.beforeAll(async ({ request }) => {
		mock = http.createServer((req, res) => {
			const path = String(req.url ?? '')
			seen.push({
				method: String(req.method),
				path,
				authorization: String(req.headers.authorization ?? ''),
				responseFormat: String(req.headers['x-response-format'] ?? ''),
			})
			if (req.method === 'GET' && path.startsWith('/api/v1/vaults')) {
				res.writeHead(200, { 'content-type': 'application/json' })
				res.end(
					JSON.stringify({
						status: 'success',
						data: [{ id: 'v-1', name: BODY_MARKER }],
					}),
				)
				return
			}
			res.writeHead(404, { 'content-type': 'application/json' })
			res.end('{}')
		})
		await new Promise<void>((resolve) => mock?.listen(0, '127.0.0.1', resolve))
		mockUrl = `http://127.0.0.1:${(mock.address() as AddressInfo).port}`

		const row = await passworkRow(request)
		if (row === null) {
			return
		}
		connectionId = idOf(row)

		// One inject-only credential holds the token pair; the source only names it.
		const created = await request.post(CREDENTIALS, {
			failOnStatusCode: false,
			headers: await withRequestToken(request),
			data: {
				name: RUN,
				provider: 'generic-bearer',
				allowedApps: ['integriq'],
				secret: JSON.stringify({
					accessToken: ACCESS_TOKEN,
					refreshToken: REFRESH_TOKEN,
				}),
			},
		})
		expect(
			created.status(),
			`creating the credential: ${await created.text()}`,
		).toBeLessThan(300)
		credentialId = idOf((await created.json()) as Record<string, unknown>)
		expect(credentialId).not.toBe('')
	})

	test.afterAll(async ({ request }) => {
		await new Promise<void>((resolve) =>
			mock === null ? resolve() : mock.close(() => resolve()),
		)
		const headers = await withRequestToken(request)
		if (connectionId !== '' && sourceId !== '') {
			// Back to unlinked, so the next run links again.
			await request.patch(`${OR_BASE}/app_connection/${connectionId}`, {
				failOnStatusCode: false,
				headers,
				data: { source: null, status: 'unconfigured', lastProbe: null },
			})
			await request.delete(`${OR_BASE}/source/${sourceId}`, {
				failOnStatusCode: false,
				headers,
			})
		}
		if (credentialId !== '') {
			await request.delete(`${CREDENTIALS}/${credentialId}`, {
				failOnStatusCode: false,
				headers,
			})
		}
	})

	// @e2e passwork-source::an-administrator-links-keepiqs-passwork-connection
	test('Add integration links the Passwork template and the probe reads the vaults', async ({
		page,
		request,
	}) => {
		test.skip(
			connectionId === '',
			'keepiq is not installed here, so no passwork connection is declared',
		)
		const before = await passworkRow(request)
		test.skip(
			Boolean(before?.source),
			'the passwork connection is already linked on this instance; afterAll of an earlier run did not unlink it',
		)

		const sink = trackErrors(page)
		await navTo(page, 'App connections', '/connections')
		await page
			.getByRole('button', { name: /Actions/i })
			.first()
			.click()
		await page
			.getByRole('menuitem', { name: /Add integration/i })
			.first()
			.click()

		const dialog = appDialog(page)
		await expect(dialog).toBeVisible({ timeout: 10_000 })
		const connectionSelect = dialog
			.getByTestId('link-source-connection')
			.locator('input')
			.first()
		await connectionSelect.click()
		await connectionSelect.fill('Passwork')
		// The one match is highlighted; Enter picks it, as a keyboard user would.
		await expect(page.getByText(/sync \(keepiq\)/).first()).toBeVisible()
		await connectionSelect.press('Enter')
		await expect(dialog.getByTestId('link-source-connection')).toContainText(
			'Passwork sync',
		)

		// The connection declares the template, so the dialog offers it.
		const template = dialog.getByRole('radio', {
			name: /from the template passwork/i,
		})
		await expect(template).toBeVisible()
		await template.check({ force: true })
		await expect(template).toBeChecked()
		await dialog.getByTestId('link-source-save').click()

		// Linked at once. The template ships disabled with no URL, so this first probe fails.
		await expect(dialog.getByTestId('link-source-probe')).toContainText(
			'Linked',
			{ timeout: 30_000 },
		)

		const linked = await passworkRow(request)
		sourceId = String(linked?.source ?? '')
		expect(sourceId, 'the row names the new source').not.toBe('')

		// The base URL and the token pair: the location, and the credential that holds the pair.
		const sourceResp = await request.get(`${OR_BASE}/source/${sourceId}`)
		const source = (await sourceResp.json()) as Record<string, unknown>
		expect(source.auth).toBe('passwork-session')
		const configuration = (source.configuration ?? {}) as Record<string, unknown>
		expect(configuration.probeEndpoint).toBe('/api/v1/vaults')
		const configured = await request.patch(`${OR_BASE}/source/${sourceId}`, {
			failOnStatusCode: false,
			headers: await withRequestToken(request),
			data: {
				location: mockUrl,
				isEnabled: true,
				configuration: {
					...configuration,
					authentication: { credentialId },
				},
			},
		})
		expect(
			configured.status(),
			`configuring the source: ${await configured.text()}`,
		).toBeLessThan(300)

		seen.length = 0
		const probed = await request.post(`${APP_API}/connections/probe`, {
			failOnStatusCode: false,
			headers: await withRequestToken(request),
			data: { app: 'keepiq' },
		})
		expect(probed.status(), `probing keepiq: ${await probed.text()}`).toBe(200)

		// The probe reads the vault list with the access token, in the raw format.
		const vaultReads = seen.filter(
			(req) => req.method === 'GET' && req.path.startsWith('/api/v1/vaults'),
		)
		expect(
			vaultReads.length,
			`the mock saw: ${JSON.stringify(seen)}`,
		).toBeGreaterThan(0)
		expect(vaultReads[0].authorization).toBe(`Bearer ${ACCESS_TOKEN}`)
		expect(vaultReads[0].responseFormat).toBe('raw')

		const after = await passworkRow(request)
		expect(after?.status, JSON.stringify(after?.lastProbe)).toBe('configured')

		// No body kept: neither the row nor any call record of the source holds the answer.
		expect(JSON.stringify(after)).not.toContain(BODY_MARKER)
		const logs = await request.get(
			`${OR_BASE}/call_log?source=${sourceId}&_limit=50`,
			{
				failOnStatusCode: false,
			},
		)
		if (logs.status() === 200) {
			expect(await logs.text()).not.toContain(BODY_MARKER)
		}

		assertNoAppErrors(sink)
	})
})
