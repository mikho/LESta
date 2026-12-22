<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Provisioner Driver
    |--------------------------------------------------------------------------
    |
    | The provisioner adapter used to apply provisioning operations against a
    | node. "fake" is a stateless, deterministic adapter used where no real
    | node is available. "daemon" is the real adapter: it leaves the operation
    | Dispatched for delivery to the owning node's agent daemon on its next
    | heartbeat, which applies it and reports the result back over
    | agent/v1/operation-results.
    |
    */

    'driver' => env('PROVISIONING_DRIVER', 'fake'),

    /*
    |--------------------------------------------------------------------------
    | DNS Name Servers
    |--------------------------------------------------------------------------
    |
    | The name servers every hosted zone names as its own (its apex NS set),
    | shown to customers as what to enter where they registered a domain. They
    | must match the agent's (agent/cmd/lesta-agent/main.go, bind9's
    | Nameservers), which renders them into each zone. Comma-separated.
    |
    */

    'dns_nameservers' => array_values(array_filter(array_map(
        fn (string $nameserver): string => rtrim(trim($nameserver), '.'),
        explode(',', (string) env('DNS_NAMESERVERS', 'ns1.lesta-hosting.example,ns2.lesta-hosting.example')),
    ))),

    /*
    |--------------------------------------------------------------------------
    | Dispatch Deadline
    |--------------------------------------------------------------------------
    |
    | Minutes from dispatch after which an operation is considered overdue.
    | Set once, at dispatch time, and never moved afterwards.
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Operation Signer
    |--------------------------------------------------------------------------
    |
    | Every operation a node runs is signed by lesta-signer
    | (.install/scripts/install-signer.sh), which listens on this socket.
    | "socket" talks to it; "fake" signs nothing a node would accept and is
    | for tests and a development panel without nodes.
    |
    */

    'signer' => [
        'driver' => env('OPERATION_SIGNER', 'socket'),
        'socket' => env('OPERATION_SIGNER_SOCKET', '/run/lesta-signer/signer.sock'),
    ],

    'dispatch_deadline_minutes' => (int) env('PROVISIONING_DISPATCH_DEADLINE_MINUTES', 5),

    /*
    |--------------------------------------------------------------------------
    | Heartbeat batch size
    |--------------------------------------------------------------------------
    |
    | How many operations one heartbeat hands a node. A full batch asks the node back in 10
    | seconds instead of 60, so a node takes about 150 a minute while it has a backlog.
    |
    */
    'heartbeat_batch_size' => (int) env('PROVISIONING_HEARTBEAT_BATCH_SIZE', 25),

    /*
    | Capabilities whose operations run longer than the dispatch deadline, in minutes: the node's
    | applier gives a backup or restore three hours (agent/cmd/lesta-agent/applier.go), and the
    | operation may wait a heartbeat or two first. A passkey-confirmed one gets this on top of the
    | confirmation deadline.
    */
    'capability_deadline_minutes' => [
        'backup.encrypted-artifacts.v1' => (int) env('PROVISIONING_BACKUP_DEADLINE_MINUTES', 200),
    ],

    /*
    | An operation the operation signer signs only with an administrator's passkey confirmation
    | (agent upgrade, service removal, opening ssh, operation key rotation, whole-node restore)
    | waits this long for it, and for its result, before it fails.
    */
    'confirmation_deadline_minutes' => (int) env('PROVISIONING_CONFIRMATION_DEADLINE_MINUTES', 30),

    /*
    | The signed agent release this panel serves to nodes it upgrades (built and signed with
    | .install/scripts/build-agent-release.sh and sign-agent-release.sh), and the release keys it is
    | checked against: the same file the node installer pins.
    */
    'agent_release' => [
        'dir' => base_path('agent/dist'),
        'keys' => base_path('.install/pins/release-keys'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Staleness Window
    |--------------------------------------------------------------------------
    |
    | Minutes a provisioning operation may remain "pending" before the
    | provisioning:dispatch-pending backstop command re-dispatches it.
    |
    */

    'stale_after_minutes' => (int) env('PROVISIONING_STALE_AFTER_MINUTES', 5),

    /*
    |--------------------------------------------------------------------------
    | Mail Domain Verification
    |--------------------------------------------------------------------------
    |
    | A mail domain is active on its node only after the account has shown it
    | controls the name: a TXT record the panel reads through this public
    | resolver (DNS over HTTPS, JSON form), never the host's own resolver. The
    | scheduler stops checking a domain after check_days; the owner's "Check
    | now" button still works.
    |
    */

    'domain_verification' => [
        'resolver' => env('DOMAIN_VERIFICATION_RESOLVER', 'https://cloudflare-dns.com/dns-query'),
        'check_days' => (int) env('DOMAIN_VERIFICATION_CHECK_DAYS', 30),
    ],

    /*
    |--------------------------------------------------------------------------
    | Reserved Domain Names
    |--------------------------------------------------------------------------
    |
    | Names no customer may add as a web domain, mail domain or DNS zone: the
    | two-label public suffixes customers here register under. Without them
    | one account adding "co.uk" would block every other name under it.
    | Comma-separated in RESERVED_DOMAIN_NAMES, which replaces the list.
    |
    */

    'reserved_domain_names' => array_values(array_filter(array_map(
        fn (string $name): string => strtolower(trim($name, " .\t")),
        explode(',', (string) env('RESERVED_DOMAIN_NAMES', 'co.uk,org.uk,me.uk,ltd.uk,plc.uk,net.uk,ac.uk,gov.uk,com.au,net.au,org.au,co.nz,net.nz,org.nz,co.za,com.br,com.mx,com.ar,com.tr,com.cn,com.hk,com.sg,com.tw,co.jp,ne.jp,or.jp,co.kr,co.in,net.in,org.in,co.il,com.pl,com.ua,co.at,or.at,com.es,com.pt')),
    ))),

    /*
    |--------------------------------------------------------------------------
    | Backup Storage On A Private Address
    |--------------------------------------------------------------------------
    |
    | An account's own storage for backup copies must be on a public address:
    | the form refuses a private one and so does the node when it connects.
    | Set this when your nodes allow it (the file
    | /etc/lesta/backup-allow-private-storage on the node), for a storage
    | service inside your own network; the form then accepts any address.
    |
    */

    'backup_storage_allows_private_addresses' => (bool) env('BACKUP_STORAGE_ALLOWS_PRIVATE_ADDRESSES', false),

];
