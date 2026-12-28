/*!
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Joins a chosen configuration package folder into one import document in the
 * browser, the shape the server's ConfigurationDirectoryCodec::join() returns.
 * A folder is never posted one part per file: PHP drops a request with more
 * parts than max_file_uploads (20 by default) before Nextcloud loads.
 *
 * @spec openspec/changes/integrations-as-flow-configuration/specs/configuration-export-import/spec.md#requirement-a-package-folder-of-any-size-imports-from-the-browser
 */

export const INDEX_FILE = 'integriq-configuration.json'

export const COMPONENTS = [
	'sources',
	'mappings',
	'rules',
	'endpoints',
	'synchronizations',
	'jobs',
	'flows',
]

/**
 * The path of a chosen file inside the chosen folder.
 *
 * @param {File} file A chosen file.
 * @return {string}
 */
function pathOf(file) {
	return file.webkitRelativePath || file.name
}

/**
 * The shallowest index file among the chosen paths, or null.
 *
 * @param {string[]} paths The chosen paths.
 * @return {string|null}
 */
function indexPath(paths) {
	const found = paths
		.filter((path) => path.split('/').pop() === INDEX_FILE)
		.sort((a, b) => a.split('/').length - b.split('/').length)
	return found[0] ?? null
}

/**
 * The package's own files, keyed by their path below the index file's folder.
 *
 * @param {File[]} files The chosen files.
 * @return {Map<string, File>}
 */
export function packageFiles(files) {
	const index = indexPath(files.map(pathOf))
	if (index === null) {
		throw new Error(
			`The folder has no ${INDEX_FILE}, so it is not a configuration package.`,
		)
	}
	const root = index.slice(0, index.length - INDEX_FILE.length)
	const own = new Map()
	files
		.filter((file) => pathOf(file).startsWith(root))
		.forEach((file) => own.set(pathOf(file).slice(root.length), file))
	return own
}

/**
 * A listed path, checked to sit directly in its component's folder.
 *
 * @param {string} component The component the index lists it under.
 * @param {string|number|object|null} path The listed path.
 * @return {string}
 */
export function listedPath(component, path) {
	const text =
		typeof path === 'string' || typeof path === 'number' ? String(path) : ''
	if (
		!new RegExp(`^${component}/[A-Za-z0-9_-][A-Za-z0-9._-]*\\.json$`).test(text)
	) {
		throw new Error(
			`The index lists "${text}" under ${component}, outside ${component}/<name>.json.`,
		)
	}
	return text
}

/**
 * A package file, refused when the index lists a path the folder lacks.
 *
 * @param {Map<string, File>} own The package's files.
 * @param {string} path The file's path in the package.
 * @return {File}
 */
function packageFile(own, path) {
	const file = own.get(path)
	if (file === undefined) {
		throw new Error(`The index lists ${path}, which is not in the directory.`)
	}
	return file
}

/**
 * A file's text parsed as a JSON object.
 *
 * @param {string} path The file's path in the package, for the refusal.
 * @param {string} text The file's text.
 * @return {object}
 */
function jsonObject(path, text) {
	let value
	try {
		value = JSON.parse(text)
	} catch (err) {
		throw new Error(`${path} is not valid JSON.`, { cause: err })
	}
	if (value === null || typeof value !== 'object' || Array.isArray(value)) {
		throw new Error(`${path} is not a JSON object.`)
	}
	return value
}

/**
 * The decoded JSON object of a package file.
 *
 * @param {Map<string, File>} own The package's files.
 * @param {string} path The file's path in the package.
 * @return {Promise<object>}
 */
async function decoded(own, path) {
	return jsonObject(path, await packageFile(own, path).text())
}

/**
 * One component's entities, keyed by slug, as the index lists them.
 *
 * @param {Map<string, File>} own The package's files.
 * @param {{component: string, listed: Array}} entry The component and the paths the index lists for it.
 * @return {Promise<object>}
 */
async function componentEntities(own, { component, listed }) {
	const entities = {}
	for (const path of listed) {
		const checked = listedPath(component, path)
		const entity = await decoded(own, checked)
		const slug = String(entity.slug ?? checked.split('/').pop().slice(0, -5))
		entities[slug] = entity
	}
	return entities
}

/**
 * The components the index names; flows only when it lists them.
 *
 * @param {object} index The decoded index file.
 * @return {string[]}
 */
function indexedComponents(index) {
	return COMPONENTS.filter(
		(component) => component !== 'flows' || index.files?.flows !== undefined,
	)
}

/**
 * A listed value as a list, as PHP's (array) cast reads it.
 *
 * @param {Array|object|string|number|null|undefined} value The value the index holds for a component.
 * @return {Array}
 */
function asList(value) {
	if (value === undefined || value === null) {
		return []
	}
	if (typeof value === 'object') {
		return Object.values(value)
	}
	return [value]
}

/**
 * The import document of a chosen package folder.
 *
 * @param {File[]} files The folder's files.
 * @return {Promise<{components: object}>}
 */
export async function joinFolder(files) {
	const own = packageFiles(files)
	const index = await decoded(own, INDEX_FILE)
	const components = {}
	for (const component of indexedComponents(index)) {
		components[component] = await componentEntities(own, {
			component,
			listed: asList(index.files?.[component]),
		})
	}
	return { components }
}

/**
 * The size in bytes of the request body that posts a joined document.
 *
 * @param {{components: object}} document The joined import document.
 * @return {number}
 * @spec openspec/changes/integrations-as-flow-configuration/specs/configuration-export-import/spec.md#scenario-a-folder-too-large-to-post-is-refused-in-the-browser
 */
export function postedSize(document) {
	return new TextEncoder().encode(JSON.stringify({ document })).length
}

/**
 * Whether a joined document is too large for the server to accept.
 *
 * @param {{components: object}} document The joined import document.
 * @param {number} limit The server's request size limit in bytes; 0 or less when unknown.
 * @return {{size: number, limit: number}|null} The size and the limit when it is too large, else null.
 * @spec openspec/changes/integrations-as-flow-configuration/specs/configuration-export-import/spec.md#scenario-a-folder-too-large-to-post-is-refused-in-the-browser
 */
export function tooLargeToPost(document, limit) {
	if (!Number.isFinite(limit) || limit <= 0) {
		return null
	}
	const size = postedSize(document)
	return size > limit ? { size, limit } : null
}

/**
 * A byte count in megabytes with one decimal, as the refusal names it.
 *
 * @param {number} bytes The byte count.
 * @return {string}
 */
export function megabytes(bytes) {
	return `${(bytes / (1024 * 1024)).toFixed(1)} MB`
}
