/**
 * SPDX-FileCopyrightText: 2026 Conduction / Integriq Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The job "Force run" modal (the `job/test` run descriptor) must not present
 * the operation as a test or a dry run: JobsController::test() runs the job
 * for real with forceRun on, and the engine has no dry-run mode for jobs.
 *
 * @nextcloud/l10n is aliased to a deterministic stub in vitest.config.js.
 */

import { describe, expect, it } from 'vitest'
import { getRunDescriptor } from '../../src/modals/v2/runTargets.js'

/**
 * Every user-visible text of a descriptor: chrome plus option labels and notes.
 *
 * @param {object} descriptor A run descriptor.
 * @return {string[]} The texts.
 */
function visibleTexts(descriptor) {
	return [
		descriptor.title,
		descriptor.runLabel,
		descriptor.intro,
		...descriptor.options.flatMap((option) => [option.label, option.note]),
	].filter((text) => typeof text === 'string')
}

describe('job force-run modal', () => {
	// @spec openspec/specs/app-shell-and-logs-ui/spec.md#scenario-the-job-force-run-action-does-not-claim-to-be-a-dry-run
	it('never calls the forced job run a test or a dry run, and says it executes for real', () => {
		const descriptor = getRunDescriptor('job', 'test')

		expect(descriptor.title).toBe('Force run job')
		expect(descriptor.runLabel).toBe('Force run')
		for (const text of visibleTexts(descriptor)) {
			// The one allowed mention is the explicit denial "It is not a dry run."
			const withoutDenial = text.replace('It is not a dry run.', '')
			expect(withoutDenial).not.toMatch(/dry[ -]?run/i)
			expect(withoutDenial).not.toMatch(/\btest(ing)?\b/i)
		}
		expect(descriptor.intro).toContain('executes the job for real')
		expect(descriptor.intro).toContain('It is not a dry run.')
		// It still posts to the endpoint that forces the run server-side.
		expect(descriptor.request({ id: 9 }, {}).url).toBe(
			'/apps/integriq/api/jobs/test/9',
		)
	})
})
