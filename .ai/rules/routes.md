---
paths:
  - 'routes/**'
---

# Routes

## Routes that claim a domain name carry the domain-claims middleware
A route that creates or renames a web domain, alias, mail domain or DNS zone (panel and API) takes `->middleware('domain-claims')` (SerializesDomainClaims). UnclaimedDomainName reads four tables and the insert comes later; the middleware holds a cache lock per family of names (their last two labels, taken from the `domain` and `aliases` inputs) from validation to commit, so two accounts cannot take related names in two tables at once. A claim route whose names arrive in other fields must teach the middleware those fields.
