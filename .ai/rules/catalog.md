---
paths:
  - 'agent/internal/catalog/**'
---

# Catalog

## Passkey-confirmed operations are listed in three places
Which operations the signer signs only with a passkey confirmation is decided by catalog.NeedsConfirmation (agent/internal/catalog/confirm.go) and mirrored by App\Services\Provisioning\OperationConfirmation::needed. Both are tested against docs/protocol/confirmation-vectors.json; change all three together. A new capability must get an explicit entry in the confirmations map (a test checks the map covers the whole catalog). The panel records such an operation with confirmation_required and never asks the signer to sign it without an assertion.
