---
paths:
  - app/Models/AuditEvent.php
---

# Models

## Audit events are created through Eloquent only, never deleted except by audit:prune
AuditEvent::save() opens a transaction and its creating hook locks the one-row audit_chain_head table to read the parent hash; created writes the new head. A row inserted with DB::table(), insert(), saveQuietly() or a factory that skips events forks the chain and audit:verify-chain fails. Rows leave only through audit:prune, which deletes from the old end and moves anchor_hash. A new column that should be tamper-evident is appended to chainHash() only when set, so older rows still verify.
