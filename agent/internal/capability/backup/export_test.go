package backup

import (
	"context"
	"io"
)

// LoadDatabaseForTest exposes loadDatabase to the external test package, which owns the
// disposable MariaDB harness.
func LoadDatabaseForTest(ctx context.Context, cfg Config, socket, name string, sql io.Reader) error {
	return loadDatabase(ctx, cfg, socket, name, sql)
}

// EncryptLegacyForTest seals plaintext the way artifacts were sealed before streaming.
func EncryptLegacyForTest(hexKey string, plaintext []byte) ([]byte, error) {
	return encrypt(hexKey, plaintext)
}

// SetAccountNumberForTest gives username (a test user standing in for an account) the account
// id number, until the returned function is called.
func SetAccountNumberForTest(username, number string) (restore func()) {
	accountNumbersForTesting[username] = number

	return func() { delete(accountNumbersForTesting, username) }
}

// SetMaxArchiveEntriesForTest lowers the entry cap of an imported or restored account archive to
// n, until the returned function is called.
func SetMaxArchiveEntriesForTest(n int) (restore func()) {
	previous := maxArchiveEntries
	maxArchiveEntries = n

	return func() { maxArchiveEntries = previous }
}
