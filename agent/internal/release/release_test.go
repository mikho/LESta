package release

import (
	"crypto/ed25519"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

type vectors struct {
	PublicKey string `json:"public_key"`
	Expect    struct {
		Component string `json:"component"`
		Version   string `json:"version"`
		Target    string `json:"target"`
		File      string `json:"file"`
	} `json:"expect"`
	Cases []struct {
		Name      string `json:"name"`
		Manifest  string `json:"manifest"`
		Signature string `json:"signature"`
		Valid     bool   `json:"valid"`
	} `json:"cases"`
}

func loadVectors(t *testing.T) (vectors, []ed25519.PublicKey, Expect) {
	t.Helper()

	raw, err := os.ReadFile(filepath.Join("..", "..", "..", "docs", "protocol", "release-manifest-vectors.json"))
	if err != nil {
		t.Fatal(err)
	}

	var v vectors
	if err := json.Unmarshal(raw, &v); err != nil {
		t.Fatal(err)
	}

	key, err := hex.DecodeString(v.PublicKey)
	if err != nil {
		t.Fatal(err)
	}

	return v, []ed25519.PublicKey{key}, Expect{Component: v.Expect.Component, Version: v.Expect.Version, Target: v.Expect.Target, File: v.Expect.File}
}

func TestTheSharedVectorsVerifyExactlyWhenTheyAreValid(t *testing.T) {
	v, pinned, want := loadVectors(t)

	if len(v.Cases) < 10 {
		t.Fatalf("only %d cases", len(v.Cases))
	}

	for _, c := range v.Cases {
		signature, err := base64.StdEncoding.DecodeString(c.Signature)
		if err != nil {
			t.Fatalf("%s: %v", c.Name, err)
		}

		_, err = Verify([]byte(c.Manifest), signature, pinned, want)
		if c.Valid && err != nil {
			t.Errorf("%s: refused: %v", c.Name, err)
		}

		if !c.Valid && err == nil {
			t.Errorf("%s: accepted", c.Name)
		}
	}
}

func validCase(t *testing.T) (string, []byte, []ed25519.PublicKey, Expect) {
	t.Helper()

	v, pinned, want := loadVectors(t)
	signature, _ := base64.StdEncoding.DecodeString(v.Cases[0].Signature)

	return v.Cases[0].Manifest, signature, pinned, want
}

func TestAManifestForAnotherVersionComponentTargetOrFileIsRefused(t *testing.T) {
	manifest, signature, pinned, want := validCase(t)

	for name, change := range map[string]func(*Expect){
		"version":   func(e *Expect) { e.Version = "1.0.102" },
		"component": func(e *Expect) { e.Component = "signer" },
		"target":    func(e *Expect) { e.Target = "linux-arm64" },
		"file":      func(e *Expect) { e.File = "lesta-signer-linux-amd64" },
	} {
		other := want
		change(&other)

		if _, err := Verify([]byte(manifest), signature, pinned, other); err == nil {
			t.Errorf("%s: accepted", name)
		}
	}
}

func TestAShortSignatureOrNoPinnedKeyIsRefused(t *testing.T) {
	manifest, signature, pinned, want := validCase(t)

	if _, err := Verify([]byte(manifest), signature[:63], pinned, want); err == nil {
		t.Error("63-byte signature accepted")
	}

	if _, err := Verify([]byte(manifest), signature, nil, want); err == nil {
		t.Error("accepted with no pinned key")
	}
}

func TestParseReadsEveryFieldAndEncodeWritesTheSameBytes(t *testing.T) {
	manifest, _, _, _ := validCase(t)

	m, err := Parse([]byte(manifest))
	if err != nil {
		t.Fatal(err)
	}

	if m.Size != 14055554 || m.Version != "1.0.101" || len(m.ReleaseKeys) != 2 || m.Commit != strings.Repeat("ab", 20) {
		t.Fatalf("parsed %+v", m)
	}

	if string(m.Encode()) != manifest {
		t.Fatal("Encode does not give the manifest back")
	}
}

func TestAManifestAbove4096BytesOrABinaryAbove64MiBIsRefused(t *testing.T) {
	manifest, _, _, _ := validCase(t)

	if _, err := Parse([]byte(strings.Repeat("x", MaxManifestBytes+1))); err == nil {
		t.Error("oversized manifest accepted")
	}

	if _, err := Parse([]byte(strings.Replace(manifest, "size=14055554", "size=67108865", 1))); err == nil {
		t.Error("size above 64 MiB accepted")
	}
}

func TestParseKeysAcceptsOneToFourDistinctLines(t *testing.T) {
	a, b := strings.Repeat("a", 64), strings.Repeat("b", 64)

	if keys, err := ParseKeys([]byte(a + "\n" + b + "\n")); err != nil || len(keys) != 2 {
		t.Fatalf("two keys: %v %d", err, len(keys))
	}

	for name, content := range map[string]string{
		"empty":         "",
		"no line feed":  a,
		"duplicate":     a + "\n" + a + "\n",
		"five":          strings.Repeat(a[:63]+"1\n", 1) + strings.Repeat("c", 64) + "\n" + strings.Repeat("d", 64) + "\n" + strings.Repeat("e", 64) + "\n" + strings.Repeat("f", 64) + "\n",
		"uppercase":     strings.Repeat("A", 64) + "\n",
		"blank line":    a + "\n\n",
		"carriage ret.": a + "\r\n",
	} {
		if _, err := ParseKeys([]byte(content)); err == nil {
			t.Errorf("%s: accepted", name)
		}
	}

	if string(EncodeKeys([]string{a, b})) != a+"\n"+b+"\n" {
		t.Error("EncodeKeys")
	}
}

func TestLoadKeysWithoutAFileIsErrNoKeys(t *testing.T) {
	if _, err := LoadKeys(filepath.Join(t.TempDir(), "release-keys")); err != ErrNoKeys {
		t.Fatalf("got %v", err)
	}
}
