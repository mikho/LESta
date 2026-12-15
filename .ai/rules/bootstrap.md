---
paths:
  - 'bootstrap/**'
---

# Bootstrap

## The panel pins its host and trusts no proxy by default
bootstrap/app.php calls trustHosts with the APP_URL host plus config('app.trusted_hosts') (TRUSTED_HOSTS), no subdomains, and trustProxies without HEADER_X_FORWARDED_HOST; config('app.trusted_proxies') defaults to empty. Do not put 127.0.0.1 back as a default: on a single-node install tenant PHP and cron run on loopback. The host check is off in the "testing" environment; tests/Feature/TrustedHostTest.php switches to production to exercise it and must reset Request::setTrustedHosts afterwards.
