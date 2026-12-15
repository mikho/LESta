---
paths:
  - 'app/Http/Controllers/**'
---

# Controllers

## Props of a page that polls are closures
A page that reloads part of itself (usePollWhile, usePoll with `only`) gets every prop as a closure in Inertia::render, and HandleInertiaRequests shares `auth` and `sidebarAccount` as closures. A plain value is computed on every partial reload even when it is not sent. tests/Feature/Performance/QueryCountTest.php holds the query limits for the dashboard poll, the domain poll and the heartbeat; raise a limit only with a reason.

## Panel files go through the named panel disk; outbound addresses through WebhookTarget
Use Storage::disk(config('filesystems.panel')), never Storage::disk('local'), for uploads, imports and prepared downloads (tests still fake 'local', the default). An address a customer gives that the panel or a node will connect to is checked with WebhookTarget::check() (public addresses only; port 443 unless anyPort is passed), and tests bind a WebhookTarget with addresses() stubbed so no DNS is used. Short lifetimes come from config/lifetimes.php, not literals. A check in /up must not use file functions on paths outside the checkout: the production pool has open_basedir.
