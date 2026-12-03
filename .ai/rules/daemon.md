---
paths:
  - 'agent/internal/daemon/**'
---

# Daemon

## The daemon never creates operation results
Since agent 1.0.99 every operation result is signed by the root applier that ran it (lesta/result/v1, key /etc/lesta/applier/result.key) and the panel drops anything else. The daemon only routes signed operations and forwards the applier's SignedResult; when an applier gives no result it logs and reports nothing. Never add a synthetic or daemon-built result: the panel would drop it as bad_signature.
