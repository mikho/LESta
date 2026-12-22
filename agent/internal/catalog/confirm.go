package catalog

import (
	"encoding/json"
	"strings"

	"github.com/mikho/LESta/agent/internal/protocol"
)

// confirmer decides whether one operation of a capability is destructive enough that the signer
// signs it only when an administrator's passkey confirmed it.
type confirmer func(operation protocol.Operation, payload json.RawMessage) bool

func always(protocol.Operation, json.RawMessage) bool { return true }

func never(protocol.Operation, json.RawMessage) bool { return false }

// confirmations has an entry for every capability in validators (a test holds them equal), so a
// capability cannot be added without deciding whether it needs a passkey.
var confirmations = map[string]confirmer{
	"web.nginx.v1":               never,
	"dns.bind9.v1":               never,
	"web.apache.v1":              never,
	"web.php-fpm.v1":             never,
	"tls.acme.v1":                never,
	"node.service-control.v1":    never,
	"node.service-uninstall.v1":  always,
	"node.ssh-access.v1":         opensSSH,
	"node.agent-upgrade.v1":      upgradesAgent,
	"node.operation-keys.v1":     always,
	"database.tenant.v1":         never,
	"scheduler.account-cron.v1":  never,
	"system.account-identity.v1": never,
	"mail.smtp-imap.v1":          never,
	// A whole-node restore; an account's own restore names the account and is not on the list.
	"backup.encrypted-artifacts.v1": restoresWholeNode,
	"metrics.usage.v1":              never,
	"files.manager.v1":              never,
}

// NeedsConfirmation reports whether the signer signs this operation only with a passkey's
// confirmation. A capability the catalog does not know needs one (the signer refuses it anyway).
func NeedsConfirmation(capability string, operation protocol.Operation, payload json.RawMessage) bool {
	decide, ok := confirmations[capability]
	if !ok {
		return true
	}

	return decide(operation, payload)
}

// opensSSH is an ssh-access operation that opens port 22. Closing takes access away and needs none;
// a payload that does not say counts as opening. Only the exact key "open" is read: a payload with
// a case variant such as "Open" counts as opening too (audit A-05; the canonical encoding refuses
// such a payload anyway).
func opensSSH(_ protocol.Operation, payload json.RawMessage) bool {
	var p map[string]json.RawMessage
	if err := json.Unmarshal(payload, &p); err != nil {
		return true
	}

	for key := range p {
		if key != "open" && strings.EqualFold(key, "open") {
			return true
		}
	}

	open, ok := p["open"]

	return !ok || string(open) != "false"
}

// restoresWholeNode is a restore whose payload names no account.
func restoresWholeNode(operation protocol.Operation, payload json.RawMessage) bool {
	if operation != protocol.OperationRestore {
		return false
	}

	var p map[string]json.RawMessage
	if err := json.Unmarshal(payload, &p); err != nil {
		return true
	}

	account, ok := p["account"]

	return !ok || string(account) == "null"
}

// upgradesAgent is an agent upgrade that installs a release. The observe that confirms a finished
// upgrade only writes the node's own confirmation and needs none.
func upgradesAgent(operation protocol.Operation, _ json.RawMessage) bool {
	return operation != protocol.OperationObserve
}
