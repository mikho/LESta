---
paths:
  - 'app/Actions/Provisioning/**'
---

# Provisioning

## Read an operation's data when its result arrives, not later
provisioning_operations.data (what the node read back) is encrypted and provisioning:prune sets it to null 24 hours after the operation finished (RETENTION_OPERATION_DATA_HOURS). Anything that must outlive that is copied to its own column in the completion handler. Operations past RETENTION_OPERATIONS_DAYS are deleted except the newest one of a resource, so never rely on an older operation row still existing.

## A completion handler implements OperationCompletionHandler and is listed in HANDLERS
What follows from an operation's result goes in a class that implements App\Contracts\OperationCompletionHandler and is added to CompletesProvisioningOperation::HANDLERS, nowhere else. Handlers run for every finished operation inside the transaction that stores the result, so return at once for operations that are not yours, do no slow or external work there (dispatch a job with afterCommit), and expect a rollback to undo your writes if the process dies.

## Placement needs a running capability; resolveFor does not
Node::firstWithActiveCapability (where a new resource goes) requires, with the daemon driver, a recent node heartbeat and a capability status of running; a row an admin added and never installed, or a stopped service, takes nothing new. The fake driver and capabilities without status tracking (metrics) skip the status check, so a daemon-driver test must create its capability with ->running(). resolveFor and Node::hasCapability stay status-blind on purpose: resources already on a node keep getting their updates. RerenderWebDomain sends web.nginx.v1 only by design (redirects, protected folders and IP rules exist in the nginx vhost alone); ResyncNode::handleWebDomains is what renders Apache, nginx and the PHP pool again.
