/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Notificaties abonnementen page and its creation modal
 * (openspec/specs/notificaties-api-connector/spec.md).
 *
 * Nothing is seeded: an abonnement is registered against a remote ZGW
 * Notificaties API, so the page is asserted in its empty state, which is what a
 * fresh instance shows.
 */

import { expect, test } from '@playwright/test'
import { resolveAppRoot } from './support/appRoot.ts'

test.describe('Notificaties abonnementen page', () => {
	// @e2e notificaties-api-connector::abonnementen-list-page-mounts-and-shows-content
	test('the Abonnementen index shows its heading, the add action and the empty state', async ({
		page,
	}) => {
		const root = await resolveAppRoot(page)
		await page.goto(`${root}/notificaties/abonnementen`, {
			waitUntil: 'domcontentloaded',
		})
		const main = page.getByRole('main')
		await expect(
			main.getByRole('heading', { name: 'Abonnementen', exact: true }),
		).toBeVisible({ timeout: 30_000 })
		await expect(main.getByRole('button', { name: 'Add Item' })).toBeVisible()
		await expect(
			main.getByText(/Manage this app's subscriber registrations/),
		).toBeVisible()
		await expect(
			main.getByRole('note', { name: 'No abonnementen yet' }),
		).toBeVisible({ timeout: 30_000 })
	})

	// @e2e notificaties-api-connector::add-abonnement-button-opens-the-creation-modal-with-a-labeled-kanalen-select
	test('Add Item opens the abonnement form, and the kanalen select carries a label', async ({
		page,
	}) => {
		const root = await resolveAppRoot(page)
		await page.goto(`${root}/notificaties/abonnementen`, {
			waitUntil: 'domcontentloaded',
		})
		const main = page.getByRole('main')
		await expect(
			main.getByRole('heading', { name: 'Abonnementen', exact: true }),
		).toBeVisible({ timeout: 30_000 })
		await expect(page.getByRole('dialog')).toHaveCount(0)
		await main.getByRole('button', { name: 'Add Item' }).click()
		const dialog = page.getByRole('dialog', { name: 'Add abonnement' })
		await expect(dialog).toBeVisible({ timeout: 15_000 })
		await expect(dialog.getByRole('textbox', { name: /^Name/ })).toBeVisible()
		await expect(dialog.getByRole('combobox', { name: 'Source' })).toBeVisible()
		await expect(dialog.getByRole('combobox', { name: 'Kanalen' })).toBeVisible()
		// NcSelect's own inputLabel renders a <label> for the input next to the
		// form's visible one; with an empty inputLabel only the visible one is left.
		const labels = dialog.locator('label[for="notificaties-abonnement-kanalen"]')
		await expect(labels).toHaveCount(2)
		await expect(labels.filter({ hasText: /^\s*Kanalen\s*$/ })).toHaveCount(1)
		await expect(dialog.getByRole('button', { name: 'Save' })).toBeVisible()
		await dialog.getByRole('button', { name: 'Cancel' }).click()
		await expect(dialog).toBeHidden()
	})
})
