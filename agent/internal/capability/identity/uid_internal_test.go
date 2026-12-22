package identity

import "testing"

// Audit A-15: an account's UID comes from its id, outside every range useradd
// allocates from, so it is never handed to another account.
func TestAccountUIDIsDerivedFromTheAccountID(t *testing.T) {
	for name, want := range map[string]int{"lesta-t1": 200001, "lesta-t42": 200042, "lesta-t999999": 1199999} {
		if got, ok := accountUID(name); !ok || got != want {
			t.Errorf("accountUID(%q) = %d, %v; want %d", name, got, ok, want)
		}
	}

	for _, name := range []string{"lesta-t0", "lesta-t042", "lesta-t99999999999", "www-data", "mikho"} {
		if uid, ok := accountUID(name); ok {
			t.Errorf("accountUID(%q) = %d, want none", name, uid)
		}
	}
}
