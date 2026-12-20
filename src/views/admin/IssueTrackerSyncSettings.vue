<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl> -->

<!--
  IssueTrackerSyncSettings: section "Issue sync" on the Connections tab of the
  admin settings (ADR-079: app configuration lives in Nextcloud's settings
  framework), the content of board integriq/IqIssueTrackerSync.

  The configuration of the two-way sync between GitHub issues and dossiq cases
  (which repositories, labels to case types, logins to users, case status to
  issue state, the GitHub App credential, dry run and closed-issue backfill),
  read from and written to GET / PUT /api/issue-tracker/settings, and the
  journal: the last poll run with its counts per repository, the latest
  conflicts with both values and the logins no user maps.

  @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-has-an-admin-screen-drawn-first-req-its-009
-->
<template>
	<div class="issueSync" data-testid="issue-sync-page">
		<div class="issueSync__header">
			<NcButton
				variant="primary"
				data-testid="issue-sync-save"
				:disabled="loading || saving"
				@click="save">
				{{ t('integriq', 'Save') }}
			</NcButton>
		</div>
		<p class="issueSync__intro">
			{{
				t(
					'integriq',
					'Keeps issues in GitHub and cases in Dossiq in step, both ways. When both sides change a field, the latest change wins and the other value goes into the case history.',
				)
			}}
		</p>

		<NcNoteCard v-if="error" type="error" data-testid="issue-sync-error">
			{{ error }}
		</NcNoteCard>
		<NcNoteCard v-if="saved" type="success" data-testid="issue-sync-saved">
			{{ t('integriq', 'The configuration is saved.') }}
		</NcNoteCard>
		<NcNoteCard
			v-if="loaded && form.dryRun"
			type="warning"
			data-testid="issue-sync-dry-run">
			{{
				t(
					'integriq',
					'Dry run is on. Integriq works out every change and logs it, but writes nothing to Dossiq or GitHub.',
				)
			}}
		</NcNoteCard>

		<template v-if="loaded">
			<section class="issueSync__card" data-testid="issue-sync-how">
				<h3>{{ t('integriq', 'How it syncs') }}</h3>
				<NcCheckboxRadioSwitch
					v-model="form.dryRun"
					type="switch"
					data-testid="issue-sync-dry-run-switch">
					{{
						t(
							'integriq',
							'Dry run: work everything out and log it, write nothing',
						)
					}}
				</NcCheckboxRadioSwitch>
				<NcCheckboxRadioSwitch
					v-model="form.backfillClosed"
					type="switch"
					data-testid="issue-sync-backfill-switch">
					{{
						t(
							'integriq',
							"Fetch closed issues too on a repository's first run",
						)
					}}
				</NcCheckboxRadioSwitch>
				<NcTextField
					v-model="form.credentialId"
					:label="t('integriq', 'GitHub App credential')"
					:helperText="
						t(
							'integriq',
							'The credential in the OpenRegister vault that holds the App id, installation id and private key. A personal token is refused.',
						)
					"
					data-testid="issue-sync-credential" />
				<NcTextArea
					v-model="form.repositories"
					:label="t('integriq', 'Repositories, one owner/name per line')"
					resize="vertical"
					data-testid="issue-sync-repositories" />
			</section>

			<section
				v-for="map in maps"
				:key="map.id"
				class="issueSync__card"
				:data-testid="`issue-sync-${map.id}`">
				<h3>{{ map.title }}</h3>
				<p class="issueSync__intro">
					{{ map.help }}
				</p>
				<div
					v-for="(row, index) in form[map.id]"
					:key="index"
					class="issueSync__row">
					<NcTextField v-model="row.key" :label="map.keyLabel" />
					<NcSelect
						v-if="map.id === 'statuses'"
						:modelValue="stateOption(row.value)"
						:options="stateOptions"
						:inputLabel="map.valueLabel"
						:clearable="false"
						@update:modelValue="
							row.value = $event ? $event.id : 'open'
						" />
					<NcTextField
						v-else
						v-model="row.value"
						:label="map.valueLabel" />
					<NcButton
						variant="tertiary"
						:aria-label="t('integriq', 'Remove this line')"
						@click="form[map.id].splice(index, 1)">
						<template #icon>
							<Delete :size="20" />
						</template>
					</NcButton>
				</div>
				<NcButton
					variant="secondary"
					:data-testid="`issue-sync-${map.id}-add`"
					@click="
						form[map.id].push({
							key: '',
							value: map.id === 'statuses' ? 'open' : '',
						})
					">
					{{ map.addLabel }}
				</NcButton>
				<NcTextField
					v-if="map.id === 'labels'"
					v-model="form.defaultCaseType"
					:label="
						t(
							'integriq',
							'Case type for an issue with no label that has a rule',
						)
					"
					:helperText="t('integriq', 'Leave empty to skip such issues.')"
					data-testid="issue-sync-default-case-type" />
			</section>

			<section class="issueSync__card" data-testid="issue-sync-last-run">
				<h3>{{ t('integriq', 'Last run') }}</h3>
				<p class="issueSync__intro">
					{{ lastRunLine }}
				</p>
				<CnDataTable
					:columns="runColumns"
					:rows="runs"
					rowKey="repository"
					:emptyText="t('integriq', 'The sync has not run yet.')" />
			</section>

			<section class="issueSync__card" data-testid="issue-sync-conflicts">
				<h3>{{ t('integriq', 'Latest conflicts') }}</h3>
				<p class="issueSync__intro">
					{{
						t(
							'integriq',
							'Both sides changed the same field. The losing value is kept in the case history.',
						)
					}}
				</p>
				<CnDataTable
					:columns="conflictColumns"
					:rows="conflicts"
					rowKey="key"
					:emptyText="t('integriq', 'No conflicts.')" />
			</section>

			<section class="issueSync__card" data-testid="issue-sync-unmapped">
				<h3>{{ t('integriq', 'Logins without a user') }}</h3>
				<p class="issueSync__intro">
					{{
						t(
							'integriq',
							'Their notes are filed under the webhook account with the login named. Add them under Users to file them under the right person.',
						)
					}}
				</p>
				<ul v-if="unmapped.length > 0" class="issueSync__unmapped">
					<li v-for="login in unmapped" :key="login.login">
						<code>{{ login.login }}</code> · {{ login.at }}
					</li>
				</ul>
				<p v-else>
					{{ t('integriq', 'Every login maps to a user.') }}
				</p>
			</section>
		</template>
	</div>
</template>

<script>
import { CnDataTable } from '@conduction/nextcloud-vue'
import { translate as t } from '@nextcloud/l10n'
import {
	NcButton,
	NcCheckboxRadioSwitch,
	NcNoteCard,
	NcSelect,
	NcTextArea,
	NcTextField,
} from '@nextcloud/vue'
import Delete from 'vue-material-design-icons/Delete.vue'
import { configurationFrom, formFrom, runRows } from './issueSyncForm.js'
import {
	failureText,
	fetchIssueSync,
	mapSections,
	stateOptions,
	storeIssueSync,
} from './issueSyncSections.js'

export default {
	name: 'IssueTrackerSyncSettings',

	components: {
		CnDataTable,
		Delete,
		NcButton,
		NcCheckboxRadioSwitch,
		NcNoteCard,
		NcSelect,
		NcTextArea,
		NcTextField,
	},

	data() {
		return {
			form: formFrom({}),
			journal: { lastRun: null, conflicts: [], unmapped: {} },
			loading: false,
			loaded: false,
			saving: false,
			saved: false,
			error: '',
		}
	},

	computed: {
		/** @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-an-administrator-configures-which-issues-sync-to-which-cases-req-its-001 */
		maps() {
			return mapSections()
		},

		/** @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-case-changes-write-back-to-the-issue-req-its-005 */
		stateOptions() {
			return stateOptions()
		},

		/** @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-has-an-admin-screen-drawn-first-req-its-009 */
		runColumns() {
			return [
				{ key: 'repository', label: t('integriq', 'Repository') },
				{ key: 'result', label: t('integriq', 'Result') },
				{ key: 'fetched', label: t('integriq', 'Fetched') },
				{ key: 'created', label: t('integriq', 'Created') },
				{ key: 'updated', label: t('integriq', 'Updated') },
				{ key: 'skipped', label: t('integriq', 'Skipped') },
				{ key: 'planned', label: t('integriq', 'Planned') },
			]
		},

		/** @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-has-an-admin-screen-drawn-first-req-its-009 */
		runs() {
			return runRows(this.journal.lastRun)
		},

		/** @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-has-an-admin-screen-drawn-first-req-its-009 */
		lastRunLine() {
			const lastRun = this.journal.lastRun
			if (!lastRun) {
				return t(
					'integriq',
					'The sync polls every 15 minutes, next to the webhook.',
				)
			}
			return lastRun.dryRun
				? t('integriq', 'Dry run at {at}', { at: lastRun.at })
				: t('integriq', 'Run at {at}', { at: lastRun.at })
		},

		/** @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-has-an-admin-screen-drawn-first-req-its-009 */
		conflictColumns() {
			return [
				{ key: 'caseId', label: t('integriq', 'Case') },
				{ key: 'field', label: t('integriq', 'Field') },
				{ key: 'caseValue', label: t('integriq', 'In the case') },
				{ key: 'issueValue', label: t('integriq', 'In GitHub') },
				{ key: 'at', label: t('integriq', 'When') },
			]
		},

		/** @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-has-an-admin-screen-drawn-first-req-its-009 */
		conflicts() {
			return (this.journal.conflicts ?? []).map((conflict, index) => ({
				key: `${index}-${conflict.caseId}`,
				caseId: conflict.caseId,
				field: conflict.field,
				caseValue: JSON.stringify(conflict.case?.value ?? ''),
				issueValue: JSON.stringify(conflict.issue?.value ?? ''),
				at: conflict.at,
			}))
		},

		/** @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-has-an-admin-screen-drawn-first-req-its-009 */
		unmapped() {
			return Object.entries(this.journal.unmapped ?? {}).map(
				([login, at]) => ({ login, at }),
			)
		},
	},

	mounted() {
		this.load()
	},

	methods: {
		t,

		/**
		 * Read the configuration and the journal.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-has-an-admin-screen-drawn-first-req-its-009
		 */
		async load() {
			this.loading = true
			this.error = ''
			try {
				const { configuration, journal } = await fetchIssueSync()
				this.form = formFrom(configuration)
				this.journal = {
					lastRun: null,
					conflicts: [],
					unmapped: {},
					...journal,
				}
				this.loaded = true
			} catch (exception) {
				this.error = failureText(
					exception,
					t('integriq', 'The issue sync could not be loaded.'),
				)
			} finally {
				this.loading = false
			}
		},

		/**
		 * Store the configuration.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-an-administrator-configures-which-issues-sync-to-which-cases-req-its-001
		 */
		async save() {
			this.saving = true
			this.saved = false
			this.error = ''
			try {
				this.form = formFrom(
					await storeIssueSync(configurationFrom(this.form)),
				)
				this.saved = true
			} catch (exception) {
				this.error = failureText(
					exception,
					t('integriq', 'The configuration could not be saved.'),
				)
			} finally {
				this.saving = false
			}
		},

		/**
		 * @param {string} value `state` or `state:reason`.
		 * @return {object|null} The matching option.
		 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-case-changes-write-back-to-the-issue-req-its-005
		 */
		stateOption(value) {
			return this.stateOptions.find((option) => option.id === value) ?? null
		},
	},
}
</script>

<style scoped>
.issueSync {
	padding: 20px;
	max-width: 1100px;
}

.issueSync__header {
	display: flex;
	justify-content: space-between;
	align-items: center;
	gap: 16px;
	flex-wrap: wrap;
}

.issueSync__intro {
	color: var(--color-text-maxcontrast);
	margin-bottom: 8px;
}

.issueSync__card {
	display: flex;
	flex-direction: column;
	gap: 12px;
	margin-top: 20px;
	padding: 16px 20px;
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
}

.issueSync__row {
	display: flex;
	gap: 12px;
	align-items: flex-end;
	flex-wrap: wrap;
}

.issueSync__row > * {
	flex: 1 1 220px;
}

.issueSync__row > button {
	flex: none;
}

.issueSync__unmapped {
	display: flex;
	flex-direction: column;
	gap: 4px;
}
</style>
