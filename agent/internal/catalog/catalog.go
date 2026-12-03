// Package catalog names every capability a node applies operations for, with the payload check
// each one runs before it touches the system. The operation signer refuses to sign an operation
// the catalog does not know or whose payload fails that check; the appliers run the same check on
// every operation they receive.
package catalog

import (
	"encoding/json"
	"fmt"

	"github.com/mikho/LESta/agent/internal/capability/acme"
	"github.com/mikho/LESta/agent/internal/capability/agentupgrade"
	"github.com/mikho/LESta/agent/internal/capability/apache"
	"github.com/mikho/LESta/agent/internal/capability/backup"
	"github.com/mikho/LESta/agent/internal/capability/bind9"
	"github.com/mikho/LESta/agent/internal/capability/cron"
	"github.com/mikho/LESta/agent/internal/capability/files"
	"github.com/mikho/LESta/agent/internal/capability/identity"
	"github.com/mikho/LESta/agent/internal/capability/mail"
	"github.com/mikho/LESta/agent/internal/capability/mariadb"
	"github.com/mikho/LESta/agent/internal/capability/metrics"
	"github.com/mikho/LESta/agent/internal/capability/nginx"
	"github.com/mikho/LESta/agent/internal/capability/operationkeys"
	"github.com/mikho/LESta/agent/internal/capability/phpfpm"
	"github.com/mikho/LESta/agent/internal/capability/servicecontrol"
	"github.com/mikho/LESta/agent/internal/capability/serviceuninstall"
	"github.com/mikho/LESta/agent/internal/capability/sshaccess"
	"github.com/mikho/LESta/agent/internal/protocol"
)

// Validator is a capability's ValidatePayload.
type Validator func(operation protocol.Operation, resourceID string, payload json.RawMessage) error

var validators = map[string]Validator{
	"web.nginx.v1":                  nginx.ValidatePayload,
	"dns.bind9.v1":                  bind9.ValidatePayload,
	"web.apache.v1":                 apache.ValidatePayload,
	"web.php-fpm.v1":                phpfpm.ValidatePayload,
	"tls.acme.v1":                   acme.ValidatePayload,
	"node.service-control.v1":       servicecontrol.ValidatePayload,
	"node.service-uninstall.v1":     serviceuninstall.ValidatePayload,
	"node.ssh-access.v1":            sshaccess.ValidatePayload,
	"node.agent-upgrade.v1":         agentupgrade.ValidatePayload,
	"node.operation-keys.v1":        operationkeys.ValidatePayload,
	"database.tenant.v1":            mariadb.ValidatePayload,
	"scheduler.account-cron.v1":     cron.ValidatePayload,
	"system.account-identity.v1":    identity.ValidatePayload,
	"mail.smtp-imap.v1":             mail.ValidatePayload,
	"backup.encrypted-artifacts.v1": backup.ValidatePayload,
	"metrics.usage.v1":              metrics.ValidatePayload,
	"files.manager.v1":              files.ValidatePayload,
}

// Known reports whether capability is one a node applies operations for.
func Known(capability string) bool {
	_, ok := validators[capability]

	return ok
}

// Capabilities returns every capability name in the catalog.
func Capabilities() []string {
	names := make([]string, 0, len(validators))
	for name := range validators {
		names = append(names, name)
	}

	return names
}

// ValidatePayload runs capability's payload check. An unknown capability is an error.
func ValidatePayload(capability string, operation protocol.Operation, resourceID string, payload json.RawMessage) error {
	validate, ok := validators[capability]
	if !ok {
		return fmt.Errorf("capability %q is not in the catalog", capability)
	}

	return validate(operation, resourceID, payload)
}
