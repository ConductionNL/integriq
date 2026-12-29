/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec coverage: openspec/changes/integrations-as-flow-configuration (task 7.5, the generic app
 * registration that replaces the GitHub App screen; ConductionNL/integriq#5633).
 *
 * Drives SourceAppRegistrationPanel (src/components/SourceAppRegistrationPanel.vue) on the source
 * page of a source made from the GitHub App template. GitHub itself is never reached: the form
 * post to github.com is intercepted and answered with a stub page. The personal account is chosen,
 * so the start step makes no owner check against api.github.com. Converting a real code needs a
 * real app; PHPUnit's AppRegistrationTest runs the callback against a recorded answer.
 *
 * The Connections tab's GitHub App section (src/views/admin/GitHubAppSettings.vue) draws the same
 * panel for the `github-app` source: the one way to create the GitHub App (integriq#5809,
 * openspec/specs/github-app-connection/spec.md REQ-GHA-011).
 */

import type { APIRequestContext } from '@playwright/test'

import { expect, test } from '@playwright/test'
import { readFileSync } from 'node:fs'
import { join } from 'node:path'

const OBJECTS = '/index.php/apps/openregister/api/objects/integriq'
const TEMPLATE = join(__dirname, '..', '..', 'configurations', 'github-app', 'sources', 'github-app.json')

// A cookie-session API call without this header fails Nextcloud's CSRF check (412).
test.use({ extraHTTPHeaders: { 'OCS-APIRequest': 'true' } })

/**
 * Seed a disabled source with the GitHub App template's configuration.
 *
 * @param request The API context.
 * @param slug An optional slug, `github-app` for the source the Connections tab registers.
 * @return The source object id.
 */
async function seedSource(request: APIRequestContext, slug?: string): Promise<string> {
	const template = JSON.parse(readFileSync(TEMPLATE, 'utf8'))
	const resp = await request.post(`${OBJECTS}/source`, {
		data: {
			...(slug ? { slug } : {}),
			name: 'e2e app registration ' + Date.now(),
			version: '1.0.0',
			location: template.location,
			type: 'api',
			isEnabled: false,
			configuration: template.configuration,
		},
		failOnStatusCode: false,
	})
	expect(resp.status(), 'seeding a source must succeed').toBeLessThan(300)
	const body = await resp.json()
	return String(body.id ?? body.uuid ?? body['@self']?.id)
}

test.describe('a source registers its provider app', () => {
	let sourceId = ''

	test.beforeEach(async ({ request }) => {
		sourceId = await seedSource(request)
	})

	test.afterEach(async ({ request }) => {
		if (sourceId !== '') {
			await request.delete(`${OBJECTS}/source/${sourceId}`, { failOnStatusCode: false })
		}
	})

	test('Register app posts the template manifest to the provider with the callback on the source', async ({ page }) => {
		let posted: { url: string, body: string } | null = null
		await page.route('https://github.com/**', async (route) => {
			posted = { url: route.request().url(), body: route.request().postData() ?? '' }
			await route.fulfill({ contentType: 'text/html', body: '<html><body>provider stub</body></html>' })
		})

		await page.goto(`/index.php/apps/integriq/sources/${sourceId}`, { waitUntil: 'domcontentloaded' })
		// The detail page sets its own data-testid on the section's root, so the panel is found by its parts.
		await expect(page.getByTestId('source-app-registration-form')).toBeAttached({ timeout: 20_000 })
		await expect(page.getByTestId('source-app-registration-none')).toBeAttached()
		await page.getByTestId('source-app-registration-start').scrollIntoViewIfNeeded()

		await page.getByTestId('source-app-registration-owner-user').check()
		await page.getByTestId('source-app-registration-start').click()
		await expect(page.locator('body')).toContainText('provider stub', { timeout: 20_000 })

		expect(posted).not.toBeNull()
		const { url, body } = posted as unknown as { url: string, body: string }
		expect(url).toMatch(/^https:\/\/github\.com\/settings\/apps\/new\?state=[0-9A-Za-z_-]+$/)
		const manifest = JSON.parse(new URLSearchParams(body).get('manifest') ?? '{}')
		expect(manifest.public).toBe(false)
		expect(manifest.default_permissions).toEqual({ issues: 'write', metadata: 'read' })
		expect(manifest.redirect_url).toContain(`/apps/integriq/api/sources/${sourceId}/app-registration/callback`)
	})

	test('a callback without a state the start step issued connects nothing', async ({ page }) => {
		await page.goto(
			`/index.php/apps/integriq/api/sources/${sourceId}/app-registration/callback?code=e2e-code&state=not-issued`,
			{ waitUntil: 'domcontentloaded' },
		)
		await page.goto(`/index.php/apps/integriq/sources/${sourceId}`, { waitUntil: 'domcontentloaded' })
		await expect(page.getByTestId('source-app-registration-form')).toBeAttached({ timeout: 20_000 })
		await expect(page.getByTestId('source-app-registration-none')).toBeAttached()
		await expect(page.getByTestId('source-app-registration-connected')).toHaveCount(0)
	})
})

test.describe('the Connections tab registers the github-app source', () => {
	let sourceId = ''

	test.beforeEach(async ({ request }) => {
		sourceId = await seedSource(request, 'github-app')
	})

	test.afterEach(async ({ request }) => {
		if (sourceId !== '') {
			await request.delete(`${OBJECTS}/source/${sourceId}`, { failOnStatusCode: false })
		}
	})

	// @e2e github-app-connection::register-app-on-the-connections-tab-posts-the-github-app-manifest-to-github
	test('Register app on the Connections tab posts the github-app manifest to GitHub', async ({ page }) => {
		let posted: { url: string, body: string } | null = null
		await page.route('https://github.com/**', async (route) => {
			posted = { url: route.request().url(), body: route.request().postData() ?? '' }
			await route.fulfill({ contentType: 'text/html', body: '<html><body>provider stub</body></html>' })
		})

		await page.goto('/index.php/settings/admin/integriq#connections', { waitUntil: 'domcontentloaded' })
		await expect(page.getByTestId('github-app-settings')).toBeAttached({ timeout: 20_000 })
		await expect(page.getByTestId('source-app-registration-form')).toBeAttached({ timeout: 20_000 })
		await page.getByTestId('source-app-registration-start').scrollIntoViewIfNeeded()

		await page.getByTestId('source-app-registration-owner-user').check()
		await page.getByTestId('source-app-registration-start').click()
		await expect(page.locator('body')).toContainText('provider stub', { timeout: 20_000 })

		expect(posted).not.toBeNull()
		const { url, body } = posted as unknown as { url: string, body: string }
		expect(url).toMatch(/^https:\/\/github\.com\/settings\/apps\/new\?state=[0-9A-Za-z_-]+$/)
		const manifest = JSON.parse(new URLSearchParams(body).get('manifest') ?? '{}')
		expect(manifest.default_permissions).toEqual({ issues: 'write', metadata: 'read' })
		expect(manifest.redirect_url).toMatch(/\/apps\/integriq\/api\/sources\/[^/]+\/app-registration\/callback$/)
	})

	// @e2e github-app-connection::a-refused-callback-comes-back-to-the-connections-tab-with-the-reason
	test('a refused callback comes back to the Connections tab with the reason', async ({ page }) => {
		await page.goto(
			`/index.php/apps/integriq/api/sources/${sourceId}/app-registration/callback?code=e2e-code&state=not-issued`,
			{ waitUntil: 'domcontentloaded' },
		)
		await expect(page).toHaveURL(/\/settings\/admin\/integriq\?appRegistrationError=.+#connections$/, { timeout: 20_000 })
		await expect(page.getByTestId('github-app-outcome')).toBeVisible({ timeout: 20_000 })
	})
})
