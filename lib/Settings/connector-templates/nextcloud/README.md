# Nextcloud instances

Two templates to read Nextcloud instances, used by stackiq's environment
status feed (stackiq change `environment-status-feed`, sources S2 and S3).

| Template | Signs in | Reads | Used for |
|---|---|---|---|
| `nextcloud-instance` | app password of a dedicated admin account, in the credential broker | `status.php`, `/ocs/v2.php/cloud/apps?filter=enabled`, `/ocs/v2.php/cloud/apps/{id}`, `/ocs/v2.php/apps/serverinfo/api/v1/info` | instances you run yourself: version, apps with versions, storage, users (S2) |
| `nextcloud-public` | no | `status.php`, `/ocs/v2.php/cloud/capabilities`, the TLS certificate | the availability and certificate probe (S3), and the version of an instance a client runs itself, without installing anything there |

Integriq only reads. The flows and mappings that turn these reads into
stackiq environments ship with stackiq (`lib/Settings/flows/environment-*.json`),
because stackiq owns the environment data. The availability check uses the
`openconnector.source-probe` flow node: a host that does not answer is recorded
as down, not as a failed run.

The serverinfo app answers active users over the last 5 minutes, hour and
24 hours, not 30 days. The 24-hour figure is the one to show, labelled as
"active today".

The app password needs an admin account: the provisioning app list and
serverinfo answer admins only. Create a dedicated account for it, so the
password can be revoked without touching a person's account.

Checked on 12 December 2026.
