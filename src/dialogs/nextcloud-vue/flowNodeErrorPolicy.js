// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2026 Conduction B.V.
//
// What a flow step does when it fails, as OpenRegister's flow engine reads it:
// `onError` on the step itself, beside `type` and `config`, never inside
// `config`. The engine on OpenRegister stable2.1 knows three policies and
// falls back to `stop` when the key is absent.
//
// @spec openspec/specs/flow-orchestration/spec.md#requirement-per-step-onerror-policy-governs-failure-handling-req-006

/** The policy the engine applies when a step carries none. */
export const DEFAULT_ERROR_POLICY = 'stop'

/** Every policy the engine knows, in the order the dialog offers them. */
export const ERROR_POLICIES = ['stop', 'continue', 'dead_letter']

/**
 * The policy a node carries, or null when it carries none.
 *
 * A value the engine does not know is returned as it is, so the dialog can
 * show it and a save that did not touch it leaves it alone.
 *
 * @param {object} node The flow node.
 * @return {string|null} The stored policy.
 */
export function storedErrorPolicy(node) {
	const value = node?.onError
	if (typeof value !== 'string' || value.trim() === '') {
		return null
	}

	return value.trim()
}

/**
 * The nodes with one node's policy set on the node itself.
 *
 * `stop` removes the key instead of writing it: the engine treats an absent
 * policy as `stop`, so a step left at the default keeps the document it had.
 * The node's `config` is never touched.
 *
 * @param {Array<object>} nodes  The flow's nodes.
 * @param {string}        id     The node to change.
 * @param {string}        policy The policy to set.
 * @return {Array<object>} A new nodes array.
 */
export function withErrorPolicy(nodes, id, policy) {
	return (nodes || []).map((node) => {
		if (node.id !== id) {
			return node
		}

		const rest = { ...node }
		delete rest.onError
		if (policy === DEFAULT_ERROR_POLICY || !policy) {
			return rest
		}

		return { ...rest, onError: policy }
	})
}
