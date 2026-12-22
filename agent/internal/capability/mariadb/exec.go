package mariadb

import (
	"bytes"
	"context"
	"fmt"
	"strings"
)

// runSQL executes script (one or more semicolon-terminated SQL statements)
// against the tenant MariaDB instance via a real mariadb CLI invocation,
// piped over stdin -- never via -e, keeping SQL text (including, for
// create/rotate, the password itself) out of `ps`. Returns stdout (tab-
// separated, header-free rows, per Config.baseArgs' own --batch
// --skip-column-names) on success.
//
// A non-nil error here always means the invocation itself failed (bad
// credentials, connection refused, a rejected DDL statement, a syntax
// error): a real, well-formed operational failure, not a "no verdict
// reached" condition. Every caller in this package turns it into
// protocol.StatusFailed via failed(), never lets it escape as a bare Go
// error.
func runSQL(ctx context.Context, cfg Config, script string) (string, error) {
	cmd := cfg.command(ctx, cfg.baseArgs()...)
	cmd.Stdin = strings.NewReader(script)

	var stdout, stderr bytes.Buffer
	cmd.Stdout = &stdout
	cmd.Stderr = &stderr

	if err := cmd.Run(); err != nil {
		return "", fmt.Errorf("%w: %s", err, strings.TrimSpace(stderr.String()))
	}

	return stdout.String(), nil
}

// grantHost is the literal host every GRANT/REVOKE/CREATE USER/ALTER USER/
// DROP USER statement in this package targets. Always '127.0.0.1', never
// 'localhost': MySQL/MariaDB specifically special-case the bare hostname
// "localhost" to mean "this connection arrived over a Unix domain socket",
// which never matches a real TCP connection from a hosting customer's own
// application, even one running on the very same host connecting to
// 127.0.0.1 -- so a grant written against 'localhost' would silently never
// apply to any real tenant connection at all.
const grantHost = "127.0.0.1"

// statsPrivileges is the fixed, least-privilege grant the statistics
// service's own read-only account receives on its one tenant schema: read
// access to base tables plus the views built on top of them, never anything
// that mutates data or schema. Per the Foundations decision log, this
// account exists specifically so statistics can read tenant-database state
// directly rather than through web logs alone.
const statsPrivileges = "SELECT, SHOW VIEW"

// grantScope is the GRANT target for databaseName's tables, `name`.*, with
// every underscore escaped. In a database-level grant MariaDB reads _ and %
// as wildcards, so a grant on lesta_5_a_b also covered lesta_5_axb, which the
// user could then create untracked. Names never contain %, backslash or a
// backtick (identifierPattern). CREATE and DROP DATABASE take the plain name.
func grantScope(databaseName string) string {
	return "`" + strings.ReplaceAll(databaseName, "_", `\_`) + "`.*"
}

// createDDL: CREATE DATABASE IF NOT EXISTS, CREATE OR REPLACE USER
// IDENTIFIED BY, GRANT ALL PRIVILEGES for the tenant's own account, then the
// identical CREATE OR REPLACE USER/GRANT pair for the companion read-only
// statistics account (statsPrivileges only, never ALL PRIVILEGES), FLUSH
// PRIVILEGES. Every identifier/password argument is pre-validated by
// ParsePayload against fixed charsets that can never contain a quote or
// backslash (identifierPattern, statsIdentifierPattern, passwordPattern), so
// direct interpolation here needs no SQL-string-escaping logic at all --
// that is the actual guarantee, not a convenience.
func createDDL(databaseName, databaseUser, password, statsUser, statsPassword string) string {
	return fmt.Sprintf(
		"CREATE DATABASE IF NOT EXISTS `%s`;\n"+
			"CREATE OR REPLACE USER '%s'@'%s' IDENTIFIED BY '%s';\n"+
			"GRANT ALL PRIVILEGES ON %s TO '%s'@'%s';\n"+
			"CREATE OR REPLACE USER '%s'@'%s' IDENTIFIED BY '%s';\n"+
			"GRANT %s ON %s TO '%s'@'%s';\n"+
			"FLUSH PRIVILEGES;\n",
		databaseName,
		databaseUser, grantHost, password,
		grantScope(databaseName), databaseUser, grantHost,
		statsUser, grantHost, statsPassword,
		statsPrivileges, grantScope(databaseName), statsUser, grantHost,
	)
}

// rotateDDL: ALTER USER ... IDENTIFIED BY for both the tenant's own account
// and the companion statistics account, never CREATE OR REPLACE USER. This
// is the single most important correctness detail in this whole capability.
// CREATE OR REPLACE USER is documented by MariaDB as drop-then-recreate:
// reusing it here for a password rotation would silently wipe every grant
// the create DDL above (or a later suspend/unsuspend) already established,
// either stripping an active tenant's access outright or -- worse --
// silently re-activating a currently-suspended one, since the freshly
// recreated user would carry no revoked state at all. ALTER USER changes
// only the credential and leaves every existing grant exactly as it was,
// composing correctly regardless of whether this database happens to be
// suspended or active at rotation time. Both credentials rotate together,
// lockstep, in the same operation: there is no independent rotation trigger
// for the statistics account today.
func rotateDDL(databaseUser, password, statsUser, statsPassword string) string {
	return fmt.Sprintf(
		"ALTER USER '%s'@'%s' IDENTIFIED BY '%s';\n"+
			"ALTER USER '%s'@'%s' IDENTIFIED BY '%s';\n"+
			"FLUSH PRIVILEGES;\n",
		databaseUser, grantHost, password,
		statsUser, grantHost, statsPassword,
	)
}

// suspendDDL: REVOKE ALL PRIVILEGES, GRANT OPTION FROM, for both the
// tenant's own account and the companion statistics account -- a suspended
// tenant database must not remain readable by the statistics service either
// -- then FLUSH PRIVILEGES. Idempotent: revoking from a user that already
// has nothing left to revoke does not error, since the user row itself is
// never dropped by this statement.
func suspendDDL(databaseUser, statsUser string) string {
	return fmt.Sprintf(
		"REVOKE ALL PRIVILEGES, GRANT OPTION FROM '%s'@'%s';\n"+
			"REVOKE ALL PRIVILEGES, GRANT OPTION FROM '%s'@'%s';\n"+
			"FLUSH PRIVILEGES;\n",
		databaseUser, grantHost,
		statsUser, grantHost,
	)
}

// unsuspendDDL: re-GRANT for both accounts, no IDENTIFIED BY at all --
// restores access without touching either credential. Every privilege is
// revoked first, so a grant written before grantScope escaped its name (and
// so covering more databases) does not survive beside the new one.
func unsuspendDDL(databaseName, databaseUser, statsUser string) string {
	return fmt.Sprintf(
		"REVOKE ALL PRIVILEGES, GRANT OPTION FROM '%s'@'%s';\n"+
			"REVOKE ALL PRIVILEGES, GRANT OPTION FROM '%s'@'%s';\n"+
			"GRANT ALL PRIVILEGES ON %s TO '%s'@'%s';\n"+
			"GRANT %s ON %s TO '%s'@'%s';\n"+
			"FLUSH PRIVILEGES;\n",
		databaseUser, grantHost,
		statsUser, grantHost,
		grantScope(databaseName), databaseUser, grantHost,
		statsPrivileges, grantScope(databaseName), statsUser, grantHost,
	)
}

// deleteDDL: DROP DATABASE IF EXISTS, DROP USER IF EXISTS for both the
// tenant's own account and the companion statistics account, FLUSH
// PRIVILEGES.
func deleteDDL(databaseName, databaseUser, statsUser string) string {
	return fmt.Sprintf(
		"DROP DATABASE IF EXISTS `%s`;\n"+
			"DROP USER IF EXISTS '%s'@'%s';\n"+
			"DROP USER IF EXISTS '%s'@'%s';\n"+
			"FLUSH PRIVILEGES;\n",
		databaseName,
		databaseUser, grantHost,
		statsUser, grantHost,
	)
}

// extraUsersCreateDDL creates each user (CREATE OR REPLACE USER IDENTIFIED
// BY) and, unless the database is suspended, grants its access level on the
// database. Every user passed must carry a password.
func extraUsersCreateDDL(databaseName string, users []User, suspended bool) string {
	var b strings.Builder
	for _, u := range users {
		fmt.Fprintf(&b, "CREATE OR REPLACE USER '%s'@'%s' IDENTIFIED BY '%s';\n", u.Name, grantHost, *u.Password)
		if !suspended {
			fmt.Fprintf(&b, "GRANT %s ON %s TO '%s'@'%s';\n", extraUserPrivileges[u.Access], grantScope(databaseName), u.Name, grantHost)
		}
	}

	return b.String()
}

// extraUserPasswordDDL changes one existing user's password with ALTER
// USER, never CREATE OR REPLACE, for rotateDDL's reason: its grants stay.
func extraUserPasswordDDL(u User) string {
	return fmt.Sprintf("ALTER USER '%s'@'%s' IDENTIFIED BY '%s';\n", u.Name, grantHost, *u.Password)
}

// extraUsersRevokeDDL takes every privilege from each user, keeping the
// user itself: suspending, or the first half of an access change.
func extraUsersRevokeDDL(users []User) string {
	var b strings.Builder
	for _, u := range users {
		fmt.Fprintf(&b, "REVOKE ALL PRIVILEGES, GRANT OPTION FROM '%s'@'%s';\n", u.Name, grantHost)
	}

	return b.String()
}

// extraUsersGrantDDL grants each user its access level on the database:
// unsuspending, or the second half of an access change.
func extraUsersGrantDDL(databaseName string, users []User) string {
	var b strings.Builder
	for _, u := range users {
		fmt.Fprintf(&b, "GRANT %s ON %s TO '%s'@'%s';\n", extraUserPrivileges[u.Access], grantScope(databaseName), u.Name, grantHost)
	}

	return b.String()
}

// extraUsersDropDDL drops each user.
func extraUsersDropDDL(users []User) string {
	var b strings.Builder
	for _, u := range users {
		fmt.Fprintf(&b, "DROP USER IF EXISTS '%s'@'%s';\n", u.Name, grantHost)
	}

	return b.String()
}
