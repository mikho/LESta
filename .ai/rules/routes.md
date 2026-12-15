---
paths:
  - 'routes/**'
---

# Routes

## Routes that claim a domain name carry the domain-claims middleware
A route that creates or renames a web domain, alias, mail domain or DNS zone (panel and API) takes `->middleware('domain-claims')` (SerializesDomainClaims). UnclaimedDomainName reads four tables and the insert comes later; the middleware holds one cache lock from validation to commit so two accounts cannot take the same name in two tables at once.
