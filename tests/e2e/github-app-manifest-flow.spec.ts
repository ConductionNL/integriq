import { expect, test } from '@playwright/test'
/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec coverage: openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md
 * (REQ-GHA-005 Create GitHub App, REQ-GHA-006 the nonce-guarded callbacks).
 *
 * Drives GitHubAppCreate (src/views/admin/GitHubAppCreate.vue) on the
 * Connections tab. GitHub itself is never reached: the form post to
 * github.com is intercepted and answered with a stub page, and the callback
 * is called the way GitHub's redirect would call it. The conversion of a real
 * code needs a real App; PHPUnit's GitHubAppManifestFlowTest runs it against a
 * recorded GitHub answer.
 *
 * An organisation owner is looked up at GitHub by the server before the
 * browser leaves (REQ-GHA-009), and that lookup fails closed. The test stack
 * cannot make it answer "Organization", so the manifest post is driven with a
 * personal owner, which is never looked up; the organisation form URL is
 * covered by PHPUnit (GitHubAppManifestFlowTest::testTheFormTargetsTheOwner).
 */
import { generateKeyPairSync } from 'node:crypto'

const SETTINGS = '/index.php/settings/admin/integriq#connections'

test.describe('github App one-click creation', () => {
	// @e2e github-app-connection::a-local-instance-creates-the-app-without-a-webhook
	// @e2e github-app-connection::a-personal-owner-and-a-registration-without-a-check-are-not-looked-up
	test('Create GitHub App posts a manifest with integriq URLs for a personal owner', async ({
		page,
	}) => {
		let posted: { url: string; body: string } | null = null
		await page.route('https://github.com/**', async (route) => {
			posted = {
				url: route.request().url(),
				body: route.request().postData() ?? '',
			}
			await route.fulfill({
				contentType: 'text/html',
				body: '<html><body>github stub</body></html>',
			})
		})

		await page.goto(SETTINGS, { waitUntil: 'domcontentloaded' })
		await expect(page.getByTestId('github-app-create')).toBeVisible({
			timeout: 20_000,
		})
		// NcCheckboxRadioSwitch hides its input behind the label: click the label.
		await page.getByText('My personal GitHub account', { exact: true }).click()
		await expect(
			page.getByRole('radio', { name: 'My personal GitHub account' }),
		).toBeChecked()
		await expect(page.getByTestId('github-app-organization')).toHaveCount(0)
		await page.getByTestId('github-app-create-button').click()
		await expect(page.locator('body')).toContainText('github stub', {
			timeout: 20_000,
		})

		expect(posted).not.toBeNull()
		const { url, body } = posted as unknown as { url: string; body: string }
		expect(url).toMatch(
			/^https:\/\/github\.com\/settings\/apps\/new\?state=[0-9a-f]{64}$/,
		)
		const manifest = JSON.parse(
			new URLSearchParams(body).get('manifest') ?? '{}',
		)
		expect(manifest.public).toBe(false)
		expect(manifest.default_permissions).toEqual({
			issues: 'write',
			metadata: 'read',
		})
		expect(manifest.redirect_url).toMatch(
			/\/apps\/integriq\/api\/github-app\/manifest\/callback$/,
		)
		expect(manifest.setup_url).toMatch(
			/\/apps\/integriq\/api\/github-app\/manifest\/installed$/,
		)
		// The test stack runs on localhost, which GitHub cannot reach: GitHub refuses such a
		// hook URL even when inactive, so the manifest carries no webhook and no events.
		expect(manifest).not.toHaveProperty('hook_attributes')
		expect(manifest).not.toHaveProperty('default_events')
	})

	test('an organisation the lookup does not confirm is refused before the browser leaves', async ({
		page,
	}) => {
		// A name no GitHub account uses: the lookup answers 404 where GitHub is reachable and
		// fails closed where it is not (REQ-GHA-009). Either way the start is refused.
		const organisation = 'integriq-e2e-no-such-org'
		const leftFor: string[] = []
		await page.route('https://github.com/**', async (route) => {
			leftFor.push(route.request().url())
			await route.abort()
		})

		await page.goto(SETTINGS, { waitUntil: 'domcontentloaded' })
		await expect(page.getByTestId('github-app-create')).toBeVisible({
			timeout: 20_000,
		})
		await page.getByTestId('github-app-organization').fill(organisation)
		await page.getByTestId('github-app-create-button').click()

		await expect(
			page.getByText(
				/No organisation called integriq-e2e-no-such-org exists\.|Could not check the organisation integriq-e2e-no-such-org, try again\./,
			),
		).toBeVisible({ timeout: 20_000 })
		await expect(page.getByTestId('github-app-organization')).toHaveValue(
			organisation,
		)
		expect(leftFor).toEqual([])
	})

	// @e2e github-app-connection::a-callback-without-a-valid-nonce-is-refused
	test('a callback whose state was not issued is refused and explained', async ({
		page,
	}) => {
		await page.goto(
			'/index.php/apps/integriq/api/github-app/manifest/callback?code=e2e-code&state=not-issued',
			{ waitUntil: 'domcontentloaded' },
		)
		await expect(page).toHaveURL(/settings\/admin\/integriq\?githubAppError=/)
		const banner = page.getByTestId('github-app-result')
		await expect(banner).toBeVisible({ timeout: 20_000 })
		await expect(banner).toContainText('Start again with Create GitHub App')
	})

	// @e2e github-app-connection::a-manual-connection-is-stored-and-tested
	test('an existing App is stored in the broker and tested', async ({ page }) => {
		// A throwaway key: the App ids below name no real App, so the test
		// runs and GitHub refuses the App, which the section reports.
		const { privateKey } = generateKeyPairSync('rsa', {
			modulusLength: 2048,
			privateKeyEncoding: { type: 'pkcs1', format: 'pem' },
			publicKeyEncoding: { type: 'spki', format: 'pem' },
		})
		await page.goto(SETTINGS, { waitUntil: 'domcontentloaded' })
		await expect(page.getByTestId('github-app-manual')).toBeVisible({
			timeout: 20_000,
		})
		await page.getByTestId('github-app-manual').locator('summary').click()
		await page.getByTestId('github-app-manual-app-id').fill('1')
		await page.getByTestId('github-app-manual-installation-id').fill('2')
		await page.getByTestId('github-app-manual-key').setInputFiles({
			name: 'e2e.pem',
			mimeType: 'application/x-pem-file',
			buffer: Buffer.from(privateKey),
		})
		await page.getByTestId('github-app-manual-save').click()

		// The new connection id lands in the credential field and the test runs.
		await expect(page.getByTestId('github-app-credential')).not.toHaveValue('', {
			timeout: 20_000,
		})
		await expect(
			page
				.getByTestId('github-app-failed')
				.or(page.getByTestId('github-app-ok')),
		).toBeVisible({ timeout: 30_000 })
		await expect(page.getByTestId('github-app-create-error')).toHaveCount(0)
	})
})
