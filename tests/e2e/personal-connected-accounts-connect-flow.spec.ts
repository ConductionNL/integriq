/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec coverage: openspec/changes/archive/2026-11-30-sources-per-user-oauth/specs/http-call-engine/spec.md
 * (REQ-PUOA-001 to 003), through the credential broker's REAL connect flow.
 * This is the run task 3 of that change owes: personal-connected-accounts.spec.ts
 * answers the broker in the browser, this one does not.
 *
 * What a user does here: they call an endpoint on a source that calls with
 * each user's own account, and get the connect prompt. They start the
 * connection at the broker, sign in at the provider, and come back connected.
 * Their next call goes out with their own token and answers. They disconnect
 * the account in the app's settings dialog, and the call after that asks them
 * to connect again.
 *
 * NEEDS A MOCK PROVIDER, so it is skipped unless INTEGRIQ_E2E_MOCK_OAUTH_ORIGIN
 * names one. The broker only connects to an https origin with a public-looking
 * domain name, so the provider is a Mastodon stand-in
 * (tests/e2e/support/mock-mastodon-oauth.py): Mastodon is the catalogue's
 * per-instance provider, which registers its client at the instance itself, so
 * no client id has to be configured on the server. To stage it:
 *
 *   - point a name such as oauth-mock.example.org at 127.0.0.1 in /etc/hosts;
 *   - give it a certificate from a CA that Nextcloud trusts
 *     (`occ security:certificates:import ca.crt`);
 *   - set `allow_local_remote_servers` to true, and keep that name out of any
 *     outbound proxy (NO_PROXY) for the web server process;
 *   - run the mock on port 443:
 *     `python3 tests/e2e/support/mock-mastodon-oauth.py <dir with srv.crt and srv.key>`;
 *   - INTEGRIQ_E2E_MOCK_OAUTH_ORIGIN=https://oauth-mock.example.org
 *
 * Runs as the admin the global setup logs in. The source, the endpoint and the
 * token set are made under this run's marker and removed afterwards.
 */

import type { APIRequestContext, Page } from '@playwright/test'

import { expect, test } from '@playwright/test'
import { gotoAppRoute } from './support/appRoot.ts'
import { appDialog } from './support/dialogs.ts'

const OR_BASE = '/index.php/apps/openregister/api/objects/integriq'
const API_BASE = '/index.php/apps/integriq/api'
const CREDENTIALS = '/index.php/apps/openregister/api/credentials'
const HEADERS = { 'OCS-APIRequest': 'true' }

/** The mock provider's origin, or empty when none is staged. */
const MOCK_ORIGIN = (process.env.INTEGRIQ_E2E_MOCK_OAUTH_ORIGIN ?? '').replace(
	/\/+$/,
	'',
)

/** The catalogue's per-instance OAuth2 provider. */
const PROVIDER = 'mastodon'

/** One run's marker, so reruns never meet each other's objects. */
const RUN = `e2e-puoa-flow-${Date.now().toString(36)}`

/** The gateway path, below `/api/endpoint/`. */
const ENDPOINT_PATH = `${RUN}/me`

/** The name the mock provider gives the signed-in account. */
const MOCK_ACCOUNT = 'mockuser'

const cleanup: Array<{ schema: string; id: string }> = []

/**
 * Create one object through OpenRegister's object API and remember it for cleanup.
 *
 * @param request The request fixture.
 * @param schema  The schema slug.
 * @param data    The object.
 * @return The object's OpenRegister id.
 */
async function seedObject(
	request: APIRequestContext,
	schema: string,
	data: Record<string, unknown>,
): Promise<string> {
	const resp = await request.post(`${OR_BASE}/${schema}`, {
		failOnStatusCode: false,
		headers: HEADERS,
		data,
	})
	expect([200, 201], `seeding a ${schema}: ${await resp.text()}`).toContain(
		resp.status(),
	)
	const body = await resp.json()
	const id = body.id ?? body.uuid ?? body['@self']?.id
	expect(typeof id, `the seeded ${schema} has an id`).toBe('string')
	cleanup.push({ schema, id: id as string })

	return id as string
}

/**
 * Call the per-user endpoint as the signed-in user.
 *
 * @param request A request context carrying the user's session.
 * @return The status and the parsed body.
 */
async function callEndpoint(
	request: APIRequestContext,
): Promise<{ status: number; body: Record<string, any> }> {
	const resp = await request.get(`${API_BASE}/endpoint/${ENDPOINT_PATH}`, {
		headers: HEADERS,
		failOnStatusCode: false,
	})
	const text = await resp.text()
	let body: Record<string, any>
	try {
		body = JSON.parse(text)
	} catch {
		body = { raw: text }
	}

	return { status: resp.status(), body }
}

/**
 * The signed-in user's personal token sets at the mock provider.
 *
 * @param request A request context carrying the user's session.
 * @return The credential listings.
 */
async function mockAccounts(
	request: APIRequestContext,
): Promise<Array<Record<string, any>>> {
	const resp = await request.get(CREDENTIALS, { headers: HEADERS })
	expect(resp.ok(), "the broker lists the caller's credentials").toBe(true)
	const results = ((await resp.json()).results ?? []) as Array<Record<string, any>>

	return results.filter(
		(c) =>
			c.provider === PROVIDER
			&& c.kind === 'oauth2-token-set'
			&& String(c.status ?? '') !== 'disabled'
			&& JSON.stringify(c).includes(
				new URL(MOCK_ORIGIN || 'https://none.invalid').host,
			),
	)
}

/**
 * Open the app's settings dialog through "Personal settings" in the
 * navigation's settings foldout.
 *
 * @param page The page.
 * @return Nothing; the dialog is open afterwards.
 */
async function openPersonalSettings(page: Page): Promise<void> {
	await gotoAppRoute(page, '/')
	const nav = page.getByTestId('cn-nav')
	const entry = nav.getByTestId('cn-nav-personal-settings')
	await expect(nav.getByTestId('cn-nav-settings')).toBeAttached({
		timeout: 30_000,
	})
	if ((await entry.isVisible().catch(() => false)) === false) {
		await nav.getByTestId('cn-nav-settings').getByRole('button').first().click()
	}
	await entry.click()
	await expect(appDialog(page), 'the settings dialog opens').toBeVisible({
		timeout: 15_000,
	})
}

test.describe('sources-per-user-oauth: connecting an account through the broker', () => {
	test.describe.configure({ mode: 'serial' })
	// The mock provider's certificate comes from a sandbox CA the browser does
	// not know; Nextcloud itself verifies it against the imported CA.
	test.use({ ignoreHTTPSErrors: true })

	test.skip(
		MOCK_ORIGIN === '',
		'needs a mock OAuth provider: set INTEGRIQ_E2E_MOCK_OAUTH_ORIGIN (see the header)',
	)

	test.beforeAll(async ({ request }) => {
		const sourceId = await seedObject(request, 'source', {
			name: `E2E mastodon ${RUN}`,
			description:
				'Seeded by tests/e2e/personal-connected-accounts-connect-flow.spec.ts',
			type: 'api',
			location: `${MOCK_ORIGIN}/api/v1`,
			isEnabled: true,
			configuration: {
				authentication: {
					credentialRef: { provider: PROVIDER, perUser: true },
				},
			},
		})
		await seedObject(request, 'endpoint', {
			name: `E2E my account ${RUN}`,
			description:
				'Seeded by tests/e2e/personal-connected-accounts-connect-flow.spec.ts',
			endpoint: ENDPOINT_PATH,
			// A read the catalogue's Mastodon allow-rules permit.
			upstreamPath: '/accounts/verify_credentials',
			method: 'GET',
			targetType: 'api',
			targetId: sourceId,
			rules: [],
			conditions: [],
		})
	})

	test.afterAll(async ({ request }) => {
		// Whatever this run connected and did not disconnect, then the endpoint
		// and the source it calls.
		if (MOCK_ORIGIN !== '') {
			for (const account of await mockAccounts(request)) {
				await request.delete(`${CREDENTIALS}/oauth2/${account.id}`, {
					failOnStatusCode: false,
					headers: HEADERS,
				})
			}
		}
		for (const { schema, id } of cleanup.splice(0).reverse()) {
			await request.delete(`${OR_BASE}/${schema}/${id}`, {
				failOnStatusCode: false,
				headers: HEADERS,
			})
		}
	})

	// @e2e http-call-engine::a-user-disconnects-an-account
	test('a user connects their own account, calls with it, and disconnects it again', async ({
		page,
	}) => {
		test.setTimeout(180_000)
		const request = page.request

		expect(
			await mockAccounts(request),
			'the run starts without an account at the mock provider',
		).toEqual([])

		// 1. No account yet: the connect prompt, pointing at the broker.
		const before = await callEndpoint(request)
		expect(
			before.status,
			`an unconnected user gets the connect prompt: ${JSON.stringify(before.body)}`,
		).toBe(401)
		expect(String(before.body.type ?? '')).toMatch(/connect-account-required$/)
		expect(before.body.provider).toBe(PROVIDER)
		const connectUrl = String(before.body.connectUrl ?? '')
		expect(connectUrl, "the prompt names the broker's connect start").toContain(
			'/apps/openregister/api/credentials/oauth2/start',
		)

		// 2. The user starts the connection where the prompt says, naming their instance.
		const started = await request.post(connectUrl, {
			headers: HEADERS,
			data: { instanceBaseUrl: MOCK_ORIGIN },
			failOnStatusCode: false,
		})
		expect(
			started.status(),
			`the broker starts the connection: ${await started.text()}`,
		).toBe(200)
		const authorizationUrl = String(
			(await started.json()).authorizationUrl ?? '',
		)
		expect(
			authorizationUrl.startsWith(`${MOCK_ORIGIN}/oauth/authorize`),
			`the user is sent to their provider: ${authorizationUrl}`,
		).toBe(true)

		// 3. They sign in at the provider, which sends them back to the broker.
		await page.goto(authorizationUrl)
		await expect
			.poll(async () => (await mockAccounts(request)).length, {
				message: 'the broker stored the account the provider granted',
				timeout: 30_000,
			})
			.toBe(1)
		const [account] = await mockAccounts(request)
		expect(
			JSON.stringify(account),
			'no token value reaches the listing',
		).not.toMatch(/mock-(at|rt)-/)

		// 4. Their next call goes out with their own token.
		const connected = await callEndpoint(request)
		expect(
			connected.status,
			`a connected user's call answers: ${JSON.stringify(connected.body)}`,
		).toBe(200)
		// The endpoint has no mapping, so it answers the call envelope with the
		// provider's own answer in `body`. The mock answers 401 to any token it
		// did not issue, so this 200 also proves the user's own token went out.
		const upstream = JSON.parse(String(connected.body.body ?? '{}'))
		expect(
			upstream.acct,
			"the provider answered for the user's own account",
		).toBe(MOCK_ACCOUNT)

		// 5. They disconnect it in the app's settings dialog.
		await openPersonalSettings(page)
		const dialog = appDialog(page)
		await expect(
			dialog.getByText('Connected accounts', { exact: true }).first(),
		).toBeVisible({ timeout: 15_000 })
		const disconnect = dialog.getByRole('button', { name: /^Disconnect / })
		await expect(
			disconnect,
			'the dialog lists the connected account',
		).toHaveCount(1, {
			timeout: 15_000,
		})
		await disconnect.click()
		await expect(
			dialog.getByText('You have not connected an account yet.'),
			'the account is gone from the list',
		).toBeVisible({ timeout: 15_000 })
		await expect
			.poll(async () => (await mockAccounts(request)).length, {
				message: 'the broker no longer holds the account',
			})
			.toBe(0)

		// 6. The call after that asks them to connect again.
		const after = await callEndpoint(request)
		expect(
			after.status,
			`a disconnected user gets the connect prompt again: ${JSON.stringify(after.body)}`,
		).toBe(401)
		expect(String(after.body.type ?? '')).toMatch(/connect-account-required$/)
	})
})
