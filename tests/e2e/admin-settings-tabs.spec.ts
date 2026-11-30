/*
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Spec coverage: openspec/changes/archive/2026-11-29-admin-settings-tabs/specs/admin-settings/spec.md
 * (REQ-AST-001 the admin settings page is one tabbed shell).
 *
 * What an administrator does here: open integriq's admin settings on its
 * second tab by link (#connections) and see the connection sections without
 * the version card, then open the page bare and land on General with the
 * version card first.
 */

import { expect, test } from '@playwright/test'

const ADMIN_SETTINGS_URL = '/index.php/settings/admin/integriq'

test.describe('admin settings tabs', () => {
	// @e2e admin-settings::a-link-opens-the-second-tab
	test('a link opens the second tab', async ({ page }) => {
		await page.goto(`${ADMIN_SETTINGS_URL}#connections`, {
			waitUntil: 'domcontentloaded',
		})

		await expect(page.getByTestId('cn-admin-settings-tabs')).toBeVisible()
		await expect(page.getByRole('tab', { name: 'Connections' })).toHaveAttribute(
			'aria-selected',
			'true',
		)
		await expect(page.getByTestId('admin-webhook-connections')).toBeVisible()
		await expect(
			page.getByTestId('admin-connection-alert-group-section'),
		).toBeVisible()
		await expect(page.getByTestId('admin-openformulieren-section')).toBeVisible()
		await expect(page.getByText('Version information')).toHaveCount(0)
	})

	// @e2e admin-settings::the-first-tab-carries-the-version-card
	test('the first tab carries the version card', async ({ page }) => {
		await page.goto(ADMIN_SETTINGS_URL, { waitUntil: 'domcontentloaded' })

		await expect(page.getByRole('tab', { name: 'General' })).toHaveAttribute(
			'aria-selected',
			'true',
		)
		await expect(page.getByText('Version information')).toBeVisible()
		await expect(page.getByTestId('admin-action-auth-section')).toBeVisible()
		await expect(page.getByTestId('admin-retention-section')).toHaveCount(0)
	})
})
