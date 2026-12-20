# GitHub mock: code search and issue creation

Replays `GET /search/code` as GitHub sends it for API version `2022-11-28`:

- the body: `total_count`, `incomplete_results`, `items[]` with `repository.full_name`, `path`, `sha`, `url`, `html_url`;
- `Link` with `rel="next"`, `rel="last"`, `rel="prev"`, `rel="first"`;
- `X-RateLimit-Limit`, `-Remaining`, `-Reset` (epoch seconds), `-Used`, `-Resource: code_search`.

When the quota is spent it answers `403` with `X-RateLimit-Remaining: 0`, as GitHub does. The quota refills when `X-RateLimit-Reset` passes.

The first three results are real repositories with a `publiccode.yml` (ConductionNL/opencatalogi, Amsterdam/signals-frontend, italia/publiccode-editor), so a follow-up fetch from `raw.githubusercontent.com` finds a real file.

| Variable | Default | Meaning |
|---|---|---|
| `PORT` | `8080` | Listen port |
| `LIMIT` | `10` | Requests per window, GitHub's code search limit per minute |
| `TOTAL` | `25` | Results in the corpus |
| `WINDOW` | `60` | Seconds until the quota refills |
| `ISSUE_START` | `1001` | Number of the first issue it creates |
| `HOST` | `0.0.0.0` | Listen address (`127.0.0.1` next to a Nextcloud on the same machine) |

## Publishing a case (case-publish-to-github)

For the publish flow (REQ-ITS-010) it answers the two calls a GitHub App installation makes, with the status codes and body shapes GitHub sends:

- `POST /app/installations/{id}/access_tokens`: `201`, a `ghs_mock<id>` token that expires in an hour;
- `POST /repos/{owner}/{repo}/issues`: `201` with the created issue (`number`, `html_url`, `url`, `labels`, `body`, ...) and a `Location` header; `422` without a title; `401` without an `Authorization` header.

Nothing leaves the machine: the mock only records what it received. Point integriq at it with the test-only system value, which is honoured for a loopback host only (`localhost`, `127.0.0.1`, `::1`), so the App's token can never be sent elsewhere through it:

```bash
python3 tests/mocks/github/server.py &   # PORT=8080 HOST=0.0.0.0
php occ config:system:set integriq.github_api_base_override --value=http://127.0.0.1:8080
# ... publish, then GET http://127.0.0.1:8080/__issues
php occ config:system:delete integriq.github_api_base_override
```

In a Docker stack, run the mock in the Nextcloud container's network namespace (`--network container:<nextcloud>`) so it is on Nextcloud's loopback.

Control endpoints, not part of GitHub: `POST /__reset?limit=N` resets the quota, the request log and the created issues; `GET /__requests` lists the requests served (method, path, whether an `Authorization` header came along, never its value); `GET /__issues` lists the issues created, with the title, body and labels received.
