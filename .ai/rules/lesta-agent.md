---
paths:
  - 'agent/cmd/lesta-agent/**'
---

# Lesta Agent

## Raising agentVersion: three places, and a signed release for panel upgrades
agentVersion in main.go, the lesta-agent-linux-amd64 artifact version (and sha256) in .install/services/node-health/manifest.json, and the built binary's own `version` output must match; .install/scripts/build-agent-release.sh refuses otherwise. The panel offers a panel upgrade only for a release signed offline (agent/dist/lesta-agent-linux-amd64.manifest and .manifest.sig, verified against .install/pins/release-keys). A commit without them can only reach nodes through an installer run.

## A long-running capability needs both lanes and a deadline
An operation that may outlast a heartbeat (backup.encrypted-artifacts.v1 today) must be in the daemon's LongRunning map (main.go), so it runs in the long lane beside the heartbeat, and in config/provisioning.php capability_deadline_minutes, so the panel does not fail it at the 5-minute dispatch deadline and drop its real result. The applier instance's timeout must stay below that deadline.

## Any change to a Go file changes the committed binary's hash
CI (job agent, "The committed agent binary is the one this source builds") rebuilds the agent with the exact Go version of the build host (1.27.1, CGO_ENABLED=0, -buildvcs=false -trimpath -ldflags="-s -w") and compares the hash with agent/dist and the node-health manifest. Even a comment moves line numbers and changes the hash (found 2026-12-15). After any edit under agent/, rebuild on VM 102, commit agent/dist and the manifest sha256 together. The build is the same on VM 102, the CI image and a Mac with GOTOOLCHAIN=go1.27.1, so the Mac can check the hash but not run the tests.
