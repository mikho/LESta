---
paths:
  - 'app/Http/Requests/**'
---

# Requests

## Every request that takes a domain name uses UnclaimedDomainName
Web domains, aliases, mail domains and DNS zones are unique only per table. A request that creates or renames any of them adds `new UnclaimedDomainName($account)` (app/Rules), which refuses a name that another account holds, or a parent of it, in any of the four. Shared panel and API requests get the account from the ResolvesRequestAccount trait. A new kind of resource that carries a host name must be added to the rule's four queries.
