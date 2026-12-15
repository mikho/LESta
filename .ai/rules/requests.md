---
paths:
  - 'app/Http/Requests/**'
---

# Requests

## Every request that takes a domain name uses UnclaimedDomainName
Web domains, aliases, mail domains and DNS zones are unique only per table. A request that creates or renames any of them adds `new UnclaimedDomainName($account)` (app/Rules), which refuses a name that another account holds, or a parent of it, in any of the four. Shared panel and API requests get the account from the ResolvesRequestAccount trait. A new kind of resource that carries a host name must be added to the rule's four queries.

## A form mirrors the node's grammar, and patterns end in \z
A field that ends up in a node operation is validated in the request with the same grammar the Go capability enforces (ValidCronField, MailAccount::FORWARD_PATTERN, ValidDnsTargetHostname and so on), so the mistake shows on the form and not as a failed operation. When a Go pattern changes, change the PHP one with it. End every pattern with \z, never $ ($ also matches before a trailing line break). A route that removes or changes something is not a GET; a file download that must be a POST uses a plain form with the page's csrfToken prop (see backups/index.tsx).
