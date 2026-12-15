---
paths:
  - 'app/Http/Controllers/**'
---

# Controllers

## Props of a page that polls are closures
A page that reloads part of itself (usePollWhile, usePoll with `only`) gets every prop as a closure in Inertia::render, and HandleInertiaRequests shares `auth` and `sidebarAccount` as closures. A plain value is computed on every partial reload even when it is not sent. tests/Feature/Performance/QueryCountTest.php holds the query limits for the dashboard poll, the domain poll and the heartbeat; raise a limit only with a reason.
