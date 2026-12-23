/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec coverage: openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md
 * (REQ-ITS-009, the admin screen).
 *
 * Drives IssueTrackerSyncSettings (src/views/admin/IssueTrackerSyncSettings.vue),
 * section Issue sync on the Connections tab of the admin settings.
 *
 * An administrator stores a dry-run configuration through the screen's API,
 * opens the Connections tab of the admin settings and sees it back with the dry-run warning and the journal
 * sections: the last run, the conflicts and the logins without a user. The
 * counts, the conflict values and the unmapped login themselves come from a
 * real poll run, which needs a GitHub App; the vitest spec
 * tests/vitest/issueTrackerSyncPage.spec.js renders them from a recorded
 * journal, and PHPUnit's IssueSyncJournalTest fills that journal end to end.
 */

import { expect, test } from '@playwright/test'
import { APP_BASE } from './spec-coverage/_helpers.ts'

const SETTINGS = `${APP_BASE}/api/issue-tracker/settings`
const RUN = Date.now().toString(36)
const REPOSITORY = `example-org/e2e-${RUN}`

test.describe('issue sync settings', () => {
	let previous: Record<string, unknown> = {}

	test.beforeAll(async ({ playwright, baseURL }) => {
		const api = await playwright.request.newContext({
			baseURL: baseURL!,
			httpCredentials: {
				username: process.env.NC_ADMIN_USER ?? 'admin',
				password: process.env.NC_ADMIN_PASS ?? 'admin',
			},
			extraHTTPHeaders: { 'OCS-APIRequest': 'true' },
		})
		const read = await api.get(SETTINGS)
		expect(read.status(), await read.text()).toBe(200)
		previous = (await read.json()).configuration ?? {}
		const write = await api.put(SETTINGS, {
			data: {
				configuration: {
					repositories: [REPOSITORY],
					dryRun: true,
					statusMap: {
						Afgehandeld: { state: 'closed', state_reason: 'completed' },
					},
				},
			},
		})
		expect(write.status(), await write.text()).toBe(200)
		await api.dispose()
	})

	test.afterAll(async ({ playwright, baseURL }) => {
		const api = await playwright.request.newContext({
			baseURL: baseURL!,
			httpCredentials: {
				username: process.env.NC_ADMIN_USER ?? 'admin',
				password: process.env.NC_ADMIN_PASS ?? 'admin',
			},
			extraHTTPHeaders: { 'OCS-APIRequest': 'true' },
		})
		await api.put(SETTINGS, {
			data: { configuration: previous },
			failOnStatusCode: false,
		})
		await api.dispose()
	})

	// @e2e issue-tracker-sync::an-administrator-sees-the-last-run-and-its-conflicts
	test('the screen shows the configuration and the journal of the last run', async ({
		page,
	}) => {
		await page.goto('/index.php/settings/admin/integriq#connections', {
			waitUntil: 'domcontentloaded',
		})
		await expect(page.getByTestId('issue-sync-page')).toBeVisible({
			timeout: 20_000,
		})
		await expect(page.getByTestId('issue-sync-dry-run')).toBeVisible()
		// NcTextArea forwards data-testid to the textarea itself.
		await expect(page.getByTestId('issue-sync-repositories')).toHaveValue(
			REPOSITORY,
		)
		await expect(page.getByTestId('issue-sync-last-run')).toBeVisible()
		await expect(page.getByTestId('issue-sync-conflicts')).toBeVisible()
		await expect(page.getByTestId('issue-sync-unmapped')).toBeVisible()
	})
})
