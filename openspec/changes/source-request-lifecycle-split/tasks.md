# Tasks: source-request-lifecycle-split

- [x] 1. `Service/Call/SourceConfiguration`: the declared request options, `request`, the lifecycle settings and `separate()` (REQ-SRL-001, REQ-SRL-002). Test: `tests/Unit/Service/Call/SourceConfigurationTest.php`, including a check that every `GuzzleHttp\RequestOptions` value is declared.
- [x] 2. `CallService::mergeSourceConfiguration()` merges only request options (REQ-SRL-001). Test: `tests/Unit/Service/CallServiceRequestLifecycleSplitTest.php` drives a real call: a flat source with webhook, registration, probe, pace and paging settings sends none of them; `request` is rendered, sent and wins; a method override in `request` applies.
- [x] 3. Repair step `SeparateSourceRequestOptions`, after `MigrateSourceLoginToConfiguration` (REQ-SRL-002). Test: `tests/Unit/Repair/SeparateSourceRequestOptionsTest.php` (raw read, one save, key names only in the log, run-once marker, retry after a failure).
