---
paths:
  - 'agent/internal/capability/agentupgrade/**'
---

# Agentupgrade

## update-check runs from the previous binary: keep marker and confirmation formats
lesta-agent-rollback runs `lesta-agent.previous update-check`, so the version being replaced judges the upgrade. The new binary writes the confirmation, the old one reads it: changing the content of upgrade-pending or upgrade-confirmed makes every upgrade from an older agent roll back. Add checks that the old reader ignores (file times, extra files beside the marker), never new lines. A change to the Checker takes effect only from the first upgrade away from the build that has it.
