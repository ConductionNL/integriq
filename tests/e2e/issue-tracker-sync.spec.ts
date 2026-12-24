/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec coverage: openspec/changes/integrations-as-flow-configuration/specs/issue-tracker-sync/spec.md
 * (REQ-ITS-009 as modified there, and REQ-ITS-021).
 *
 * Drives IssueSyncPointer (src/views/admin/IssueSyncPointer.vue), section
 * Issue sync on the Connections tab of the admin settings. GitHub issues sync
 * through the github-issues configuration package, so the old screen is gone
 * and the section points at the flows instead.
 */

import { expect, test } from '@playwright/test'

test.describe('issue sync settings', () => {
	// @e2e issue-tracker-sync::an-administrator-is-pointed-at-the-flows
	test('the section points at the flows and shows no old sync fields', async ({
		page,
	}) => {
		await page.goto('/index.php/settings/admin/integriq#connections', {
			waitUntil: 'domcontentloaded',
		})
		await expect(page.getByTestId('issue-sync-pointer')).toBeVisible({
			timeout: 20_000,
		})
		await expect(page.getByTestId('issue-sync-pointer-flows')).toHaveAttribute(
			'href',
			/\/apps\/integriq\/flows$/,
		)
		await expect(page.getByTestId('issue-sync-page')).toHaveCount(0)
		await expect(page.getByTestId('issue-sync-repositories')).toHaveCount(0)
	})
})
