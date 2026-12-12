# Review engine configuration after upgrading

Integriq stores its engine configuration (endpoints, mappings, jobs,
synchronizations, contracts, event subscriptions, ZGW notification
subscriptions, environments, LTI and EUDI rows) as OpenRegister objects. Before
this release those schemas carried no authorization block, so **every signed-in
account could create and change them** through OpenRegister's generic objects
API. The release makes create, update and delete administrator-only
(`lib/Settings/register.d/99-engine-config-lockdown.json`). Signed-in accounts
can still read the engine configuration; the LTI identity links and the EUDI
rows are readable by administrators only.

## What changes for delegated teams

Mappings, synchronizations, jobs, endpoints and event subscriptions are on the
action matrix (Configuration objects). Their write rights used to default to
every signed-in user. The upgrade narrows each of those rights to `admin`, but
only where it still held that old default: a right you granted to a named group
is kept.

The old default cannot be told apart from a deliberate choice for every
signed-in user. If a team relied on it, grant the right again on the action
matrix, preferably to that team's group instead of to everyone. The upgrade
narrows once, so a right you grant afterwards stays.

## What the lockdown does not change

The lockdown does not touch what already exists. An object a non-administrator
created before the upgrade:

- keeps working, because the engine reads its own configuration with the app's
  authority: a planted endpoint keeps answering, a planted subscription keeps
  delivering;
- stays editable by the account that created it, because OpenRegister lets an
  object's owner change it.

Check once, right after the upgrade, which engine objects an ordinary account
owns.

## 1. List the objects owned by non-administrators

Run this as an administrator. It prints every engine object whose owner is not
in the `admin` group (seeded objects belong to `__system__` and are skipped).

```bash
NC=https://nextcloud.example.org          # your instance
AUTH='admin:<app-password>'               # an administrator app password
ADMINS=$(occ group:list --output=json | jq -c '.admin')   # or list them by hand

for schema in endpoint mapping job synchronization synchronization_contract \
    event_subscription notificaties_abonnement environment lti_deployment \
    lti_identity_link eudi_credential_offer eudi_issuance_session eudi_status_list; do
  curl -s -u "$AUTH" -H 'OCS-APIRequest: true' \
    "$NC/index.php/apps/openregister/api/objects/integriq/$schema?_limit=1000" \
  | jq -r --arg s "$schema" --argjson admins "$ADMINS" '
      .results[]?
      | select(.["@self"].owner as $o | ($o != "__system__") and (($admins | index($o)) == null))
      | "\($s)\t\(.id)\t\(.["@self"].owner)\t\(.name // .title // "")"'
done
```

`occ` stands for `php occ` as the web server user (for example
`sudo -u www-data php occ`). Each line is the schema, the object id, the owner
and the name.

## 2. Decide per object

- **You recognise it**: leave it, or ask the owner who it serves.
- **You do not recognise it**: disable or delete it in Integriq. Pay most
  attention to `endpoint` (it can serve anonymous traffic with a source's stored
  credentials), `event_subscription` and `notificaties_abonnement` (they deliver
  data to a URL of their creator's choice) and `job` (it runs an action).
