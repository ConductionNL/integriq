/**
 * SPDX-FileCopyrightText: 2026 Conduction / Integriq Contributors
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Deterministic stub for @nextcloud/l10n used by the Vitest unit suite.
 * Returns the English source string with {placeholder} substitution.
 */

function interpolate(text, vars) {
	if (!vars) return text
	return text.replace(/\{(\w+)\}/g, (match, key) =>
		Object.hasOwn(vars, key) ? String(vars[key]) : match,
	)
}

export function translate(app, text, vars) {
	return interpolate(text, vars)
}

export function translatePlural(app, singular, plural, count, vars) {
	// Like the library: `%n` is the count.
	return interpolate(count === 1 ? singular : plural, { count, ...vars }).replace(
		/%n/g,
		String(count),
	)
}

export const t = translate
export const n = translatePlural

/** The reader's language: English, so names like `Intl.DisplayNames` gives are deterministic. */
export function getLanguage() {
	return 'en'
}

/**
 * Left-to-right, as every test locale is (CnDialog reads it for its header).
 *
 * @return {boolean} False.
 */
export function isRTL() {
	return false
}
