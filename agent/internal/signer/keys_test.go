package signer

import (
	"os"
	"path/filepath"
	"testing"
)

func keyDir(t *testing.T) string {
	t.Helper()

	dir := filepath.Join(t.TempDir(), "keys")
	if err := os.Mkdir(dir, 0o700); err != nil {
		t.Fatal(err)
	}

	return dir
}

func TestGenerateAndLoadKeys(t *testing.T) {
	dir := keyDir(t)

	first, _, staged, err := GenerateKey(dir)
	if err != nil || first != 1 || staged {
		t.Fatalf("first key: %d staged=%v, %v", first, staged, err)
	}

	second, _, staged, err := GenerateKey(dir)
	if err != nil || second != 2 || !staged {
		t.Fatalf("second key: %d staged=%v, %v", second, staged, err)
	}

	info, err := os.Stat(filepath.Join(dir, KeyFileName(1)))
	if err != nil || info.Mode().Perm() != 0o400 {
		t.Fatalf("key file mode %v, %v", info.Mode(), err)
	}

	keys, err := LoadKeys(dir)
	if err != nil || len(keys) != 2 {
		t.Fatalf("load: %d keys, %v", len(keys), err)
	}

	published := (&Signer{Keys: keys}).PublicKeys()
	if len(published) != 2 || published[0].KeyID != 1 || len(published[0].PublicKey) != 64 {
		t.Fatalf("published %+v", published)
	}
}

func TestGenerateKeyStopsAtTheMostANodePins(t *testing.T) {
	dir := keyDir(t)

	for range MaxKeys {
		if _, _, _, err := GenerateKey(dir); err != nil {
			t.Fatal(err)
		}
	}

	if _, _, _, err := GenerateKey(dir); err == nil {
		t.Fatal("created a fifth key")
	}
}

func TestLoadKeysRefusesLooseOrOddKeys(t *testing.T) {
	cases := map[string]func(t *testing.T, dir string){
		"no key": func(t *testing.T, dir string) {},
		"readable by the group": func(t *testing.T, dir string) {
			_, _, _, _ = GenerateKey(dir)
			_ = os.Chmod(filepath.Join(dir, KeyFileName(1)), 0o440)
		},
		"wrong length": func(t *testing.T, dir string) {
			_ = os.WriteFile(filepath.Join(dir, KeyFileName(1)), []byte("short"), 0o400)
		},
		"symlink": func(t *testing.T, dir string) {
			target := filepath.Join(t.TempDir(), "seed")
			_ = os.WriteFile(target, make([]byte, 32), 0o400)
			_ = os.Symlink(target, filepath.Join(dir, KeyFileName(1)))
		},
		"directory writable by others": func(t *testing.T, dir string) {
			_, _, _, _ = GenerateKey(dir)
			_ = os.Chmod(dir, 0o777)
		},
		"five keys": func(t *testing.T, dir string) {
			for range MaxKeys {
				_, _, _, _ = GenerateKey(dir)
			}

			_ = os.WriteFile(filepath.Join(dir, KeyFileName(9)), make([]byte, 32), 0o400)
		},
		"only staged keys": func(t *testing.T, dir string) {
			_ = os.WriteFile(filepath.Join(dir, StagedKeyFileName(1)), make([]byte, 32), 0o400)
		},
		"one id staged and active": func(t *testing.T, dir string) {
			_, _, _, _ = GenerateKey(dir)
			_ = os.WriteFile(filepath.Join(dir, StagedKeyFileName(1)), make([]byte, 32), 0o400)
		},
	}

	for name, setup := range cases {
		t.Run(name, func(t *testing.T) {
			dir := keyDir(t)
			setup(t, dir)

			if _, err := LoadKeys(dir); err == nil {
				t.Fatal("loaded")
			}
		})
	}
}

// The rotation runbook: stage key 2 next to key 1, activate it, retire key 1. The signer signs with
// key 1 until key 2 is activated, and publishes both meanwhile.
func TestARotationStagesActivatesAndRetires(t *testing.T) {
	dir := keyDir(t)

	_, _, _, _ = GenerateKey(dir)
	_, _, _, _ = GenerateKey(dir)

	signingKey := func() int {
		t.Helper()

		keys, err := LoadKeys(dir)
		if err != nil {
			t.Fatal(err)
		}

		current, err := (&Signer{Keys: keys}).current()
		if err != nil {
			t.Fatal(err)
		}

		if published := (&Signer{Keys: keys}).PublicKeys(); len(published) != len(keys) {
			t.Fatalf("published %d of %d keys", len(published), len(keys))
		}

		return current.ID
	}

	if got := signingKey(); got != 1 {
		t.Fatalf("signs with key %d while key 2 is staged", got)
	}

	if err := RetireKey(dir, 1); err == nil {
		t.Fatal("retired the only active key")
	}

	if err := ActivateKey(dir, 1); err == nil {
		t.Fatal("activated a key that is not staged")
	}

	if err := ActivateKey(dir, 2); err != nil {
		t.Fatal(err)
	}

	if got := signingKey(); got != 2 {
		t.Fatalf("signs with key %d after activating key 2", got)
	}

	if err := RetireKey(dir, 1); err != nil {
		t.Fatal(err)
	}

	if err := RetireKey(dir, 2); err == nil {
		t.Fatal("retired the last active key")
	}

	if got := signingKey(); got != 2 {
		t.Fatalf("signs with key %d after retiring key 1", got)
	}

	// The next key is staged again, and a staged key can be dropped.
	if id, _, staged, err := GenerateKey(dir); err != nil || id != 3 || !staged {
		t.Fatalf("key 3: staged=%v, %v", staged, err)
	}

	if err := RetireKey(dir, 3); err != nil {
		t.Fatal(err)
	}

	// Nodes may pin key 3 already: the next key is 4, never another key 3.
	if id, _, _, err := GenerateKey(dir); err != nil || id != 4 {
		t.Fatalf("after retiring key 3 the next key is %d (%v), want 4", id, err)
	}

	if _, err := LoadKeys(dir); err != nil {
		t.Fatalf("the retired markers stop the signer: %v", err)
	}
}
