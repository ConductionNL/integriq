#!/usr/bin/env node
// SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
// SPDX-License-Identifier: EUPL-1.2
//
// Writes each configuration package into the import request of its Newman
// collection, so the collection imports the package as it is on disk.
//
// The import request (J.3, G.3) carries the package inline, because Newman
// cannot read a directory. That copy was written by hand once and fell behind
// the package: on 27 Dec 2026 it lacked ten flows, sixteen mappings and the
// `exit: true` that makes jira-issues-poll runnable. This script rebuilds it
// from `configurations/<package>/{flows,mappings,sources,synchronizations}`.
//
// Usage:
//   node scripts/build-package-collections.js          # rewrite the collections
//   node scripts/build-package-collections.js --check  # exit 1 when one is stale
//
// @spec openspec/changes/archive/2026-12-27-integration-configuration-packages/tasks.md

'use strict'

const fs = require('fs')
const path = require('path')

const ROOT = path.resolve(__dirname, '..')
const KINDS = ['flows', 'mappings', 'sources', 'synchronizations']

/** Each package and the collection request that imports it. */
const PACKAGES = [
	{
		dir: 'configurations/atlassian-jira-tempo',
		collection: 'tests/postman/integriq-jira-tempo-flows.postman_collection.json',
		request: 'J.3 ',
	},
	{
		dir: 'configurations/github-issues',
		collection: 'tests/postman/integriq-github-issues-flows.postman_collection.json',
		request: 'G.3 ',
	},
]

/**
 * The package's objects per kind, each keyed by its file name.
 *
 * @param {string} dir The package directory, relative to the repository.
 * @return {object} `{flows: {name: object}, mappings: ..., ...}`.
 */
function componentsOf(dir) {
	const components = {}
	for (const kind of KINDS) {
		const kindDir = path.join(ROOT, dir, kind)
		if (!fs.existsSync(kindDir)) {
			continue
		}
		const objects = {}
		for (const file of fs.readdirSync(kindDir).filter((name) => name.endsWith('.json')).sort()) {
			objects[file.slice(0, -5)] = JSON.parse(fs.readFileSync(path.join(kindDir, file), 'utf8'))
		}
		components[kind] = objects
	}
	return components
}

/**
 * The request in a collection whose name starts with the given prefix.
 *
 * @param {Array<object>} items The collection's items.
 * @param {string} prefix The request name's start, e.g. `J.3 `.
 * @return {object|null} The item.
 */
function findRequest(items, prefix) {
	for (const item of items || []) {
		if (Array.isArray(item.item)) {
			const found = findRequest(item.item, prefix)
			if (found) {
				return found
			}
		} else if (typeof item.name === 'string' && item.name.startsWith(prefix)) {
			return item
		}
	}
	return null
}

/**
 * The collection text with the package written into its import request.
 *
 * @param {{dir: string, collection: string, request: string}} pkg The package.
 * @return {{file: string, before: string, after: string}} The collection file and its text before and after.
 */
function rebuild(pkg) {
	const file = path.join(ROOT, pkg.collection)
	const before = fs.readFileSync(file, 'utf8')
	const collection = JSON.parse(before)
	const item = findRequest(collection.item, pkg.request)
	if (!item || !item.request || !item.request.body) {
		throw new Error(`${pkg.collection}: no request named "${pkg.request.trim()}" with a body`)
	}
	item.request.body.raw = JSON.stringify({
		confirmed: true,
		document: { components: componentsOf(pkg.dir) },
	})
	return { file, before, after: JSON.stringify(collection, null, '\t') + '\n' }
}

function main() {
	const check = process.argv.includes('--check')
	let stale = 0
	for (const pkg of PACKAGES) {
		const { file, before, after } = rebuild(pkg)
		if (before === after) {
			continue
		}
		if (check) {
			console.error(`Stale package copy in ${path.relative(ROOT, file)}: run node scripts/build-package-collections.js`)
			stale++
		} else {
			fs.writeFileSync(file, after)
			console.log(`wrote ${path.relative(ROOT, file)} from ${pkg.dir}`)
		}
	}
	process.exit(stale > 0 ? 1 : 0)
}

if (require.main === module) {
	main()
}

module.exports = { componentsOf, findRequest, rebuild, PACKAGES }
