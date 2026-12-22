package backup_test

import (
	"os/user"

	"github.com/mikho/LESta/agent/internal/capability/backup"
	"github.com/mikho/LESta/agent/internal/validate"
)

// The tests run without root, as whatever user the build machine or CI uses, and own the files
// they create as that user and its primary group: let those stand in for an account's user here.
func init() {
	if current, err := user.Current(); err == nil {
		validate.AllowAccountUsernameForTesting(current.Username)
		// The harness's databases are lesta_1_<label>: the test user stands in for account 1.
		backup.SetAccountNumberForTest(current.Username, "1")

		if group, err := user.LookupGroupId(current.Gid); err == nil {
			validate.AllowAccountUsernameForTesting(group.Name)
		}
	}
}
