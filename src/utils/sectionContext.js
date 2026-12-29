/**
 * The value inside a section's injected context, which is a ref in a section and a plain object in a test.
 *
 * @param {object|null} ctx The injected `cnSectionContext`.
 *
 * @return {object} the `{ objectId, object }` value, or an empty object
 *
 * @spec openspec/specs/provider-app-registration/spec.md#requirement-a-provider-app-is-registered-from-configuration-req-par-001
 */
export function sectionContextValue(ctx) {
	const value = ctx && ctx.value !== undefined ? ctx.value : ctx
	return value || {}
}
