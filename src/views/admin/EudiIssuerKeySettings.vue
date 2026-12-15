<!--
  - SPDX-FileCopyrightText: 2026 Conduction B.V.
  - SPDX-License-Identifier: EUPL-1.2
-->

<!--
  EudiIssuerKeySettings: the key integriq signs EUDI wallet credentials with,
  for the active organisation. Shows its fingerprint (kid) and algorithm, and
  rotates it after a confirmation. A rotated-out key stays published, so
  credentials it signed keep verifying; only new credentials use the new key.
  Reads GET /api/admin/eudi/keys (which creates the first key when there is
  none) and posts /api/admin/eudi/keys/rotate (#2174, row id-eudi-keys).

  @spec openspec/specs/eudi-wallet-credential-issuance/spec.md#requirement-an-administrator-sees-and-rotates-the-issuer-key-from-the-settings-page
-->
<template>
	<section
		class="integriq-admin__section"
		data-testid="admin-eudi-issuer-key-section">
		<p class="integriq-admin__hint">
			{{
				t(
					'integriq',
					'Wallet credentials are signed with this key. Rotate it when it may have leaked; credentials signed earlier keep verifying.',
				)
			}}
		</p>

		<div v-if="error" class="integriq-admin__action-error" role="alert">
			{{ error }}
		</div>
		<p
			v-if="rotated"
			class="integriq-admin__hint"
			role="status"
			data-testid="admin-eudi-issuer-key-rotated">
			{{ t('integriq', 'The issuer key was rotated.') }}
		</p>

		<p v-if="loading" class="integriq-admin__hint">
			{{ t('integriq', 'Loading the key…') }}
		</p>
		<template v-else-if="kid">
			<dl class="eudi-issuer-key__facts">
				<dt>{{ t('integriq', 'Fingerprint') }}</dt>
				<dd>
					<code data-testid="admin-eudi-issuer-key-kid">{{ kid }}</code>
				</dd>
				<dt>{{ t('integriq', 'Algorithm') }}</dt>
				<dd>{{ algorithm }}</dd>
			</dl>

			<NcButton
				v-if="!confirming"
				data-testid="admin-eudi-issuer-key-rotate"
				:disabled="busy"
				@click="confirming = true">
				{{ t('integriq', 'Rotate key') }}
			</NcButton>
			<div
				v-else
				class="eudi-issuer-key__confirm"
				data-testid="admin-eudi-issuer-key-confirm">
				<p>
					{{
						t(
							'integriq',
							'New credentials will be signed with a new key. Rotate now?',
						)
					}}
				</p>
				<NcButton
					variant="primary"
					data-testid="admin-eudi-issuer-key-rotate-now"
					:disabled="busy"
					@click="rotate">
					{{ t('integriq', 'Rotate now') }}
				</NcButton>
				<NcButton :disabled="busy" @click="confirming = false">
					{{ t('integriq', 'Cancel') }}
				</NcButton>
			</div>
		</template>
	</section>
</template>

<script>
import axios from '@nextcloud/axios'
import { translate as t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { NcButton } from '@nextcloud/vue'

const BASE = '/apps/integriq/api/admin/eudi/keys'

export default {
	name: 'EudiIssuerKeySettings',

	components: { NcButton },

	data() {
		return {
			loading: true,
			busy: false,
			confirming: false,
			error: '',
			kid: '',
			algorithm: '',
			rotated: false,
		}
	},

	created() {
		this.load()
	},

	methods: {
		t,

		/**
		 * Read the active key's public facts.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/eudi-wallet-credential-issuance/spec.md#requirement-an-administrator-sees-and-rotates-the-issuer-key-from-the-settings-page
		 */
		async load() {
			this.loading = true
			this.error = ''
			try {
				const { data } = await axios.get(generateUrl(BASE))
				this.kid = data?.kid || ''
				this.algorithm = data?.algorithm || ''
			} catch {
				this.error = t('integriq', 'The issuer key could not be read.')
			} finally {
				this.loading = false
			}
		},

		/**
		 * Rotate the key and show the new fingerprint.
		 *
		 * @return {Promise<void>}
		 * @spec openspec/specs/eudi-wallet-credential-issuance/spec.md#requirement-an-administrator-sees-and-rotates-the-issuer-key-from-the-settings-page
		 */
		async rotate() {
			this.busy = true
			this.error = ''
			this.rotated = false
			try {
				const { data } = await axios.post(generateUrl(`${BASE}/rotate`))
				this.kid = data?.kid || this.kid
				this.algorithm = data?.algorithm || this.algorithm
				this.confirming = false
				this.rotated = true
			} catch {
				this.error = t('integriq', 'The issuer key could not be rotated.')
			} finally {
				this.busy = false
			}
		},
	},
}
</script>

<style scoped>
.eudi-issuer-key__facts {
	display: grid;
	grid-template-columns: max-content 1fr;
	gap: calc(var(--default-grid-baseline) * 1)
		calc(var(--default-grid-baseline) * 3);
	margin-block: calc(var(--default-grid-baseline) * 2);
}

.eudi-issuer-key__facts dt {
	color: var(--color-text-maxcontrast);
}

.eudi-issuer-key__facts code {
	word-break: break-all;
}

.eudi-issuer-key__confirm {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: calc(var(--default-grid-baseline) * 2);
}

.eudi-issuer-key__confirm p {
	flex-basis: 100%;
	margin: 0;
}
</style>
