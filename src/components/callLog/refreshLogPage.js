// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2026 Conduction B.V.
//
// Find the CnLogsPage a slot component is rendered in and re-fetch it, so a
// replay shows up in the list without a reload. CnLogsPage exposes
// `refresh()` for exactly this; the row-actions slot sits a few components
// below it (inside the data table), so the parent chain is walked.
//
// @spec openspec/specs/outbound-call-log/spec.md#requirement-a-failed-call-is-replayed-from-the-screen-singly-and-in-bulk-req-ocd-002

/**
 * The component above a node: the internal parent instance's own proxy when
 * the node is a mounted Vue 3 component, else its `$parent`.
 *
 * `$parent` alone is not safe to walk. A nextcloud-vue `lazyComponent`
 * wrapper exposes a proxy that forwards every key to the component it
 * loaded, `$parent` included, so the loaded component's `$parent` (the
 * wrapper) answers with the loaded component again and the walk never ends.
 * The internal instance (`$`) has a real `parent` and no exposed proxy.
 *
 * @param {object} node a component public instance
 * @return {object|null} the parent, or null at the root
 * @spec openspec/specs/mail-intake/spec.md#requirement-eml-and-msg-files-import-into-the-same-message-shape-req-mail-002
 */
function parentOf(node) {
	const instance = node?.$
	if (instance && typeof instance === 'object' && 'parent' in instance) {
		return instance.parent?.proxy ?? null
	}
	return node?.$parent ?? null
}

/**
 * Refresh the nearest log page above a component, if there is one.
 *
 * Every node is visited at most once, so a parent chain that loops ends
 * the walk instead of freezing the page.
 *
 * @param {object} vm the component instance
 * @return {boolean} true when a page was refreshed
 * @spec openspec/specs/mail-intake/spec.md#requirement-eml-and-msg-files-import-into-the-same-message-shape-req-mail-002
 */
export function refreshLogPage(vm) {
	const seen = new Set()
	let node = vm ? parentOf(vm) : null
	while (node && !seen.has(node)) {
		seen.add(node)
		if (
			node.$options?.name === 'CnLogsPage'
			&& typeof node.refresh === 'function'
		) {
			node.refresh()
			return true
		}
		node = parentOf(node)
	}
	return false
}
