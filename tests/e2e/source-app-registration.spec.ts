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
 * @return The source object id.
 */
async function seedSource(request: APIRequestContext): Promise<string> {
	const template = JSON.parse(readFileSync(TEMPLATE, 'utf8'))
	const resp = await request.post(`${OBJECTS}/source`, {
		data: {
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
