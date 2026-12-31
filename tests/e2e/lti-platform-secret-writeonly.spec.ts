/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec coverage: openspec/specs/adapter-configuration/spec.md (REQ-ACS-001,
 * "a write-only secret is accepted and never shown").
 *
 * `lib/Settings/register.d/99-lti-platform-secrets-writeonly.json` marks the
 * LTI platform's `signingKeys` write-only: each entry carries the private key
 * (`privateKeySecret`). The test seeds a platform whose signing key carries a
 * marker secret, proves the write was accepted (the platform's public JWKS,
 * which LtiKeyService reads past the write-only boundary, lists the key's
 * kid), then opens the platform's detail page and asserts that no response
 * the page receives, and nothing rendered on it, contains the marker. A second
 * write replaces the key, and the JWKS follows: the field takes a new value.
 */

import type { Page, Response } from '@playwright/test'
import type { ApiClient } from './workflows/_fixture.ts'

import { expect, test } from '@playwright/test'
import { APP_BASE } from './spec-coverage/_helpers.ts'
import { resolveAppRoot } from './support/appRoot.ts'
import {
	createObject,
	deleteObject,
	idOf,
	makeApiClient,
	updateObject,
} from './workflows/_fixture.ts'

const RUN = `e2e-ltiwo-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 6)}`

/**
 * One signing key entry whose private half is a recognisable marker.
 *
 * @param kid    The key id.
 * @param secret The marker standing in for the private key.
 * @return The `signingKeys` entry.
 */
function signingKey(kid: string, secret: string): Record<string, unknown> {
	return {
		kid,
		algorithm: 'RS256',
		status: 'active',
		publicJwk: {
			kty: 'RSA',
			kid,
			alg: 'RS256',
			use: 'sig',
			n: 'AQAB',
			e: 'AQAB',
		},
		privateKeySecret: secret,
	}
}

/**
 * The kids the platform's public JWKS lists.
 *
 * @param api  The API client.
 * @param uuid The platform's uuid.
 * @return The kids.
 */
async function publishedKids(api: ApiClient, uuid: string): Promise<string[]> {
	const resp = await api.request.get(
		`${APP_BASE}/.well-known/lti/lti_platform/${uuid}/jwks.json`,
		{ failOnStatusCode: false },
	)
	expect(resp.status(), await resp.text()).toBe(200)
	const body = (await resp.json()) as { keys: Array<{ kid?: string }> }

	return body.keys.map((key) => String(key.kid))
}

/**
 * Record every text body the page receives.
 *
 * @param page The page.
 * @return The bodies seen so far, filled as responses arrive.
 */
function recordBodies(page: Page): Promise<string>[] {
	const bodies: Promise<string>[] = []
	page.on('response', (response: Response) => {
		bodies.push(response.text().catch(() => ''))
	})

	return bodies
}

test.describe('LTI platform: the write-only signing key', () => {
	let api: ApiClient
	const created: string[] = []

	test.beforeAll(async ({ browser, baseURL }) => {
		api = await makeApiClient(browser, baseURL!)
	})

	test.afterAll(async () => {
		for (const id of created) {
			await deleteObject(api, 'lti_platform', id)
		}
		await api?.dispose()
	})

	test('the key is accepted, published as public JWK, and its secret never reaches the page', async ({
		page,
	}) => {
		// @e2e adapter-configuration::a-write-only-secret-is-accepted-and-never-shown
		const secret = `${RUN}-private-key-material`
		const platform = await createObject(api, 'lti_platform', {
			name: `${RUN} platform`,
			description: 'lti-platform-secret-writeonly e2e fixture, safe to delete',
			issuer: `https://${RUN}.example.org`,
			clientId: `${RUN}-client`,
			authLoginUrl: `https://${RUN}.example.org/auth`,
			authTokenUrl: `https://${RUN}.example.org/token`,
			jwksUri: `https://${RUN}.example.org/jwks`,
			signingKeys: [signingKey(`${RUN}-kid-1`, secret)],
		})
		const id = idOf(platform)
		created.push(id)
		expect(JSON.stringify(platform)).not.toContain(secret)

		// Accepted: the stored key is the one the platform publishes.
		expect(await publishedKids(api, id)).toEqual([`${RUN}-kid-1`])

		// Never shown: not in any response the detail page receives, not on the page.
		const bodies = recordBodies(page)
		const root = await resolveAppRoot(page)
		await page.goto(`${root}/lti-platforms/${id}`, {
			waitUntil: 'domcontentloaded',
		})
		await expect(
			page
				.getByRole('main')
				.getByText(`https://${RUN}.example.org`, { exact: true })
				.first(),
		).toBeVisible({ timeout: 30_000 })
		// The page is loaded once a response carries the platform's client id
		// (ADR-074 rule 4: a network-quiet wait never settles on Nextcloud).
		await expect
			.poll(async () =>
				(await Promise.all(bodies)).some((body) =>
					body.includes(`${RUN}-client`),
				),
			)
			.toBe(true)
		const received = await Promise.all(bodies)
		expect(received.some((body) => body.includes(`${RUN}-client`))).toBe(true)
		expect(received.filter((body) => body.includes(secret))).toEqual([])
		expect(await page.content()).not.toContain(secret)

		// A new value is taken: the replaced key is the one published now.
		const replaced = await updateObject(api, 'lti_platform', id, {
			name: `${RUN} platform`,
			issuer: `https://${RUN}.example.org`,
			clientId: `${RUN}-client`,
			signingKeys: [signingKey(`${RUN}-kid-2`, `${secret}-2`)],
		})
		expect(JSON.stringify(replaced)).not.toContain(`${secret}-2`)
		expect(await publishedKids(api, id)).toEqual([`${RUN}-kid-2`])
	})
})
