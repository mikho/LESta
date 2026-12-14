---
paths:
  - 'agent/cmd/lesta-agent/**'
---

# Lesta Agent

## Raising agentVersion: three places, and a signed release for panel upgrades
agentVersion in main.go, the lesta-agent-linux-amd64 artifact version (and sha256) in .install/services/node-health/manifest.json, and the built binary's own `version` output must match; .install/scripts/build-agent-release.sh refuses otherwise. The panel offers a panel upgrade only for a release signed offline (agent/dist/lesta-agent-linux-amd64.manifest and .manifest.sig, verified against .install/pins/release-keys). A commit without them can only reach nodes through an installer run.
