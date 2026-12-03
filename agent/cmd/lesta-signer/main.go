// Command lesta-signer holds the only key that signs operations for nodes and signs for the panel
// over a unix socket. See internal/signer.
//
//	lesta-signer keygen [--key-dir DIR]        create the next key (staged unless it is the first), print ID:HEX
//	lesta-signer activate [--key-dir DIR] ID   make staged key ID the one the signer signs with
//	lesta-signer retire [--key-dir DIR] ID     delete key ID (never the last active one)
//	lesta-signer public-keys [--key-dir DIR]   print every key, staged ones too, as ID:HEX, one per line
//	lesta-signer serve --allow-uid UID [--allow-uid UID] [--socket PATH] [--socket-group NAME] [--key-dir DIR]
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
	"strconv"
	"syscall"

	"github.com/mikho/LESta/agent/internal/peercred"
	"github.com/mikho/LESta/agent/internal/signer"
)

const (
	defaultKeyDir      = "/etc/lesta-signer"
	defaultSocket      = "/run/lesta-signer/signer.sock"
	defaultSocketGroup = "lesta-signer-clients"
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
	default:
		usage()
	}

	if err != nil {
		fmt.Fprintln(os.Stderr, "lesta-signer:", err)
		os.Exit(1)
	}
}

func usage() {
	fmt.Fprintln(os.Stderr, "usage: lesta-signer keygen|activate|retire|public-keys|serve [options]")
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

func serve(args []string) error {
	flags := flag.NewFlagSet("serve", flag.ExitOnError)
	keyDir := flags.String("key-dir", defaultKeyDir, "directory holding the keys")
	socketPath := flags.String("socket", defaultSocket, "unix socket to listen on")
	socketGroup := flags.String("socket-group", defaultSocketGroup, "group that may connect to the socket")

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

	fmt.Fprintf(os.Stderr, "lesta-signer event=started keys=%d socket=%s\n", len(keys), *socketPath)

	server := &signer.Server{
		Signer:    &signer.Signer{Keys: keys},
		PanelUIDs: panelUIDs,
		PeerUID:   peercred.UID,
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
