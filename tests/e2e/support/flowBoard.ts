/*!
 * SPDX-License-Identifier: EUPL-1.2
 * Copyright (C) 2026 Conduction B.V.
 *
 * Controls of integriq's flow page, which renders the shared flow page in the
 * board look with `layout: "full"` (manifest page FlowDetail, board
 * Integriq/IqFlow). Save and Run sit in the page header, the flow's runs and
 * its settings open in the side panel through More > Show runs, and a step is
 * added with the "+" on a line of the canvas.
 */

import type { Locator, Page } from '@playwright/test'

import { expect } from '@playwright/test'

/**
 * The header's Save button.
 *
 * @param page The page.
 * @return The button.
 */
export function flowSaveButton(page: Page): Locator {
	return page.getByTestId('flow-board-save')
}

/**
 * The header's Run button; shown for a flow with a manual start.
 *
 * @param page The page.
 * @return The button.
 */
export function flowRunButton(page: Page): Locator {
	return page.getByTestId('flow-board-run')
}

/**
 * The flow's name as the page heading shows it.
 *
 * @param page The page.
 * @return The heading.
 */
export function flowTitle(page: Page): Locator {
	return page.getByTestId('flow-board-title')
}

/**
 * Open the flow's runs in the side panel: More, then Show runs.
 *
 * @param page The page.
 * @return The side panel holding the runs.
 */
export async function openFlowRuns(page: Page): Promise<Locator> {
	await page
		.locator('.cn-flow-board__header')
		.getByRole('button', { name: 'More', exact: true })
		.click()
	await page.getByRole('menuitem', { name: 'Show runs' }).click()
	const panel = page.getByTestId('flow-board-inspector')
	await expect(panel.locator('.cn-flow-sidebar')).toBeVisible({
		timeout: 20_000,
	})
	return panel
}

/**
 * Open the flow's settings dialog from the runs panel's Flow actions menu.
 *
 * @param page The page.
 * @return The Flow settings dialog.
 */
export async function openFlowSettings(page: Page): Promise<Locator> {
	const panel = await openFlowRuns(page)
	await panel.getByRole('button', { name: 'Flow actions' }).click()
	await page.getByRole('menuitem', { name: 'Edit flow' }).click()
	const dialog = page.getByRole('dialog', { name: 'Flow settings' })
	await expect(dialog).toBeVisible({ timeout: 15_000 })
	return dialog
}

/**
 * Add a step from the picker through the "+" on the canvas's first line.
 *
 * @param page The page.
 * @param label The picker entry to choose.
 * @return Nothing.
 */
export async function addStepOnFirstLine(
	page: Page,
	label: string,
): Promise<void> {
	await page.getByTestId('flow-edge-plus').first().click()
	const picker = page.getByRole('dialog', { name: 'Add a step' })
	await expect(picker).toBeVisible({ timeout: 15_000 })
	await picker
		.getByTestId('flow-step-picker-item')
		.filter({ hasText: label })
		.first()
		.click()
}
