package signer

import (
	"crypto"
	"crypto/ecdsa"
	"crypto/ed25519"
	"crypto/elliptic"
	"crypto/rand"
	"crypto/rsa"
	"crypto/sha256"
	"encoding/base64"
	"encoding/binary"
	"encoding/hex"
	"encoding/json"
	"os"
	"path/filepath"
	"strings"
	"sync"
	"testing"
	"time"
)

const testOrigin = "https://panel.example.test:8443"

// authenticator is a software passkey: it answers challenges the way a browser and an
// authenticator together do.
type authenticator struct {
	credentialID []byte
	algorithm    int
	sign         func(message []byte) []byte
	passkey      Passkey
	count        uint32
	// flags and rpID can be changed to build broken assertions.
	flags byte
	rpID  string
}

func newES256(t *testing.T, id byte) *authenticator {
	t.Helper()

	private, err := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	if err != nil {
		t.Fatal(err)
	}

	public, _ := private.PublicKey.Bytes()

	a := &authenticator{credentialID: []byte{id, id, id, id}, algorithm: AlgorithmES256, flags: 0x05, rpID: "panel.example.test"}
	a.sign = func(message []byte) []byte {
		digest := sha256.Sum256(message)
		signature, _ := ecdsa.SignASN1(rand.Reader, private, digest[:])

		return signature
	}
	a.passkey = Passkey{CredentialID: hex.EncodeToString(a.credentialID), Algorithm: AlgorithmES256, PublicKey: hex.EncodeToString(public)}

	return a
}

func (a *authenticator) assert(challenge string) Assertion {
	a.count++

	clientData := `{"type":"webauthn.get","challenge":"` + challenge + `","origin":"` + testOrigin + `","crossOrigin":false}`
	rpIDHash := sha256.Sum256([]byte(a.rpID))
	authenticatorData := append(rpIDHash[:], a.flags)
	authenticatorData = binary.BigEndian.AppendUint32(authenticatorData, a.count)
	clientDataHash := sha256.Sum256([]byte(clientData))

	return Assertion{
		CredentialID:      base64.RawURLEncoding.EncodeToString(a.credentialID),
		AuthenticatorData: base64.RawURLEncoding.EncodeToString(authenticatorData),
		ClientDataJSON:    base64.RawURLEncoding.EncodeToString([]byte(clientData)),
		Signature:         base64.RawURLEncoding.EncodeToString(a.sign(append(append([]byte{}, authenticatorData...), clientDataHash[:]...))),
	}
}

type confirmFixture struct {
	server *Server
	clock  *time.Time
	lines  []string
}

func newConfirmFixture(t *testing.T, listed ...*authenticator) *confirmFixture {
	t.Helper()

	store, err := LoadPasskeys(filepath.Join(t.TempDir(), "passkeys"))
	if err != nil {
		t.Fatal(err)
	}

	for _, a := range listed {
		if err := store.Add(a.passkey); err != nil {
			t.Fatal(err)
		}
	}

	clock := now
	f := &confirmFixture{clock: &clock}
	f.server = &Server{
		Signer:    testSigner(),
		PanelUIDs: []uint32{panelUID},
		Confirm:   &Confirmer{Passkeys: store, Origin: testOrigin, Now: func() time.Time { return *f.clock }},
		Log:       func(line string) { f.lines = append(f.lines, line) },
	}

	return f
}

func (f *confirmFixture) ask(t *testing.T, uid uint32, req Request) Response {
	t.Helper()

	raw, err := json.Marshal(req)
	if err != nil {
		t.Fatal(err)
	}

	return f.server.answer(raw, uid, uid != 0)
}

func (f *confirmFixture) challengeFor(t *testing.T, action Request) string {
	t.Helper()

	response := f.ask(t, panelUID, Request{Request: RequestChallenge, Action: &action})
	if response.Error != "" || len(response.Challenge) != 43 || response.RelyingPartyID != "panel.example.test" {
		t.Fatalf("challenge: %+v", response)
	}

	return response.Challenge
}

// sshOpen is an operation that needs a passkey.
func sshOpen() Request {
	req := request()
	req.Capability = "node.ssh-access.v1"
	req.Payload = json.RawMessage(`{"open":true}`)

	return req
}

func withAssertion(req Request, a Assertion) Request {
	req.Assertion = &a

	return req
}

func TestAConfirmedOperationIsSignedAndLogsThePasskey(t *testing.T) {
	passkey := newES256(t, 1)
	f := newConfirmFixture(t, passkey)

	challenge := f.challengeFor(t, sshOpen())
	response := f.ask(t, panelUID, withAssertion(sshOpen(), passkey.assert(challenge)))

	if response.Error != "" || response.SignedOperation == nil || response.ConfirmedBy != passkey.passkey.Name() {
		t.Fatalf("got %+v", response)
	}

	if last := f.lines[len(f.lines)-1]; !strings.Contains(last, "confirmed=passkey confirmed_by="+passkey.passkey.Name()) {
		t.Fatalf("log line %q", last)
	}

	if strings.Contains(strings.Join(f.lines, "\n"), challenge) {
		t.Fatal("a challenge was logged")
	}

	if stored, _ := f.server.Confirm.Passkeys.Lookup(passkey.credentialID); stored.SignCount != 1 {
		t.Fatalf("sign count %d, want 1", stored.SignCount)
	}
}

func TestEveryAlgorithmConfirms(t *testing.T) {
	ed := &authenticator{credentialID: []byte("ed"), algorithm: AlgorithmEdDSA, flags: 0x05, rpID: "panel.example.test"}
	edKey := ed25519.NewKeyFromSeed(make([]byte, 32))
	ed.sign = func(message []byte) []byte { return ed25519.Sign(edKey, message) }
	ed.passkey = Passkey{CredentialID: hex.EncodeToString(ed.credentialID), Algorithm: AlgorithmEdDSA, PublicKey: hex.EncodeToString(edKey.Public().(ed25519.PublicKey))}

	rs := &authenticator{credentialID: []byte("rs"), algorithm: AlgorithmRS256, flags: 0x05, rpID: "panel.example.test"}
	rsKey, err := rsa.GenerateKey(rand.Reader, 2048)
	if err != nil {
		t.Fatal(err)
	}

	rs.sign = func(message []byte) []byte {
		digest := sha256.Sum256(message)
		signature, _ := rsa.SignPKCS1v15(rand.Reader, rsKey, crypto.SHA256, digest[:])

		return signature
	}
	rs.passkey = Passkey{CredentialID: hex.EncodeToString(rs.credentialID), Algorithm: AlgorithmRS256, PublicKey: hex.EncodeToString(rsKey.N.Bytes()), Exponent: "010001"}

	for _, a := range []*authenticator{ed, rs} {
		f := newConfirmFixture(t, a)

		if response := f.ask(t, panelUID, withAssertion(sshOpen(), a.assert(f.challengeFor(t, sshOpen())))); response.Error != "" {
			t.Fatalf("algorithm %d: %+v", a.algorithm, response)
		}
	}
}

// Each check of the table fails on its own, always as confirmation_invalid, and changes nothing.
func TestEachConfirmationCheckFailsAlone(t *testing.T) {
	cases := map[string]struct {
		why    string
		break_ func(t *testing.T, f *confirmFixture, a *authenticator, challenge string) Request
	}{
		"oversized signature": {"too_large", func(t *testing.T, f *confirmFixture, a *authenticator, challenge string) Request {
			assertion := a.assert(challenge)
			assertion.Signature = base64.RawURLEncoding.EncodeToString(make([]byte, 1025))

			return withAssertion(sshOpen(), assertion)
		}},
		"empty credential": {"too_large", func(t *testing.T, f *confirmFixture, a *authenticator, challenge string) Request {
			assertion := a.assert(challenge)
			assertion.CredentialID = ""

			return withAssertion(sshOpen(), assertion)
		}},
		"other origin": {"client_data", func(t *testing.T, f *confirmFixture, a *authenticator, challenge string) Request {
			assertion := a.assert(challenge)
			clientData, _ := base64.RawURLEncoding.DecodeString(assertion.ClientDataJSON)
			assertion.ClientDataJSON = base64.RawURLEncoding.EncodeToString([]byte(strings.Replace(string(clientData), testOrigin, "https://evil.example.test:8443", 1)))

			return withAssertion(sshOpen(), assertion)
		}},
		"cross origin": {"client_data", func(t *testing.T, f *confirmFixture, a *authenticator, challenge string) Request {
			assertion := a.assert(challenge)
			clientData, _ := base64.RawURLEncoding.DecodeString(assertion.ClientDataJSON)
			assertion.ClientDataJSON = base64.RawURLEncoding.EncodeToString([]byte(strings.Replace(string(clientData), `"crossOrigin":false`, `"crossOrigin":true`, 1)))

			return withAssertion(sshOpen(), assertion)
		}},
		"unknown challenge": {"challenge", func(t *testing.T, f *confirmFixture, a *authenticator, _ string) Request {
			return withAssertion(sshOpen(), a.assert(strings.Repeat("A", 43)))
		}},
		"answer for another operation": {"challenge", func(t *testing.T, f *confirmFixture, a *authenticator, challenge string) Request {
			other := sshOpen()
			other.IdempotencyKey = "9a2b3c4d-5e6f-4a7b-8c9d-0e1f2a3b4c5d"

			return withAssertion(other, a.assert(challenge))
		}},
		"expired challenge": {"challenge", func(t *testing.T, f *confirmFixture, a *authenticator, challenge string) Request {
			*f.clock = f.clock.Add(ChallengeLifetime)

			return withAssertion(sshOpen(), a.assert(challenge))
		}},
		"passkey not on the list": {"unknown_passkey", func(t *testing.T, f *confirmFixture, _ *authenticator, challenge string) Request {
			return withAssertion(sshOpen(), newES256(t, 9).assert(challenge))
		}},
		"short authenticator data": {"authenticator_data", func(t *testing.T, f *confirmFixture, a *authenticator, challenge string) Request {
			assertion := a.assert(challenge)
			assertion.AuthenticatorData = base64.RawURLEncoding.EncodeToString(make([]byte, 36))

			return withAssertion(sshOpen(), assertion)
		}},
		"other relying party": {"relying_party", func(t *testing.T, f *confirmFixture, a *authenticator, challenge string) Request {
			a.rpID = "example.test"

			return withAssertion(sshOpen(), a.assert(challenge))
		}},
		"user not present": {"user_not_present", func(t *testing.T, f *confirmFixture, a *authenticator, challenge string) Request {
			a.flags = 0x04

			return withAssertion(sshOpen(), a.assert(challenge))
		}},
		"user not verified": {"user_not_verified", func(t *testing.T, f *confirmFixture, a *authenticator, challenge string) Request {
			a.flags = 0x01

			return withAssertion(sshOpen(), a.assert(challenge))
		}},
		"bad signature": {"signature", func(t *testing.T, f *confirmFixture, a *authenticator, challenge string) Request {
			assertion := a.assert(challenge)
			signature, _ := base64.RawURLEncoding.DecodeString(assertion.Signature)
			signature[len(signature)-1] ^= 1
			assertion.Signature = base64.RawURLEncoding.EncodeToString(signature)

			return withAssertion(sshOpen(), assertion)
		}},
		"counter not raised": {"counter", func(t *testing.T, f *confirmFixture, a *authenticator, challenge string) Request {
			if err := f.server.Confirm.Passkeys.SetSignCount(a.passkey.CredentialID, 5); err != nil {
				t.Fatal(err)
			}

			return withAssertion(sshOpen(), a.assert(challenge))
		}},
	}

	for name, tc := range cases {
		t.Run(name, func(t *testing.T) {
			passkey := newES256(t, 1)
			f := newConfirmFixture(t, passkey)
			challenge := f.challengeFor(t, sshOpen())

			response := f.ask(t, panelUID, tc.break_(t, f, passkey, challenge))
			if response.Error != "confirmation_invalid" || response.SignedOperation != nil {
				t.Fatalf("got %+v", response)
			}

			if !strings.Contains(strings.Join(f.lines, "\n"), "event=confirmation_refused why="+tc.why+" ") {
				t.Fatalf("no why=%s in %q", tc.why, f.lines)
			}
		})
	}
}

func TestTheSameAssertionConfirmsOnceEvenAtOnce(t *testing.T) {
	passkey := newES256(t, 1)
	f := newConfirmFixture(t, passkey)
	assertion := passkey.assert(f.challengeFor(t, sshOpen()))

	var (
		wg     sync.WaitGroup
		mu     sync.Mutex
		signed int
	)

	for range 8 {
		wg.Add(1)

		go func() {
			defer wg.Done()

			raw, _ := json.Marshal(withAssertion(sshOpen(), assertion))
			if response := f.server.answer(raw, panelUID, true); response.SignedOperation != nil {
				mu.Lock()
				signed++
				mu.Unlock()
			}
		}()
	}

	wg.Wait()

	if signed != 1 {
		t.Fatalf("signed %d times, want once", signed)
	}
}

func TestChallengesAreLimitedAndOnlyForWhatNeedsThem(t *testing.T) {
	f := newConfirmFixture(t, newES256(t, 1))

	for range MaxPendingChallenges {
		f.challengeFor(t, sshOpen())
	}

	if response := f.ask(t, panelUID, Request{Request: RequestChallenge, Action: new(sshOpen())}); response.Error != "too_many_challenges" {
		t.Fatalf("challenge %d: %+v", MaxPendingChallenges+1, response)
	}

	*f.clock = f.clock.Add(ChallengeLifetime)
	f.challengeFor(t, sshOpen())

	if response := f.ask(t, panelUID, Request{Request: RequestChallenge, Action: new(request())}); response.Error != "not_needed" {
		t.Fatalf("challenge for an operation that needs none: %+v", response)
	}

	broken := sshOpen()
	broken.Payload = json.RawMessage(`{"open":"yes"}`)

	if response := f.ask(t, panelUID, Request{Request: RequestChallenge, Action: &broken}); response.Error != "invalid_payload" {
		t.Fatalf("challenge for an operation the signer would refuse: %+v", response)
	}
}

func TestAnOperationThatNeedsAPasskeyIsRefusedWithoutOne(t *testing.T) {
	f := newConfirmFixture(t, newES256(t, 1))

	if response := f.ask(t, panelUID, sshOpen()); response.Error != "confirmation_required" {
		t.Fatalf("got %+v", response)
	}

	passkey := newES256(t, 1)
	f = newConfirmFixture(t, passkey)

	if response := f.ask(t, panelUID, withAssertion(request(), passkey.assert(strings.Repeat("A", 43)))); response.Error != "not_needed" {
		t.Fatalf("an assertion with an operation that needs none: %+v", response)
	}

	f.server.Confirm = nil

	if response := f.ask(t, panelUID, sshOpen()); response.Error != "confirmation_unavailable" {
		t.Fatalf("without an origin: %+v", response)
	}
}

func TestPasskeysAreAddedByRootOrByAListedPasskey(t *testing.T) {
	first := newES256(t, 1)
	second := newES256(t, 2)
	f := newConfirmFixture(t)

	add := Request{Request: RequestPasskeyAdd, Passkey: &first.passkey}
	if response := f.ask(t, 0, add); response.Error != "" || len(response.Passkeys) != 1 {
		t.Fatalf("root adding the first passkey: %+v", response)
	}

	// A new passkey cannot vouch for itself.
	addSecond := Request{Request: RequestPasskeyAdd, Passkey: &second.passkey}
	if response := f.ask(t, panelUID, withAssertion(addSecond, second.assert(f.challengeFor(t, addSecond)))); response.Error != "confirmation_invalid" {
		t.Fatalf("a passkey vouching for itself: %+v", response)
	}

	if response := f.ask(t, panelUID, addSecond); response.Error != "confirmation_required" {
		t.Fatalf("the panel adding without an assertion: %+v", response)
	}

	response := f.ask(t, panelUID, withAssertion(addSecond, first.assert(f.challengeFor(t, addSecond))))
	if response.Error != "" || len(response.Passkeys) != 2 || response.ConfirmedBy != first.passkey.Name() {
		t.Fatalf("a listed passkey adding another: %+v", response)
	}

	remove := Request{Request: RequestPasskeyRemove, CredentialName: first.passkey.Name()}
	if response := f.ask(t, panelUID, withAssertion(remove, second.assert(f.challengeFor(t, remove)))); response.Error != "" || len(response.Passkeys) != 1 {
		t.Fatalf("removing with a listed passkey: %+v", response)
	}

	if response := f.ask(t, 0, Request{Request: RequestPasskeyRemove, CredentialName: second.passkey.Name()}); response.Error != "" || len(response.Passkeys) != 0 {
		t.Fatalf("root removing: %+v", response)
	}

	// Root asking for an operation or a challenge gets nothing.
	if response := f.ask(t, 0, sshOpen()); response.Error != "not_allowed" {
		t.Fatalf("root asking for an operation: %+v", response)
	}

	if response := f.ask(t, 0, Request{Request: RequestChallenge, Action: new(sshOpen())}); response.Error != "not_allowed" {
		t.Fatalf("root asking for a challenge: %+v", response)
	}
}

func TestPasskeyFormsAreChecked(t *testing.T) {
	valid := newES256(t, 1).passkey

	cases := map[string]func(p *Passkey){
		"compressed point":    func(p *Passkey) { p.PublicKey = "02" + p.PublicKey[2:66] },
		"point off the curve": func(p *Passkey) { p.PublicKey = "04" + strings.Repeat("11", 64) },
		"short EdDSA key":     func(p *Passkey) { p.Algorithm, p.PublicKey = AlgorithmEdDSA, strings.Repeat("ab", 31) },
		"unknown algorithm":   func(p *Passkey) { p.Algorithm = -35 },
		"small RSA modulus": func(p *Passkey) {
			p.Algorithm, p.PublicKey, p.Exponent = AlgorithmRS256, "c1"+strings.Repeat("ab", 127), "010001"
		},
		"RSA leading zero": func(p *Passkey) {
			p.Algorithm, p.PublicKey, p.Exponent = AlgorithmRS256, "00"+strings.Repeat("ab", 256), "010001"
		},
		"exponent on ES256":    func(p *Passkey) { p.Exponent = "03" },
		"upper-case hex":       func(p *Passkey) { p.CredentialID = "AB" },
		"credential too large": func(p *Passkey) { p.CredentialID = strings.Repeat("ab", 1024) },
	}

	for name, change := range cases {
		p := valid
		change(&p)

		if err := p.Validate(); err == nil {
			t.Errorf("%s: accepted", name)
		}
	}
}

func TestThePasskeyFileMustBeWhatTheSignerWrites(t *testing.T) {
	path := filepath.Join(t.TempDir(), "passkeys")

	store, err := LoadPasskeys(path)
	if err != nil {
		t.Fatal(err)
	}

	if err := store.Add(newES256(t, 1).passkey); err != nil {
		t.Fatal(err)
	}

	if _, err := LoadPasskeys(path); err != nil {
		t.Fatalf("the signer's own file: %v", err)
	}

	raw, _ := os.ReadFile(path)

	for name, edited := range map[string]string{
		"reindented":    strings.ReplaceAll(string(raw), "  ", "\t"),
		"unknown field": strings.Replace(string(raw), `"algorithm"`, `"note": "x",`+"\n"+`      "algorithm"`, 1),
		"trailing data": string(raw) + "\n",
	} {
		if err := os.WriteFile(path, []byte(edited), 0o600); err != nil {
			t.Fatal(err)
		}

		if _, err := LoadPasskeys(path); err == nil {
			t.Errorf("%s: loaded", name)
		}
	}
}

func TestCheckOriginTakesOnlyAnHTTPSHost(t *testing.T) {
	for _, good := range []string{"https://panel.example.test", "https://panel.example.test:8443"} {
		if err := CheckOrigin(good); err != nil {
			t.Errorf("%s: %v", good, err)
		}
	}

	for _, bad := range []string{"http://panel.example.test", "https://Panel.example.test", "https://panel.example.test/", "https://panel.example.test/x", "panel.example.test", "https://"} {
		if err := CheckOrigin(bad); err == nil {
			t.Errorf("%s: accepted", bad)
		}
	}
}

// Audit A-05 (2026-12-17): {"open":true,"Open":false} was read as closing (no passkey) and signed in
// a canonical form the node read as opening. A case variant of a key is never signed without one.
func TestACaseVariantKeyNeverOpensSSHWithoutAPasskey(t *testing.T) {
	f := newConfirmFixture(t, newES256(t, 1))

	for _, payload := range []string{`{"open":true,"Open":false}`, `{"Open":true}`, `{"open":false,"OPEN":true}`} {
		req := sshOpen()
		req.Payload = json.RawMessage(payload)

		response := f.ask(t, panelUID, req)
		if response.Error != "confirmation_required" && response.Error != "invalid_payload" {
			t.Fatalf("%s: got %+v, want confirmation_required or invalid_payload", payload, response)
		}
	}
}
