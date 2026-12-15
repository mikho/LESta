---
paths:
  - 'app/Actions/Mail/**'
---

# Mail

## An unverified mail domain reaches the node only as suspended
A mail domain is active on its node only after proof of control (MailDomain::isVerified(), set by VerifyMailDomain from a TXT record read through a public resolver, or by `mail:verify-domains --approve`). Until then MailDomain::toProvisioningPayload() sends `suspended: true`, which the agent renders as absent from every mail config file. Always build a mail domain's node payload with toProvisioningPayload(); never set verified_at outside VerifyMailDomain or CreateMailDomain. Holding the name in another table is not proof, only a web domain with an issued Let's Encrypt certificate is (MailDomain::accountProvesControl()).
