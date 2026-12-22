package posixacl

import (
	"bytes"
	"encoding/hex"
	"testing"
)

// The bytes setfacl writes for "u::rwx,u:33:--x,u:1001:r-x,g::r-x,m::r-x,o::---".
func TestEncodeMatchesTheKernelLayout(t *testing.T) {
	got := ACL{
		Owner: Read | Write | Execute,
		Group: Read | Execute,
		Users: []UserEntry{{UID: 1001, Perm: Read | Execute}, {UID: 33, Perm: Execute}},
	}.Encode()

	want, _ := hex.DecodeString("02000000" +
		"01000700ffffffff" +
		"0200010021000000" +
		"02000500e9030000" +
		"04000500ffffffff" +
		"10000500ffffffff" +
		"20000000ffffffff")

	if !bytes.Equal(got, want) {
		t.Fatalf("Encode() = %x, want %x", got, want)
	}
}

func TestEncodeWithoutNamedUsersHasNoMask(t *testing.T) {
	got := ACL{Owner: 7, Group: 5, Other: 0}.Encode()
	if len(got) != 4+3*8 {
		t.Fatalf("expected three entries and no mask, got %x", got)
	}
}
