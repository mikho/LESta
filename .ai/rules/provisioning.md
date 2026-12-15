---
paths:
  - 'app/Actions/Provisioning/**'
---

# Provisioning

## Read an operation's data when its result arrives, not later
provisioning_operations.data (what the node read back) is encrypted and provisioning:prune sets it to null 24 hours after the operation finished (RETENTION_OPERATION_DATA_HOURS). Anything that must outlive that is copied to its own column in the completion handler. Operations past RETENTION_OPERATIONS_DAYS are deleted except the newest one of a resource, so never rely on an older operation row still existing.
