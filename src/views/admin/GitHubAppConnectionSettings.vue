<!-- SPDX-License-Identifier: EUPL-1.2 -->
<!-- SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl> -->

<!--
  GitHubAppConnectionSettings: section "GitHub App connection" on the
  Connections tab of the admin settings (ADR-079), the content of board
  integriq/IqGitHubAppConnection.

  Tests the GitHub App connection a broker credential id names, through
  POST /api/github-app/connections/test, and shows who the App is, the
  account it is installed on, what it may do, the repositories it sees and,
  per consumer, what it lacks. A failed test names the step and what to check.
  No answer carries the key, a token or the webhook secret.

  @spec openspec/changes/archive/2026-12-20-github-app-connection/specs/github-app-connection/spec.md#requirement-the-connection-test-proves-the-app-and-its-installation-req-gha-002
-->
<template>
	<div class="githubApp" data-testid="github-app-connection">
		<p class="githubApp__intro">
			{{
				t(
					'integriq',
					'One GitHub App for every GitHub feature. Features use this connection by its id, never a token of their own.',
				)
			}}
			<a
				href="https://github.com/ConductionNL/integriq/blob/main/docs/features/github-app-connection.md"
				target="_blank"
				rel="noopener noreferrer">
				{{ t('integriq', 'How to set up a GitHub App') }}
			</a>
		</p>
		<NcNoteCard
			v-for="note in disconnectedNotes"
			:key="note.type"
			:type="note.type"
			:data-testid="`github-app-disconnected-${note.type}`">
			{{ note.text }}
			<a
				v-if="note.type === 'info' && disconnected.appSettingsUrl"
				:href="disconnected.appSettingsUrl"
				target="_blank"
				rel="noopener noreferrer">
				{{ t('integriq', 'Open the App on GitHub') }}
			</a>
		</NcNoteCard>
		<GitHubAppCreate
			:key="createKey"
			@connected="onConnected"
			@facts="onFacts" />
		<div v-if="connection.credentialId" class="githubApp__row">
			<NcButton
				variant="error"
				data-testid="github-app-disconnect"
				@click="disconnectOpen = true">
				{{ t('integriq', 'Disconnect') }}
			</NcButton>
		</div>
		<GitHubAppDisconnectDialog
			:open="disconnectOpen"
			:app="connection.name || connection.slug || ''"
			:busy="disconnecting"
			@close="disconnectOpen = false"
			@confirm="disconnect" />
		<div class="githubApp__row">
			<NcTextField
				v-model="credentialId"
				:label="t('integriq', 'GitHub App credential')"
				:helperText="
					t(
						'integriq',
						'The credential in the OpenRegister vault that holds the App id, installation id, private key and webhook secret.',
					)
				"
				data-testid="github-app-credential" />
			<NcButton
				variant="primary"
				:disabled="testing || credentialId.trim() === ''"
				data-testid="github-app-test"
				@click="runTest">
				{{ t('integriq', 'Test connection') }}
			</NcButton>
		</div>

		<NcNoteCard v-if="error" type="error" data-testid="github-app-error">
			{{ error }}
		</NcNoteCard>

		<template v-if="result && !result.ok">
			<NcNoteCard type="error" data-testid="github-app-failed">
				<p>
					{{
						t('integriq', 'The test failed at step {step}: {message}', {
							step: result.step,
							message: result.message,
						})
					}}
				</p>
				<p>{{ hint }}</p>
			</NcNoteCard>
		</template>

		<NcNoteCard v-if="installHref" type="info" data-testid="github-app-install">
			<p>
				{{
					t(
						'integriq',
						'The App is not installed on any repository yet. Install it on GitHub and choose the repositories it may use, then test the connection again.',
					)
				}}
			</p>
			<a :href="installHref" target="_blank" rel="noopener noreferrer">
				{{ t('integriq', 'Install the App on GitHub') }}
			</a>
		</NcNoteCard>

		<template v-if="result && result.ok">
			<NcNoteCard type="success" data-testid="github-app-ok">
				{{
					t('integriq', 'Connected as {app} on {account}.', {
						app: result.app.name || result.app.slug,
						account: result.account,
					})
				}}
			</NcNoteCard>
			<NcNoteCard
				v-for="line in warnings"
				:key="line.consumer"
				type="warning"
				:data-testid="`github-app-warning-${line.consumer}`">
				{{ line.text }}
			</NcNoteCard>
			<dl class="githubApp__facts" data-testid="github-app-permissions">
				<template v-for="row in permissions" :key="row.name">
					<dt>{{ row.name }}</dt>
					<dd>{{ row.level }}</dd>
				</template>
				<dt>{{ t('integriq', 'Events') }}</dt>
				<dd>{{ result.events.join(', ') || t('integriq', 'None') }}</dd>
				<dt>{{ t('integriq', 'Webhook secret') }}</dt>
				<dd>
					{{
						result.webhookSecret
							? t('integriq', 'Stored')
							: t('integriq', 'Not stored')
					}}
				</dd>
			</dl>
			<h3>
				{{
					t('integriq', 'Repositories the App sees ({count})', {
						count: result.repositoryCount,
					})
				}}
			</h3>
			<ul class="githubApp__repos" data-testid="github-app-repositories">
				<li v-for="name in result.repositories" :key="name">
					<code>{{ name }}</code>
				</li>
			</ul>
		</template>
	</div>
</template>

<script>
import { translate as t } from '@nextcloud/l10n'
import { NcButton, NcNoteCard, NcTextField } from '@nextcloud/vue'
import GitHubAppDisconnectDialog from '../../dialogs/GitHubAppDisconnectDialog.vue'
import GitHubAppCreate from './GitHubAppCreate.vue'
import {
	disconnectConnection,
	disconnectNotes,
	installUrl,
	permissionRows,
	stepHint,
	testConnection,
	warningLines,
} from './githubAppConnection.js'

export default {
	name: 'GitHubAppConnectionSettings',

	components: {
		GitHubAppCreate,
		GitHubAppDisconnectDialog,
		NcButton,
		NcNoteCard,
		NcTextField,
	},

	data() {
		return {
			credentialId: '',
			connection: {},
			testing: false,
			result: null,
			error: '',
			createKey: 0,
			disconnectOpen: false,
			disconnecting: false,
			disconnected: null,
		}
	},

	computed: {
		/** @spec openspec/changes/archive/2026-12-20-github-app-connection/specs/github-app-connection/spec.md#requirement-the-connection-shows-what-the-app-may-do-and-warns-about-what-a-consumer-lacks-req-gha-003 */
		permissions() {
			return permissionRows(this.result?.permissions)
		},

		/** @spec openspec/changes/archive/2026-12-20-github-app-connection/specs/github-app-connection/spec.md#requirement-the-connection-shows-what-the-app-may-do-and-warns-about-what-a-consumer-lacks-req-gha-003 */
		warnings() {
			return warningLines(this.result?.warnings)
		},

		/** @spec openspec/changes/github-app-wiring/specs/github-app-connection/spec.md#requirement-the-connection-shows-where-the-app-is-installed-and-how-to-install-it */
		installHref() {
			return installUrl(this.connection, this.result)
		},

		/** @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-disconnects-the-github-app-req-gha-010 */
		disconnectedNotes() {
			return this.disconnected ? disconnectNotes(this.disconnected) : []
		},

		/** @spec openspec/changes/archive/2026-12-20-github-app-connection/specs/github-app-connection/spec.md#requirement-the-connection-test-proves-the-app-and-its-installation-req-gha-002 */
		hint() {
			return stepHint(this.result?.step)
		},
	},

	methods: {
		t,

		/**
		 * Keep the stored facts of the connection integriq created.
		 *
		 * @param {object} connection The facts: App id, slug, installation id, credential id.
		 * @return {void}
		 * @spec openspec/changes/github-app-wiring/specs/github-app-connection/spec.md#requirement-the-connection-shows-where-the-app-is-installed-and-how-to-install-it
		 */
		onFacts(connection) {
			this.connection = connection || {}
		},

		/**
		 * Test the connection integriq created or stored.
		 *
		 * @param {string} credentialId The connection id.
		 * @return {Promise<void>}
		 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-the-manifest-callbacks-are-integriq-routes-guarded-by-a-one-hour-nonce-req-gha-006
		 */
		async onConnected(credentialId) {
			this.disconnected = null
			this.credentialId = credentialId
			await this.runTest()
		},

		/**
		 * Run the connection test for the given credential id.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/archive/2026-12-20-github-app-connection/specs/github-app-connection/spec.md#requirement-the-connection-test-proves-the-app-and-its-installation-req-gha-002
		 */
		async runTest() {
			this.testing = true
			this.error = ''
			this.result = null
			try {
				this.result = await testConnection(this.credentialId.trim())
			} catch (exception) {
				this.error =
					exception?.response?.data?.message
					|| t('integriq', 'The connection test could not run.')
			} finally {
				this.testing = false
			}
		},

		/**
		 * Show the section as for a new connection after a disconnect.
		 *
		 * @param {object} answer The disconnect answer.
		 * @return {void}
		 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-disconnects-the-github-app-req-gha-010
		 */
		forgetConnection(answer) {
			this.disconnected = answer
			this.connection = {}
			this.credentialId = ''
			this.result = null
			this.createKey += 1
		},

		/**
		 * Disconnect the App and confirm it on screen.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/changes/github-app-manifest-flow/specs/github-app-connection/spec.md#requirement-an-administrator-disconnects-the-github-app-req-gha-010
		 */
		async disconnect() {
			this.disconnecting = true
			this.error = ''
			try {
				this.forgetConnection(await disconnectConnection())
			} catch (exception) {
				this.error =
					exception?.response?.data?.message
					|| t('integriq', 'The App could not be disconnected.')
			} finally {
				this.disconnecting = false
				this.disconnectOpen = false
			}
		},
	},
}
</script>

<style scoped>
.githubApp {
	display: flex;
	flex-direction: column;
	gap: var(--default-grid-baseline, 4px);
}

.githubApp__intro {
	color: var(--color-text-maxcontrast);
}

.githubApp__row {
	display: flex;
	flex-wrap: wrap;
	align-items: flex-end;
	gap: calc(2 * var(--default-grid-baseline, 4px));
}

.githubApp__row > :first-child {
	flex: 1 1 280px;
}

.githubApp__facts {
	display: grid;
	grid-template-columns: max-content 1fr;
	gap: var(--default-grid-baseline, 4px)
		calc(4 * var(--default-grid-baseline, 4px));
	margin: 0;
}

.githubApp__facts dt {
	color: var(--color-text-maxcontrast);
}

.githubApp__facts dd {
	margin: 0;
}

.githubApp__repos {
	margin: 0;
	padding-inline-start: calc(5 * var(--default-grid-baseline, 4px));
}
</style>
