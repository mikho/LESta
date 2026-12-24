// Command lesta-signer holds the only key that signs operations for nodes and signs for the panel
// over a unix socket. See internal/signer.
//
//	lesta-signer keygen [--key-dir DIR]        create the next key (staged unless it is the first), print ID:HEX
//	lesta-signer activate [--key-dir DIR] ID   make staged key ID the one the signer signs with
//	lesta-signer retire [--key-dir DIR] ID     delete key ID (never the last active one)
//	lesta-signer public-keys [--key-dir DIR]   print every key, staged ones too, as ID:HEX, one per line
//	lesta-signer serve --allow-uid UID [--allow-uid UID] [--socket PATH] [--socket-group NAME] [--key-dir DIR]
//	                   [--origin https://HOST[:PORT]] [--passkeys FILE]
//	lesta-signer passkey [--socket PATH] add FILE      as root: put the passkey in FILE on the list
//	lesta-signer passkey [--socket PATH] remove NAME   as root: take passkey NAME off the list
//	lesta-signer passkey [--socket PATH] list          as root: print the list
//
// FILE is what "php artisan lesta:passkey:export" prints: credential_id=, algorithm=, public_key=
// and, for RS256, exponent= lines. Without --origin no destructive operation can be confirmed.
//
// The signer reads its keys when it starts: restart it after keygen, activate and retire.
package main

import (
	"context"
	"encoding/hex"
	"errors"
	"flag"
	"fmt"
	"net"
	"os"
	"os/signal"
	"os/user"
	"path/filepath"
	"runtime/debug"
	"strconv"
	"strings"
	"syscall"

	"github.com/mikho/LESta/agent/internal/peercred"
	"github.com/mikho/LESta/agent/internal/signer"
)

const (
	defaultKeyDir      = "/etc/lesta-signer"
	defaultSocket      = "/run/lesta-signer/signer.sock"
	defaultSocketGroup = "lesta-signer-clients"
	defaultPasskeys    = "/var/lib/lesta-signer/passkeys"
)

func main() {
	if len(os.Args) < 2 {
		usage()
	}

	var err error

	switch os.Args[1] {
	case "keygen":
		err = keygen(os.Args[2:])
	case "activate":
		err = changeKey(os.Args[2:], "activate", signer.ActivateKey)
	case "retire":
		err = changeKey(os.Args[2:], "retire", signer.RetireKey)
	case "public-keys":
		err = publicKeys(os.Args[2:])
	case "serve":
		err = serve(os.Args[2:])
	case "passkey":
		err = passkeyCommand(os.Args[2:])
	default:
		usage()
	}

	if err != nil {
		fmt.Fprintln(os.Stderr, "lesta-signer:", err)
		os.Exit(1)
	}
}

func usage() {
	fmt.Fprintln(os.Stderr, "usage: lesta-signer keygen|activate|retire|public-keys|serve|passkey [options]")
	os.Exit(2)
}

func keygen(args []string) error {
	flags := flag.NewFlagSet("keygen", flag.ExitOnError)
	keyDir := flags.String("key-dir", defaultKeyDir, "directory holding the keys")
	_ = flags.Parse(args)

	id, public, staged, err := signer.GenerateKey(*keyDir)
	if err != nil {
		return err
	}

	fmt.Printf("%d:%s\n", id, hex.EncodeToString(public))

	if staged {
		fmt.Fprintf(os.Stderr, "lesta-signer: key %d is staged: restart lesta-signer, send the keys to every node, then activate it\n", id)
	}

	return nil
}

// changeKey runs activate or retire on the key ID given as the one argument.
func changeKey(args []string, name string, change func(dir string, id int) error) error {
	flags := flag.NewFlagSet(name, flag.ExitOnError)
	keyDir := flags.String("key-dir", defaultKeyDir, "directory holding the keys")
	_ = flags.Parse(args)

	if flags.NArg() != 1 {
		return fmt.Errorf("%s takes one key ID", name)
	}

	id, err := strconv.Atoi(flags.Arg(0))
	if err != nil || id < 1 {
		return fmt.Errorf("%q is not a key ID", flags.Arg(0))
	}

	if err := change(*keyDir, id); err != nil {
		return err
	}

	fmt.Fprintf(os.Stderr, "lesta-signer: %sd key %d; restart lesta-signer to use the change\n", name, id)

	return nil
}

func publicKeys(args []string) error {
	flags := flag.NewFlagSet("public-keys", flag.ExitOnError)
	keyDir := flags.String("key-dir", defaultKeyDir, "directory holding the keys")
	_ = flags.Parse(args)

	keys, err := signer.LoadKeys(*keyDir)
	if err != nil {
		return err
	}

	for _, key := range (&signer.Signer{Keys: keys}).PublicKeys() {
		fmt.Printf("%d:%s\n", key.KeyID, key.PublicKey)
	}

	return nil
}

type uidList []uint32

func (l *uidList) String() string { return fmt.Sprint(*l) }

func (l *uidList) Set(value string) error {
	uid, err := strconv.ParseUint(value, 10, 32)
	if err != nil {
		return err
	}

	if uid == 0 {
		return errors.New("root may not be a panel user")
	}

	*l = append(*l, uint32(uid))

	return nil
}

// serveMemoryLimit is the Go heap's soft limit, below the unit's MemoryMax=64M, so the collector
// works harder before the kernel kills the signer (scan F51). GOMEMLIMIT overrides it.
const serveMemoryLimit = 48 << 20

func serve(args []string) error {
	if os.Getenv("GOMEMLIMIT") == "" {
		debug.SetMemoryLimit(serveMemoryLimit)
	}

	flags := flag.NewFlagSet("serve", flag.ExitOnError)
	keyDir := flags.String("key-dir", defaultKeyDir, "directory holding the keys")
	socketPath := flags.String("socket", defaultSocket, "unix socket to listen on")
	socketGroup := flags.String("socket-group", defaultSocketGroup, "group that may connect to the socket")

	origin := flags.String("origin", "", "the panel's origin, https://HOST or https://HOST:PORT; passkeys confirm for this host only")
	passkeysPath := flags.String("passkeys", defaultPasskeys, "file holding the passkeys that confirm destructive operations")

	var panelUIDs uidList

	flags.Var(&panelUIDs, "allow-uid", "a user that may ask for signatures (repeatable, not 0)")
	_ = flags.Parse(args)

	if os.Geteuid() == 0 {
		return errors.New("refusing to run as root; run as the lesta-signer user")
	}

	if len(panelUIDs) == 0 {
		return errors.New("at least one --allow-uid is required")
	}

	keys, err := signer.LoadKeys(*keyDir)
	if err != nil {
		return err
	}

	var confirmer *signer.Confirmer

	if *origin != "" {
		if err := signer.CheckOrigin(*origin); err != nil {
			return err
		}

		passkeys, err := signer.LoadPasskeys(*passkeysPath)
		if err != nil {
			return err
		}

		confirmer = &signer.Confirmer{Passkeys: passkeys, Origin: *origin}
	}

	group, err := user.LookupGroup(*socketGroup)
	if err != nil {
		return err
	}

	gid, _ := strconv.Atoi(group.Gid)

	listener, err := listen(*socketPath, gid)
	if err != nil {
		return err
	}

	ctx, stop := signal.NotifyContext(context.Background(), syscall.SIGTERM, syscall.SIGINT)
	defer stop()

	passkeyCount := 0
	if confirmer != nil {
		passkeyCount = len(confirmer.Passkeys.List())
	}

	fmt.Fprintf(os.Stderr, "lesta-signer event=started keys=%d passkeys=%d origin=%s socket=%s\n", len(keys), passkeyCount, valueOr(*origin, "-"), *socketPath)

	server := &signer.Server{
		Signer:    &signer.Signer{Keys: keys},
		PanelUIDs: panelUIDs,
		PeerUID:   peercred.UID,
		Confirm:   confirmer,
		Log:       func(line string) { fmt.Fprintln(os.Stderr, line) },
	}

	return server.Serve(ctx, listener)
}

// listen creates the socket mode 0660 in its group, in a directory of this user that no one else
// may write.
func listen(path string, gid int) (net.Listener, error) {
	dir := filepath.Dir(path)

	info, err := os.Lstat(dir)
	if err != nil {
		return nil, err
	}

	stat, ok := info.Sys().(*syscall.Stat_t)
	if !info.IsDir() || !ok || int(stat.Uid) != os.Geteuid() || info.Mode().Perm()&0o022 != 0 {
		return nil, fmt.Errorf("%s must be a directory of this user that no one else may write", dir)
	}

	if err := os.Remove(path); err != nil && !errors.Is(err, os.ErrNotExist) {
		return nil, err
	}

	old := syscall.Umask(0o117)
	listener, err := net.Listen("unix", path)
	syscall.Umask(old)

	if err != nil {
		return nil, err
	}

	if err := os.Chown(path, -1, gid); err != nil {
		_ = listener.Close()

		return nil, err
	}

	return listener, nil
}

func valueOr(value, fallback string) string {
	if value == "" {
		return fallback
	}

	return value
}

// passkeyCommand manages the passkey list through the running signer, as root.
func passkeyCommand(args []string) error {
	flags := flag.NewFlagSet("passkey", flag.ExitOnError)
	socketPath := flags.String("socket", defaultSocket, "the signer's unix socket")
	_ = flags.Parse(args)

	var req signer.Request

	switch {
	case flags.NArg() == 2 && flags.Arg(0) == "add":
		passkey, err := readPasskeyFile(flags.Arg(1))
		if err != nil {
			return err
		}

		req = signer.Request{Request: signer.RequestPasskeyAdd, Passkey: &passkey}
	case flags.NArg() == 2 && flags.Arg(0) == "remove":
		req = signer.Request{Request: signer.RequestPasskeyRemove, CredentialName: flags.Arg(1)}
	case flags.NArg() == 1 && flags.Arg(0) == "list":
		req = signer.Request{Request: signer.RequestPasskeys}
	default:
		return errors.New("usage: lesta-signer passkey [--socket PATH] add FILE | remove NAME | list")
	}

	response, err := signer.Call(*socketPath, req)
	if err != nil {
		return err
	}

	if response.Error != "" {
		return fmt.Errorf("%s: %s", response.Error, response.Message)
	}

	for _, p := range response.Passkeys {
		fmt.Printf("%s algorithm=%d sign_count=%d added_at=%s\n", p.Name, p.Algorithm, p.SignCount, p.AddedAt.Format("2006-01-02T15:04:05Z"))
	}

	return nil
}

// readPasskeyFile reads the key=value lines lesta:passkey:export prints.
func readPasskeyFile(path string) (signer.Passkey, error) {
	raw, err := os.ReadFile(path)
	if err != nil {
		return signer.Passkey{}, err
	}

	var passkey signer.Passkey

	seen := map[string]bool{}

	for _, line := range strings.Split(strings.TrimSpace(string(raw)), "\n") {
		key, value, ok := strings.Cut(strings.TrimSpace(line), "=")
		if !ok || seen[key] {
			return signer.Passkey{}, fmt.Errorf("%s: %q is not one key=value line", path, line)
		}

		seen[key] = true

		switch key {
		case "credential_id":
			passkey.CredentialID = value
		case "algorithm":
			if passkey.Algorithm, err = strconv.Atoi(value); err != nil {
				return signer.Passkey{}, fmt.Errorf("%s: algorithm %q", path, value)
			}
		case "public_key":
			passkey.PublicKey = value
		case "exponent":
			passkey.Exponent = value
		default:
			return signer.Passkey{}, fmt.Errorf("%s: unknown line %q", path, key)
		}
	}

	if err := passkey.Validate(); err != nil {
		return signer.Passkey{}, fmt.Errorf("%s: %w", path, err)
	}

	return passkey, nil
}
