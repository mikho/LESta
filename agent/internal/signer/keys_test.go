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

	first, _, err := GenerateKey(dir)
	if err != nil || first != 1 {
		t.Fatalf("first key: %d, %v", first, err)
	}

	second, _, err := GenerateKey(dir)
	if err != nil || second != 2 {
		t.Fatalf("second key: %d, %v", second, err)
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
		if _, _, err := GenerateKey(dir); err != nil {
			t.Fatal(err)
		}
	}

	if _, _, err := GenerateKey(dir); err == nil {
		t.Fatal("created a fifth key")
	}
}

func TestLoadKeysRefusesLooseOrOddKeys(t *testing.T) {
	cases := map[string]func(t *testing.T, dir string){
		"no key": func(t *testing.T, dir string) {},
		"readable by the group": func(t *testing.T, dir string) {
			_, _, _ = GenerateKey(dir)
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
			_, _, _ = GenerateKey(dir)
			_ = os.Chmod(dir, 0o777)
		},
		"five keys": func(t *testing.T, dir string) {
			for range MaxKeys {
				_, _, _ = GenerateKey(dir)
			}

			_ = os.WriteFile(filepath.Join(dir, KeyFileName(9)), make([]byte, 32), 0o400)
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
