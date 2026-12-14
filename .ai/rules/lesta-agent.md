---
paths:
  - 'agent/cmd/lesta-agent/**'
---

# Lesta Agent

## Raising agentVersion: three places, and a signed release for panel upgrades
agentVersion in main.go, the lesta-agent-linux-amd64 artifact version (and sha256) in .install/services/node-health/manifest.json, and the built binary's own `version` output must match; .install/scripts/build-agent-release.sh refuses otherwise. The panel offers a panel upgrade only for a release signed offline (agent/dist/lesta-agent-linux-amd64.manifest and .manifest.sig, verified against .install/pins/release-keys). A commit without them can only reach nodes through an installer run.

## A long-running capability needs both lanes and a deadline
An operation that may outlast a heartbeat (backup.encrypted-artifacts.v1 today) must be in the daemon's LongRunning map (main.go), so it runs in the long lane beside the heartbeat, and in config/provisioning.php capability_deadline_minutes, so the panel does not fail it at the 5-minute dispatch deadline and drop its real result. The applier instance's timeout must stay below that deadline.
