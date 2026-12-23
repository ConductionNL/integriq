/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec coverage: openspec/changes/archive/2026-12-20-github-app-connection/specs/github-app-connection/spec.md
 * (REQ-GHA-002, the connection test on the Connections tab).
 *
 * Drives GitHubAppConnectionSettings (src/views/admin/GitHubAppConnectionSettings.vue),
 * section GitHub App connection on the Connections tab of the admin settings.
 *
 * An administrator tests a credential id that names no connection and sees the
 * test fail at step `credential` with what to check. A passing test needs a
 * real GitHub App; PHPUnit's GitHubAppConnectionTest runs it against recorded
 * GitHub answers and tests/vitest/githubAppConnectionSettings.spec.js renders
 * the App, its permissions, repositories and warnings.
 */

import { expect, test } from '@playwright/test'

const RUN = Date.now().toString(36)

test.describe('github App connection', () => {
	// @e2e github-app-connection::the-connections-tab-names-the-failing-step
	test('the section names the step a connection test failed at', async ({
		page,
	}) => {
		await page.goto('/index.php/settings/admin/integriq#connections', {
			waitUntil: 'domcontentloaded',
		})
		await expect(page.getByTestId('github-app-connection')).toBeVisible({
			timeout: 20_000,
		})
		// NcTextField forwards data-testid to the input itself.
		await page.getByTestId('github-app-credential').fill(`e2e-missing-${RUN}`)
		await page.getByTestId('github-app-test').click()
		const failed = page.getByTestId('github-app-failed')
		await expect(failed).toBeVisible({ timeout: 20_000 })
		await expect(failed).toContainText('credential')
		await expect(page.getByTestId('github-app-ok')).toHaveCount(0)
	})
})
