// Package registry is the one list of the capabilities a node applies operations for: which
// applier instance hosts each, whether it runs in the daemon's long lane, whether its result is
// reported at once, whether the panel hands it out through the fast lane, and how long the panel
// waits for it.
//
// The daemon, the appliers and the panel all read this list: cmd/lesta-agent builds its lane maps
// and its instances from it, a test holds internal/catalog to the same names, and
// docs/protocol/capabilities.json (JSON below, written by "lesta-agent capabilities") is what the
// panel's config/provisioning.php and ProvisioningOperation::FAST_LANE are tested against. A new
// long-running capability is one entry here; before, it was a lane entry in Go and a deadline
// entry in PHP, and a backup with only one of them failed at the dispatch deadline.
package registry

import (
	"encoding/json"
	"time"
)

// Instance is one applier process, with its own socket and sandbox.
type Instance struct {
	// Name is "default" for the unnamed instance ("lesta-agent applier"), or the argument the
	// others are started with.
	Name string `json:"name"`
	// TimeoutMinutes bounds one operation in this instance; zero means the applier's default
	// (applier.DefaultOperationTimeout, ten minutes).
	TimeoutMinutes int `json:"timeout_minutes"`
}

// Timeout is TimeoutMinutes as a duration.
func (i Instance) Timeout() time.Duration {
	return time.Duration(i.TimeoutMinutes) * time.Minute
}

// Capability is one capability a node applies operations for.
type Capability struct {
	Name string `json:"name"`
	// Instance is the applier instance that hosts it.
	Instance string `json:"instance"`
	// LongRunning: an operation may outlast a heartbeat, so the daemon runs it in the long lane
	// and the panel gives it DeadlineMinutes.
	LongRunning bool `json:"long_running"`
	// DeadlineMinutes is how long the panel waits for a long-running operation by default. It
	// must be longer than the instance's timeout: the node must give up first.
	DeadlineMinutes int `json:"deadline_minutes"`
	// ReportAtOnce: the daemon posts the result the moment it exists, not with its batch.
	ReportAtOnce bool `json:"report_at_once"`
	// FastLane: the panel hands the operation out through the two-second poll, not the heartbeat.
	FastLane bool `json:"fast_lane"`
}

// Instances lists the applier instances. Their sandboxes are in .install/lib/applier-sandbox.conf.
var Instances = []Instance{
	// Capabilities that write configuration files.
	{Name: "default"},
	// The account database (/etc/passwd and friends), which needs /etc writable.
	{Name: "identity"},
	// What works on the tenants' own data.
	{Name: "tenant", TimeoutMinutes: 15},
	// Reads all tenant data and may reach the network. A backup or a restore of a large account
	// takes a long time.
	{Name: "backup", TimeoutMinutes: 180},
	// The one instance without a file-system sandbox.
	{Name: "maintenance", TimeoutMinutes: 30},
}

// Capabilities lists every capability, in the order of the instances above.
var Capabilities = []Capability{
	{Name: "dns.bind9.v1", Instance: "default"},
	{Name: "web.nginx.v1", Instance: "default"},
	{Name: "web.php-fpm.v1", Instance: "default"},
	{Name: "web.apache.v1", Instance: "default"},
	{Name: "mail.smtp-imap.v1", Instance: "default"},
	{Name: "database.tenant.v1", Instance: "default"},
	{Name: "tls.acme.v1", Instance: "default", FastLane: true},
	{Name: "node.service-control.v1", Instance: "default"},

	{Name: "system.account-identity.v1", Instance: "identity"},

	{Name: "files.manager.v1", Instance: "tenant", FastLane: true},
	{Name: "scheduler.account-cron.v1", Instance: "tenant"},
	{Name: "metrics.usage.v1", Instance: "tenant"},

	{Name: "backup.encrypted-artifacts.v1", Instance: "backup", LongRunning: true, DeadlineMinutes: 200},

	{Name: "node.service-uninstall.v1", Instance: "maintenance"},
	// The upgrade restarts the daemon three seconds after it answers.
	{Name: "node.agent-upgrade.v1", Instance: "maintenance", ReportAtOnce: true},
	{Name: "node.ssh-access.v1", Instance: "maintenance"},
	{Name: "node.operation-keys.v1", Instance: "maintenance"},
}

// Names returns every capability name.
func Names() []string {
	names := make([]string, 0, len(Capabilities))
	for _, capability := range Capabilities {
		names = append(names, capability.Name)
	}

	return names
}

// Hosted returns the capabilities the named instance hosts, as the set an applier checks.
func Hosted(instance string) map[string]bool {
	hosted := map[string]bool{}

	for _, capability := range Capabilities {
		if capability.Instance == instance {
			hosted[capability.Name] = true
		}
	}

	return hosted
}

// LongRunning returns the capabilities the daemon runs in its long lane.
func LongRunning() map[string]bool {
	return where(func(c Capability) bool { return c.LongRunning })
}

// ReportAtOnce returns the capabilities whose result the daemon posts at once.
func ReportAtOnce() map[string]bool {
	return where(func(c Capability) bool { return c.ReportAtOnce })
}

func where(keep func(Capability) bool) map[string]bool {
	set := map[string]bool{}

	for _, capability := range Capabilities {
		if keep(capability) {
			set[capability.Name] = true
		}
	}

	return set
}

// JSON is the registry as docs/protocol/capabilities.json holds it.
func JSON() []byte {
	raw, err := json.MarshalIndent(struct {
		Instances    []Instance   `json:"instances"`
		Capabilities []Capability `json:"capabilities"`
	}{Instances, Capabilities}, "", "  ")
	if err != nil {
		panic(err) // plain structs of strings, numbers and booleans always encode
	}

	return append(raw, '\n')
}
