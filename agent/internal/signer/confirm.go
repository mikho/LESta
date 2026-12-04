package signer

import (
	"bytes"
	"crypto/rand"
	"crypto/sha256"
	"encoding/base64"
	"encoding/binary"
	"encoding/hex"
	"errors"
	"fmt"
	"io"
	"net/url"
	"strings"
	"sync"
	"time"

	"github.com/mikho/LESta/agent/internal/protocol"
)

const (
	// ConfirmActionTag and ConfirmChallengeTag start the hashes a confirmation is built from.
	ConfirmActionTag    = "lesta/confirm-action/v1"
	ConfirmChallengeTag = "lesta/confirm-challenge/v1"
	// ChallengeLifetime is how long a challenge can be answered.
	ChallengeLifetime = 2 * time.Minute
	// MaxPendingChallenges is how many challenges wait for an answer at once.
	MaxPendingChallenges = 64
	// maxAssertionPart bounds authenticator data, client data and signature; a credential ID is at
	// most 1023 bytes.
	maxAssertionPart   = 1024
	maxCredentialIDLen = 1023
)

// Assertion is a WebAuthn assertion as the browser returned it, each part base64url without
// padding.
type Assertion struct {
	CredentialID      string `json:"credential_id"`
	AuthenticatorData string `json:"authenticator_data"`
	ClientDataJSON    string `json:"client_data_json"`
	Signature         string `json:"signature"`
}

// ActionDigest is the hash a confirmation is bound to: SHA-256 of ConfirmActionTag, 0x00 and the
// canonical JSON of the request without its assertion.
func ActionDigest(req Request) ([32]byte, error) {
	req.Assertion = nil

	encoded, err := protocol.Canonical(req)
	if err != nil {
		return [32]byte{}, err
	}

	h := sha256.New()
	h.Write([]byte(ConfirmActionTag))
	h.Write([]byte{0})
	h.Write(encoded)

	var digest [32]byte
	copy(digest[:], h.Sum(nil))

	return digest, nil
}

type pendingChallenge struct {
	digest    [32]byte
	expiresAt time.Time
}

// Confirmer issues challenges for actions and checks the passkey assertions that answer them.
type Confirmer struct {
	Passkeys *PasskeyStore
	// Origin is the panel's origin (https://HOST or https://HOST:PORT, lower case); the relying party
	// ID is its host.
	Origin string
	// Now and Random default to the clock and crypto/rand; tests replace them.
	Now    func() time.Time
	Random io.Reader

	mu      sync.Mutex
	pending map[string]pendingChallenge
}

// CheckOrigin refuses an origin that is not https://HOST or https://HOST:PORT in lower case.
func CheckOrigin(origin string) error {
	u, err := url.Parse(origin)
	if err != nil || u.Scheme != "https" || u.Host == "" || u.Hostname() == "" || origin != "https://"+u.Host || origin != strings.ToLower(origin) {
		return fmt.Errorf("origin %q must be https://HOST or https://HOST:PORT in lower case", origin)
	}

	return nil
}

func (c *Confirmer) now() time.Time {
	if c.Now != nil {
		return c.Now()
	}

	return time.Now()
}

func (c *Confirmer) relyingPartyID() string {
	u, _ := url.Parse(c.Origin)

	return u.Hostname()
}

// Issue makes a challenge for digest: SHA-256 of ConfirmChallengeTag, 0x00, digest and 32 random
// bytes, base64url. It is kept in memory for ChallengeLifetime.
func (c *Confirmer) Issue(digest [32]byte) (string, time.Time, *Refusal) {
	var nonce [32]byte

	random := c.Random
	if random == nil {
		random = rand.Reader
	}

	if _, err := io.ReadFull(random, nonce[:]); err != nil {
		return "", time.Time{}, refuse("internal", "reading random bytes: %v", err)
	}

	h := sha256.New()
	h.Write([]byte(ConfirmChallengeTag))
	h.Write([]byte{0})
	h.Write(digest[:])
	h.Write(nonce[:])

	challenge := base64.RawURLEncoding.EncodeToString(h.Sum(nil))
	now := c.now()
	expiresAt := now.Add(ChallengeLifetime).UTC().Truncate(time.Millisecond)

	c.mu.Lock()
	defer c.mu.Unlock()

	if c.pending == nil {
		c.pending = map[string]pendingChallenge{}
	}

	for key, p := range c.pending {
		if !now.Before(p.expiresAt) {
			delete(c.pending, key)
		}
	}

	if len(c.pending) >= MaxPendingChallenges {
		return "", time.Time{}, refuse("too_many_challenges", "%d challenges are waiting for an answer", MaxPendingChallenges)
	}

	c.pending[challenge] = pendingChallenge{digest: digest, expiresAt: expiresAt}

	return challenge, expiresAt, nil
}

// invalid is the one refusal every failed confirmation gets; why is only logged.
func invalid(why string) *Refusal {
	return &Refusal{Code: "confirmation_invalid", Reason: why}
}

// Verify checks a that answers a challenge issued for digest and returns the passkey that
// confirmed. The challenge is used up only by the assertion that passes, and checks 3 to 8 run
// under one lock, so an assertion sent twice at once confirms once.
func (c *Confirmer) Verify(digest [32]byte, a Assertion) (Passkey, *Refusal) {
	credentialID, err1 := base64.RawURLEncoding.DecodeString(a.CredentialID)
	authenticatorData, err2 := base64.RawURLEncoding.DecodeString(a.AuthenticatorData)
	clientData, err3 := base64.RawURLEncoding.DecodeString(a.ClientDataJSON)
	signature, err4 := base64.RawURLEncoding.DecodeString(a.Signature)

	// 1. Sizes.
	if err := errors.Join(err1, err2, err3, err4); err != nil || len(credentialID) == 0 || len(credentialID) > maxCredentialIDLen ||
		len(authenticatorData) == 0 || len(authenticatorData) > maxAssertionPart || len(clientData) == 0 || len(clientData) > maxAssertionPart ||
		len(signature) == 0 || len(signature) > maxAssertionPart {
		return Passkey{}, invalid("too_large")
	}

	// 2. Client data, compared byte for byte.
	challenge, ok := c.clientDataChallenge(clientData)
	if !ok {
		return Passkey{}, invalid("client_data")
	}

	c.mu.Lock()
	defer c.mu.Unlock()

	// 3. The challenge was issued for this digest and is unused and unexpired.
	pending, ok := c.pending[challenge]
	if !ok || pending.digest != digest || !c.now().Before(pending.expiresAt) {
		return Passkey{}, invalid("challenge")
	}

	// 4. The passkey is on the list.
	passkey, ok := c.Passkeys.Lookup(credentialID)
	if !ok {
		return Passkey{}, invalid("unknown_passkey")
	}

	// 5. Authenticator data names this relying party.
	if len(authenticatorData) < 37 {
		return Passkey{}, invalid("authenticator_data")
	}

	rpIDHash := sha256.Sum256([]byte(c.relyingPartyID()))
	if !bytes.Equal(authenticatorData[:32], rpIDHash[:]) {
		return Passkey{}, invalid("relying_party")
	}

	// 6. User present and verified.
	flags := authenticatorData[32]
	if flags&0x01 == 0 {
		return Passkey{}, invalid("user_not_present")
	}

	if flags&0x04 == 0 {
		return Passkey{}, invalid("user_not_verified")
	}

	// 7. The signature over authenticator data and the hash of the client data.
	verify, err := passkey.verifier()
	if err != nil {
		return Passkey{}, invalid("signature")
	}

	clientDataHash := sha256.Sum256(clientData)
	message := append(append([]byte{}, authenticatorData...), clientDataHash[:]...)

	if !verify(message, signature) {
		return Passkey{}, invalid("signature")
	}

	// 8. The sign count went up, unless the authenticator keeps none; stored before answering.
	count := binary.BigEndian.Uint32(authenticatorData[33:37])
	if count != 0 || passkey.SignCount != 0 {
		if count <= passkey.SignCount {
			return Passkey{}, invalid("counter")
		}

		if err := c.Passkeys.SetSignCount(passkey.CredentialID, count); err != nil {
			return Passkey{}, refuse("internal", "storing the sign count: %v", err)
		}

		passkey.SignCount = count
	}

	delete(c.pending, challenge)

	return passkey, nil
}

// clientDataChallenge returns the challenge in clientData when clientData is exactly
// {"type":"webauthn.get","challenge":"<43 base64url characters>","origin":"<Origin>" followed by
// either } or ,"crossOrigin":false and then } or a comma.
func (c *Confirmer) clientDataChallenge(clientData []byte) (string, bool) {
	const head = `{"type":"webauthn.get","challenge":"`

	data := string(clientData)
	if !strings.HasPrefix(data, head) || len(data) < len(head)+43 {
		return "", false
	}

	challenge := data[len(head) : len(head)+43]
	for _, r := range challenge {
		if !(r >= 'A' && r <= 'Z' || r >= 'a' && r <= 'z' || r >= '0' && r <= '9' || r == '-' || r == '_') {
			return "", false
		}
	}

	prefix := head + challenge + `","origin":"` + c.Origin + `"`
	if !strings.HasPrefix(data, prefix) {
		return "", false
	}

	rest := data[len(prefix):]
	if rest == "}" {
		return challenge, true
	}

	rest, ok := strings.CutPrefix(rest, `,"crossOrigin":false`)
	if !ok || (rest != "}" && !strings.HasPrefix(rest, ",")) {
		return "", false
	}

	return challenge, true
}

// PasskeyInfo is a passkey as the signer lists it.
type PasskeyInfo struct {
	Name         string    `json:"name"`
	CredentialID string    `json:"credential_id"`
	Algorithm    int       `json:"algorithm"`
	SignCount    uint32    `json:"sign_count"`
	AddedAt      time.Time `json:"added_at"`
}

func passkeyInfos(list []Passkey) []PasskeyInfo {
	infos := make([]PasskeyInfo, 0, len(list))
	for _, p := range list {
		infos = append(infos, PasskeyInfo{Name: p.Name(), CredentialID: p.CredentialID, Algorithm: p.Algorithm, SignCount: p.SignCount, AddedAt: p.AddedAt})
	}

	return infos
}

// credentialName checks a passkey name: 32 lower-case hex characters.
func credentialName(name string) bool {
	raw, err := hex.DecodeString(name)

	return err == nil && len(raw) == 16 && name == strings.ToLower(name)
}
