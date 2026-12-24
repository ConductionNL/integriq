// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2026 Conduction B.V.
//
// Run-action descriptors — everything RunActionModal.vue needs to know about a
// specific (entity, mode) pair, so the modal itself contains no knowledge of
// synchronizations or jobs. Adding a third runnable entity means adding a
// descriptor here and nothing else.
//
// A descriptor owns four concerns:
//
//   1. Chrome        — title, optional intro, run-button label.
//   2. Options       — the switches shown before the run fires, incl. their
//                      explanatory note-cards and when they must be disabled.
//   3. Request       — which URL and body to POST, resolved at fire time from
//                      the switch values.
//   4. Result        — how to turn the returned payload into a status banner and
//                      a list of render sections, plus where "View full log"
//                      goes.
//
// Why `request()` may re-route: `synchronization.test` / `synchronization.run`
// and `job.test` / `job.run` are four SEPARATE actionAuth actions
// (SynchronizationsController::test/run and JobsController::test/run each call
// `requireAction()` with their own name). Turning on "Test mode" inside the Run
// modal therefore switches to the /test endpoint rather than POSTing
// `{ test: true }` to /run — otherwise a user granted test-but-not-run gets a
// 403 for an operation they are allowed to perform.
//
// Why sections are data, not components: the sync counter grid and the job stack
// trace are different enough to want separate markup but far too small to want
// separate SFCs. `sections()` returns `{ title, kind, value }` records and the
// modal renders each `kind` generically.

import { translate as t } from '@nextcloud/l10n'
// Same table the "View logs" row action resolves against — see logTargets.js.
import { logsLocation } from '../../handlers/logTargets.js'
// Shared with handlers/actionHandlers.js — the two copies of this had already
// drifted apart. See handlers/rowId.js.
import { rowId } from '../../handlers/rowId.js'

/**
 * Count the real entries of a uuid list.
 *
 * `SynchronizationService` pushes `$contractUuid` / `$logUuid` unconditionally
 * and both stay null when the contract or log carries no uuid. Since
 * `SynchronizationLogService::normaliseResultReferences()` those blanks are
 * compacted out of both the persisted row and the response, so a current
 * payload holds no gaps. The filter stays because this modal also renders
 * run-logs written before that change, which are still sparse on disk.
 *
 * @param {Array|undefined} list The uuid list from `result.contracts` / `result.logs`.
 * @return {number} How many real uuids it holds.
 */
function countUuids(list) {
	if (Array.isArray(list) === false) {
		return 0
	}

	return list.filter(
		(entry) => entry !== null && entry !== undefined && entry !== '',
	).length
}

/**
 * Format a millisecond duration for display.
 *
 * @param {number|null|undefined} ms The duration.
 * @return {string} Formatted duration, or an em dash when unknown.
 */
function formatMs(ms) {
	if (ms === null || ms === undefined || ms === '') {
		return '—'
	}

	return `${Math.round(Number(ms))} ${t('integriq', 'ms')}`
}

/**
 * Render a boolean as a localised Yes/No.
 *
 * @param {boolean} value The flag.
 * @return {string} Localised label.
 */
function yesNo(value) {
	if (value === true) {
		return t('integriq', 'Yes')
	}

	return t('integriq', 'No')
}

/**
 * The six object counters a synchronization run reports, in the order the
 * engine itself initialises them (SynchronizationService::synchronize()).
 *
 * Labels are literal `t()` calls rather than a mapped list so the l10n
 * extractor can see them — same constraint as the row-action handlers.
 *
 * @param {object} objects The `result.objects` sub-object.
 * @return {Array<{label: string, value: number}>} Counter cells.
 */
function objectCounters(objects) {
	const counts = objects || {}

	return [
		{ label: t('integriq', 'Found'), value: counts.found ?? 0 },
		{ label: t('integriq', 'Skipped'), value: counts.skipped ?? 0 },
		{ label: t('integriq', 'Created'), value: counts.created ?? 0 },
		{ label: t('integriq', 'Updated'), value: counts.updated ?? 0 },
		{ label: t('integriq', 'Deleted'), value: counts.deleted ?? 0 },
		{ label: t('integriq', 'Invalid'), value: counts.invalid ?? 0 },
	]
}

/**
 * The `force` switch, shared by both synchronization descriptors.
 *
 * @return {object} An options entry.
 */
function forceOption() {
	return {
		key: 'force',
		label: t('integriq', 'Force'),
		note: t(
			'integriq',
			'Update the contract even when the engine detects no change. Useful after editing a mapping, when the source data itself is unchanged.',
		),
		noteType: 'info',
	}
}

/**
 * Status derivation for a synchronization run log, shared by both modes.
 *
 * The engine sets `message` to 'Success' on a clean finish and to
 * 'pending_approval' when a HITL gate short-circuited the run before any writes
 * (synchronization-engine REQ-015) — that is neither a success nor a failure and
 * must not be reported as either.
 *
 * @param {object|null} payload The returned run log.
 * @return {{type: string, text: string}} Banner type and text.
 */
function synchronizationStatus(payload) {
	if (payload === null || payload === undefined) {
		return {
			type: 'warning',
			text: t('integriq', 'The run returned no result.'),
		}
	}

	const message = payload.message || ''

	if (message === 'pending_approval') {
		return {
			type: 'warning',
			text: t(
				'integriq',
				'The run is waiting for approval and made no changes. Approve the request to let it continue.',
			),
		}
	}

	if (message === 'Success') {
		return {
			type: 'success',
			text: t('integriq', 'The synchronization completed successfully.'),
		}
	}

	return {
		type: 'error',
		text: message || t('integriq', 'The synchronization did not complete.'),
	}
}

/**
 * Explain a tripped deletion guard in the user's terms.
 *
 * `result.objects.deletionGuard` is `{ guarded, reason, ratio, threshold,
 * candidateCount, totalContracts }` — null when the cleanup pass never ran (a
 * dry run skips it entirely), `guarded: false` when it ran unimpeded.
 *
 * @param {object|null} guard The deletionGuard sub-object.
 * @return {{text: string, rows: Array<object>}|null} Explanation, or null when nothing was guarded.
 */
function deletionGuardNote(guard) {
	if (!guard || guard.guarded !== true) {
		return null
	}

	if (guard.reason === 'incremental_mode') {
		return {
			text: t(
				'integriq',
				'No objects were deleted: deletion detection is switched off entirely while this synchronization is in incremental mode. Force deletion cannot override that — set the sync mode to full first.',
			),
			rows: [],
		}
	}

	if (guard.reason === 'fetch_incomplete') {
		return {
			text: t(
				'integriq',
				'No objects were deleted: the fetch from the source did not complete, so the engine could not tell a genuinely removed record from one it simply never saw.',
			),
			rows: [],
		}
	}

	if (guard.reason === 'ratio_threshold_exceeded') {
		const rows = []
		if (guard.candidateCount !== null && guard.candidateCount !== undefined) {
			rows.push({
				label: t('integriq', 'Would have deleted'),
				value: `${guard.candidateCount} / ${guard.totalContracts ?? '?'}`,
			})
		}
		if (guard.ratio !== null && guard.ratio !== undefined) {
			rows.push({
				label: t('integriq', 'Share of existing objects'),
				value: `${Math.round(Number(guard.ratio) * 1000) / 10}%`,
			})
		}
		if (guard.threshold !== null && guard.threshold !== undefined) {
			rows.push({
				label: t('integriq', 'Guard threshold'),
				value: `${Math.round(Number(guard.threshold) * 1000) / 10}%`,
			})
		}

		return {
			text: t(
				'integriq',
				'No objects were deleted: the run would have removed an unusually large share of the existing objects, so the deletion-ratio guard stopped it. Check the numbers below — if the deletions are correct, run again with force deletion.',
			),
			rows,
		}
	}

	return {
		text: t(
			'integriq',
			'No objects were deleted: a guard stopped the cleanup pass.',
		),
		rows: [],
	}
}

/**
 * Section list for a synchronization run log, shared by both modes.
 *
 * @param {object|null} payload The returned run log.
 * @return {Array<object>} Render sections.
 */
function synchronizationSections(payload) {
	if (payload === null || payload === undefined) {
		return []
	}

	const result = payload.result || {}
	const guard = deletionGuardNote(result.objects?.deletionGuard)
	const sections = []

	// Ahead of the counters: `deleted: 0` next to a large `found` looks like a
	// clean no-op, and the reason it is not one is the whole point.
	if (guard !== null) {
		sections.push({
			id: 'deletionGuard',
			title: t('integriq', 'Deletion guarded'),
			kind: 'note',
			noteType: 'warning',
			value: guard.text,
			rows: guard.rows,
		})
	}

	return sections.concat([
		{
			id: 'objects',
			title: t('integriq', 'Objects'),
			kind: 'counters',
			value: objectCounters(result.objects),
		},
		{
			id: 'run',
			title: t('integriq', 'Run'),
			kind: 'meta',
			value: [
				{
					label: t('integriq', 'Execution time'),
					value: formatMs(payload.executionTime),
				},
				{
					label: t('integriq', 'Direction'),
					value: result.type || '—',
				},
				{
					label: t('integriq', 'Test mode'),
					value: yesNo(payload.test === true),
				},
				{
					label: t('integriq', 'Forced'),
					value: yesNo(payload.force === true),
				},
				{
					label: t('integriq', 'Contracts'),
					value: String(countUuids(result.contracts)),
				},
				{
					label: t('integriq', 'Contract logs'),
					value: String(countUuids(result.logs)),
				},
			],
		},
	])
}

/**
 * Where "View full log" goes for a synchronization.
 *
 * Built from the same `VIEW_LOGS_TARGETS` entry the "View logs" row action
 * resolves, so the modal link and the row action cannot drift onto different
 * pages. Test runs are persisted too — `synchronize()` finalises the log via
 * `SynchronizationLogService::update()` before returning regardless of `isTest`
 * — so this link is valid for a dry run as well.
 *
 * @param {object} item The synchronization row.
 * @return {object|null} A router location, or null without an id.
 */
function synchronizationLogsLink(item) {
	return logsLocation('view-synchronization-logs', rowId(item))
}

/**
 * Status derivation for a job log, shared by both modes.
 *
 * A literal `null` body is the documented "not due and not forced" outcome
 * (job-scheduling REQ-002: *"the response body is literal null"*). The old toast
 * reported that as a successful trigger; it is the one case this modal most
 * needs to get right.
 *
 * @param {object|null} payload The returned job log.
 * @return {{type: string, text: string}} Banner type and text.
 */
function jobStatus(payload) {
	if (payload === null || payload === undefined) {
		return {
			type: 'warning',
			text: t(
				'integriq',
				'Nothing was executed: the job is not due to run yet and force run was off.',
			),
		}
	}

	const level = String(payload.level || '').toUpperCase()

	if (level === 'ERROR') {
		return {
			type: 'error',
			text: payload.message || t('integriq', 'The job failed.'),
		}
	}

	if (level === 'WARNING') {
		return {
			type: 'warning',
			text:
				payload.message || t('integriq', 'The job finished with a warning.'),
		}
	}

	return {
		type: 'success',
		text: payload.message || t('integriq', 'The job ran successfully.'),
	}
}

/**
 * Section list for a job log, shared by both modes.
 *
 * `stackTrace` is stored as a `frame_0…frame_n` keyed object rather than a list
 * — JobService::saveJobLog() re-keys it that way so it passes the job_log
 * schema's 'object or null' type — so it is flattened back into an ordered list
 * for display.
 *
 * @param {object|null} payload The returned job log.
 * @return {Array<object>} Render sections.
 */
function jobSections(payload) {
	if (payload === null || payload === undefined) {
		return []
	}

	const sections = [
		{
			id: 'run',
			title: t('integriq', 'Run'),
			kind: 'meta',
			value: [
				{ label: t('integriq', 'Level'), value: payload.level || '—' },
				{
					label: t('integriq', 'Execution time'),
					value: formatMs(payload.executionTime),
				},
				{
					label: t('integriq', 'Job class'),
					value: payload.jobClass || '—',
				},
				{
					label: t('integriq', 'Last run'),
					value: payload.lastRun || '—',
				},
				{
					label: t('integriq', 'Next run'),
					value: payload.nextRun || '—',
				},
			],
		},
	]

	const frames = Object.values(payload.stackTrace || {})
	if (frames.length > 0) {
		sections.push({
			id: 'stackTrace',
			title: t('integriq', 'Stack trace'),
			kind: 'list',
			value: frames.map((frame) => String(frame)),
		})
	}

	return sections
}

/**
 * Where "View full log" goes for a job.
 *
 * @param {object} item The job row.
 * @return {object|null} A router location, or null without an id.
 */
function jobLogsLink(item) {
	return logsLocation('view-job-logs', rowId(item))
}

/**
 * Status derivation for an OpenRegister flow-engine run (`FlowRun`).
 *
 * The Flows table lists OpenRegister's own flows, so a run is OpenRegister's
 * `FlowRun`, with its own status vocabulary. `completed` is the only success.
 * `queued` and `running` are in-flight states (the engine runs a flow
 * asynchronously unless the flow says otherwise), not failures. `suspended`
 * and `awaiting_consent` wait on a person and have not failed either.
 * Everything else (`failed`, `stopped`, `dead_letter`, or an unknown status)
 * reports as an error, with the engine's own `error` text when the run
 * carries one.
 *
 * @param {object|null} payload The returned FlowRun.
 * @return {{type: string, text: string}} Banner type and text.
 */
function flowStatus(payload) {
	if (payload === null || payload === undefined) {
		return {
			type: 'warning',
			text: t('integriq', 'The run returned no result.'),
		}
	}

	const known = flowKnownStatus(String(payload.status || ''))
	if (known !== null) {
		return known
	}

	const error = typeof payload.error === 'string' ? payload.error : ''

	return {
		type: 'error',
		text: error || t('integriq', 'The flow did not complete.'),
	}
}

/**
 * The banner for a FlowRun status that is not a failure: `completed`, an
 * in-flight status (`queued`, `running`) or one that waits on a person
 * (`suspended`, `awaiting_consent`).
 *
 * @param {string} status The FlowRun status.
 * @return {{type: string, text: string}|null} Banner type and text, or null for a failure or an unknown status.
 */
function flowKnownStatus(status) {
	const inFlight = () => ({
		type: 'info',
		text: t('integriq', 'The flow is running. Check back for its result.'),
	})
	const waiting = () => ({
		type: 'warning',
		text: t(
			'integriq',
			'The flow is waiting on an approval step and has not finished yet.',
		),
	})
	const banners = {
		completed: () => ({
			type: 'success',
			text: t('integriq', 'The flow completed successfully.'),
		}),
		queued: inFlight,
		running: inFlight,
		suspended: waiting,
		awaiting_consent: waiting,
	}

	return Object.hasOwn(banners, status) ? banners[status]() : null
}

/**
 * Section list for an OpenRegister flow-engine run.
 *
 * Field names are those of OpenRegister's `FlowRun::jsonSerialize()`:
 * `triggeredBy`, `created` and `updated` (not the retired integriq flow_run's
 * `triggerSource`, `startedAt` and `finishedAt`). Per-step detail lives on the
 * flow's canvas, which "View full log" opens on this run.
 *
 * @param {object|null} payload The returned FlowRun.
 * @return {Array<object>} Render sections.
 */
function flowSections(payload) {
	if (payload === null || payload === undefined) {
		return []
	}

	return [
		{
			id: 'run',
			title: t('integriq', 'Run'),
			kind: 'meta',
			value: [
				{
					label: t('integriq', 'Status'),
					value: payload.status || t('integriq', 'Unknown'),
				},
				{
					label: t('integriq', 'Triggered by'),
					value: payload.triggeredBy || t('integriq', 'Unknown'),
				},
				{
					label: t('integriq', 'Started'),
					value: payload.created || t('integriq', 'Unknown'),
				},
				{
					label: t('integriq', 'Updated'),
					value: payload.updated || t('integriq', 'Unknown'),
				},
			],
		},
	]
}

/**
 * Where "View full log" goes for a flow: the flow's own page, opened on the
 * run just started when the answer names it.
 *
 * Not a logs page. OpenRegister keeps a flow's runs, and the flow page
 * (`FlowDetail`, nextcloud-vue's flow editor) shows a run on its canvas from
 * `?run=<uuid>`. The FlowRuns logs page lists integriq's retired flow_run
 * history, which an engine run never writes to, so a flow filter there would
 * always come up empty.
 *
 * @param {object}      item    The flow row.
 * @param {object|null} payload The returned FlowRun, when there is one.
 * @return {object|null} A router location, or null without an id.
 */
function flowLogsLink(item, payload = null) {
	const id = rowId(item)
	if (id === null) {
		return null
	}

	const location = { name: 'FlowDetail', params: { id: String(id) } }
	if (payload?.uuid) {
		location.query = { run: String(payload.uuid) }
	}

	return location
}

/**
 * Recover a FlowRun from a failed request.
 *
 * A flow run that ends `failed`, `stopped` or `dead_letter` can answer HTTP 500
 * while the body is still the full run, not an `{ error, message }` shape.
 * Without this the modal would collapse a real result into a bare error string
 * instead of showing its status and sections. A body without a `status` (a
 * refusal such as `{ error }`) is left to the modal's own error text.
 *
 * @param {object} err The Axios error.
 * @return {object|null} The run, or null when the body is not one.
 */
function flowPayloadFromError(err) {
	const data = err?.response?.data

	if (data && typeof data === 'object' && typeof data.status === 'string') {
		return data
	}

	return null
}

/**
 * Build the descriptor table, keyed `<target>/<mode>`.
 *
 * Built on demand rather than held as a module constant so every `t()` call runs
 * after the l10n bundle has loaded — a module-level table would freeze whatever
 * translations existed at import time, which for a module reachable from the app
 * shell is "none".
 *
 * @return {{[key: string]: object}} The descriptor table.
 */
function buildDescriptors() {
	return {
		'synchronization/run': {
			title: t('integriq', 'Run synchronization'),
			runLabel: t('integriq', 'Run'),
			options: [
				{
					key: 'test',
					label: t('integriq', 'Test mode'),
					note: t(
						'integriq',
						'Run every step of the synchronization without saving anything: no contract is written and the target system is left untouched. Use it to verify a mapping or condition before a real run.',
					),
					noteType: 'info',
				},
				forceOption(),
				{
					key: 'forceDeletion',
					label: t('integriq', 'Force deletion'),
					note: t(
						'integriq',
						'Override the deletion-ratio guard, which aborts a cleanup pass that would delete an unusually large share of the existing objects. Only use this when you already know the deletions are correct.',
					),
					noteType: 'warning',
					// REQ-018 hard-blocks deletion while syncMode is 'incremental', and
					// forceDeletion explicitly cannot override that check — it only
					// overrides the ratio guard. Absent syncMode means 'full' (the
					// engine's own default), so only an explicit 'incremental' disables.
					disabledWhen: (item) => item?.syncMode === 'incremental',
					disabledNote: t(
						'integriq',
						'Not available while this synchronization is in incremental mode: deletion detection is switched off entirely and force deletion cannot override that. Set the sync mode to full first.',
					),
					// Run-only: the controller documents forceDeletion as not applicable
					// to test runs, which make no deletions to guard in the first place.
					hiddenWhen: (values) => values?.test === true,
				},
			],
			request: (item, values) => {
				const id = rowId(item)

				// Re-route rather than pass `test: true` — see the module docblock.
				if (values.test === true) {
					return {
						url: `/apps/integriq/api/synchronizations/${id}/test`,
						body: { force: values.force === true },
					}
				}

				return {
					url: `/apps/integriq/api/synchronizations/${id}/run`,
					body: {
						test: false,
						force: values.force === true,
						forceDeletion: values.forceDeletion === true,
					},
				}
			},
			status: synchronizationStatus,
			sections: synchronizationSections,
			logsLink: synchronizationLogsLink,
			// The one case where the run tells us exactly which switch would
			// have changed the outcome, so the modal can offer it directly
			// rather than making the user work out that `forceDeletion` is
			// what the guard message is referring to.
			retry: (payload) => {
				const guard = payload?.result?.objects?.deletionGuard || null
				if (
					guard?.guarded !== true
					|| guard.reason !== 'ratio_threshold_exceeded'
				) {
					return null
				}

				return {
					label: t('integriq', 'Run again with force deletion'),
					values: { forceDeletion: true },
				}
			},
		},

		'synchronization/test': {
			title: t('integriq', 'Test synchronization (dry run)'),
			runLabel: t('integriq', 'Run test'),
			intro: t(
				'integriq',
				'A dry run executes all the synchronization logic but saves nothing: no contract is written and the target system is not touched.',
			),
			options: [forceOption()],
			request: (item, values) => ({
				url: `/apps/integriq/api/synchronizations/${rowId(item)}/test`,
				body: { force: values.force === true },
			}),
			status: synchronizationStatus,
			sections: synchronizationSections,
			logsLink: synchronizationLogsLink,
		},

		'job/run': {
			title: t('integriq', 'Run job'),
			runLabel: t('integriq', 'Run'),
			options: [
				{
					key: 'forceRun',
					label: t('integriq', 'Force run'),
					note: t(
						'integriq',
						'Ignore both the schedule and the enabled flag, and execute the job right now. Without it, a job that is disabled or not yet due does nothing at all.',
					),
					noteType: 'info',
				},
			],
			request: (item, values) => ({
				url: `/apps/integriq/api/jobs/run/${rowId(item)}`,
				body: { forceRun: values.forceRun === true },
			}),
			status: jobStatus,
			sections: jobSections,
			logsLink: jobLogsLink,
		},

		// Deliberately NOT called a dry run. JobsController::test() calls the same
		// executeJob() that run() does with forceRun hardcoded to true
		// (job-scheduling REQ-002: *"MUST ALWAYS pass forceRun: true"*) — the job
		// executes for real. There is no dry-run mode for jobs anywhere in the
		// engine, so neither this modal nor the row-action label may claim one.
		'job/test': {
			title: t('integriq', 'Force run job'),
			runLabel: t('integriq', 'Force run'),
			intro: t(
				'integriq',
				'This executes the job for real — it is not a dry run. The only difference from a normal run is that the schedule and the enabled flag are ignored.',
			),
			options: [
				{
					key: 'forceRun',
					label: t('integriq', 'Force run'),
					note: t(
						'integriq',
						'Always on for this action: the endpoint ignores the schedule and the enabled flag by definition.',
					),
					noteType: 'info',
					locked: true,
				},
			],
			request: (item) => ({
				url: `/apps/integriq/api/jobs/test/${rowId(item)}`,
				body: {},
			}),
			status: jobStatus,
			sections: jobSections,
			logsLink: jobLogsLink,
		},

		// The Flows table's rows are OpenRegister flow-engine flows (the
		// `flows` named source reads them through nextcloud-vue's
		// useFlowStore), so the run goes to OpenRegister's own run endpoint,
		// the one the flow page's Run button posts to. No options: a manual
		// flow run has nothing to gate behind a switch.
		'flow/run': {
			title: t('integriq', 'Run flow'),
			runLabel: t('integriq', 'Run'),
			options: [],
			request: (item) => ({
				url: `/apps/openregister/api/flows/${encodeURIComponent(rowId(item))}/run`,
				body: {},
			}),
			status: flowStatus,
			sections: flowSections,
			logsLink: flowLogsLink,
			payloadFromError: flowPayloadFromError,
		},
	}
}

/**
 * Look up the descriptor for a run-action bus payload.
 *
 * @param {string} target The entity, `synchronization`, `job`, or `flow`.
 * @param {string} mode   The action, `run` or `test` (`flow` supports only `run`).
 * @return {object|null} The descriptor, or null when the pair is unknown.
 */
export function getRunDescriptor(target, mode) {
	return buildDescriptors()[`${target}/${mode}`] || null
}

/**
 * Seed the switch values for a descriptor: every key false, except the locked
 * ones which are on by definition.
 *
 * @param {object|null} descriptor The descriptor to seed for.
 * @return {{[key: string]: boolean}} Initial switch values.
 */
export function initialOptionValues(descriptor) {
	const values = {}

	for (const option of descriptor?.options || []) {
		values[option.key] = option.locked === true
	}

	return values
}

/**
 * The options a descriptor should currently render, after applying each option's
 * `hiddenWhen` against the live switch values.
 *
 * @param {object|null} descriptor The descriptor.
 * @param {object}      values     The current switch values.
 * @return {Array<object>} The visible options.
 */
export function visibleOptions(descriptor, values) {
	return (descriptor?.options || []).filter((option) => {
		if (typeof option.hiddenWhen !== 'function') {
			return true
		}

		return option.hiddenWhen(values) === false
	})
}

export { countUuids, formatMs, rowId }
