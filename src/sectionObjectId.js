// SPDX-License-Identifier: EUPL-1.2
// Copyright (C) 2026 Conduction B.V.

/**
 * The id of the object a detail-page section sits on.
 *
 * CnDetailPage hands a section its context either as a ref (`{ value }`) or
 * as the plain context; the id is the context's `objectId`, else the loaded
 * object's `@self.id`, `uuid` or `id`.
 *
 * @param {object|undefined} sectionContext The injected `cnSectionContext`.
 * @return {string} The id, or '' while the object is not loaded.
 * @spec openspec/changes/archive/2026-11-26-access-consumer-credentials/specs/consumer-management/spec.md#requirement-a-new-key-is-shown-exactly-once-req-cred-002
 * @spec openspec/changes/archive/2026-11-26-connectors-lti-platform-launch/specs/lti-platform/spec.md#requirement-an-administrator-can-give-a-tool-the-platform-details-it-needs-req-ltil-004
 */
export function sectionObjectId(sectionContext) {
	const value =
		sectionContext && sectionContext.value !== undefined
			? sectionContext.value
			: sectionContext
	const object = (value && value.object) || {}
	return String(
		(value && value.objectId)
			|| object['@self']?.id
			|| object.uuid
			|| object.id
			|| '',
	)
}
