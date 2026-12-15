package mail

import "testing"

// A forward or catch-all address is written into an Exim redirect list, where a comma separates
// items and a colon, pipe or slash starts something other than an address.
func TestAForwardAddressIsOneAddressAndNothingElse(t *testing.T) {
	for address, want := range map[string]bool{
		"jane@example.com":                 true,
		"Jane.Doe+news@example.com":        true,
		"a@example.com,b@example.com":      false,
		":include:/etc/passwd@example.com": false,
		"|/bin/sh@example.com":             false,
		"/var/mail/x@example.com":          false,
		"jane@example.com\n":               false,
		"jane@EXAMPLE.com":                 false,
		"jane@example":                     false,
	} {
		if got := emailPattern.MatchString(address); got != want {
			t.Errorf("%q: got %v, want %v", address, got, want)
		}
	}
}
