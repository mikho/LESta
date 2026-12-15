---
paths:
  - 'tests/Feature/Acme/**'
---

# Acme

## Run the Pebble tests with ~/go/bin on PATH before a push
IssueAcmeCertificatePebbleTest is skipped when the pebble binary is not on PATH, so a plain local run never executes it and only CI does. On the Mac pebble is in ~/go/bin: prefix PATH with it and the three tests run (about 40 s). The H-01 change to WebDomain::resolveDnsZone (zone matched by account) broke one of them unnoticed for three pushes.
