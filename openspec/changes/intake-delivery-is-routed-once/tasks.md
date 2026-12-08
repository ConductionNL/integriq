# Tasks: intake-delivery-is-routed-once

- [x] 1.1 `IntakeRoutingService::routeOnce()`: a routed or held message with the same channel and channel id answers a repeat; otherwise `route()`.
- [x] 1.2 `IntakeChannelsController::inbound()` routes through `routeOnce()`.
- [x] 2.1 Unit tests: a repeat returns the earlier message and routes nothing; another channel's id, an empty id, a received or failed earlier message and an unreadable store route as new; the inbound leg calls `routeOnce()`.
- [ ] 2.2 Live check: replay one signed Teams delivery twice on a running instance; one case is opened and both answers carry the same message id.
