package mail

import (
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"
)

// removeMaildir deletes one mailbox's mail, VmailRoot/<domain>/<localPart>,
// or with an empty localPart the whole domain's, VmailRoot/<domain>.
// Without a VmailRoot nothing is removed.
func (c *MailCapability) removeMaildir(domain, localPart string) error {
	return removeDomainData(c.cfg.VmailRoot, domain, localPart)
}

// removeSieveData deletes one mailbox's Sieve script and its compiled
// .svbin, or with an empty localPart the domain's whole SieveDir/<domain>.
// Without a SieveDir nothing is removed.
func (c *MailCapability) removeSieveData(domain, localPart string) error {
	if localPart == "" {
		return removeDomainData(c.cfg.SieveDir, domain, "")
	}

	if c.cfg.SieveDir == "" {
		return nil
	}

	if !domainPattern.MatchString(domain) || !localPartPattern.MatchString(localPart) {
		return fmt.Errorf("refusing to remove the Sieve script of %q@%q: not a valid address", localPart, domain)
	}

	root, err := os.OpenRoot(c.cfg.SieveDir)
	if errors.Is(err, fs.ErrNotExist) {
		return nil
	}
	if err != nil {
		return fmt.Errorf("opening %s: %w", c.cfg.SieveDir, err)
	}
	defer root.Close()

	if err := refuseLinkedDomain(root, domain); err != nil {
		if errors.Is(err, fs.ErrNotExist) {
			return nil
		}

		return err
	}

	for _, name := range []string{localPart + ".sieve", localPart + ".svbin"} {
		rel := filepath.Join(domain, name)
		if err := root.Remove(rel); err != nil && !errors.Is(err, fs.ErrNotExist) {
			return fmt.Errorf("removing %s: %w", rel, err)
		}
	}

	return nil
}

// removeDomainData deletes root/<domain>/<localPart>, or with an empty
// localPart root/<domain>. Both are re-validated against the payload
// patterns, and everything is resolved through an os.Root on root: vmail owns
// VmailRoot and can put a link in place of <domain>, so neither the domain
// folder nor the mailbox may be a link (scan F73), and nothing is ever
// removed outside root. Missing is not an error; with an empty root nothing
// is removed.
func removeDomainData(root, domain, localPart string) error {
	if root == "" {
		return nil
	}

	if !domainPattern.MatchString(domain) || (localPart != "" && !localPartPattern.MatchString(localPart)) {
		return fmt.Errorf("refusing to remove the data of %q@%q: not a valid address", localPart, domain)
	}

	dataRoot, err := os.OpenRoot(root)
	if errors.Is(err, fs.ErrNotExist) {
		return nil
	}
	if err != nil {
		return fmt.Errorf("opening %s: %w", root, err)
	}
	defer dataRoot.Close()

	if err := refuseLinkedDomain(dataRoot, domain); err != nil {
		if errors.Is(err, fs.ErrNotExist) {
			return nil
		}

		return err
	}

	rel := domain
	if localPart != "" {
		rel = filepath.Join(domain, localPart)
	}

	info, err := dataRoot.Lstat(rel)
	if errors.Is(err, fs.ErrNotExist) {
		return nil
	}
	if err != nil {
		return fmt.Errorf("checking %s: %w", rel, err)
	}
	if !info.IsDir() {
		return fmt.Errorf("refusing to remove %s: not a directory", rel)
	}

	if err := dataRoot.RemoveAll(rel); err != nil {
		return fmt.Errorf("removing %s: %w", rel, err)
	}

	return nil
}

// refuseLinkedDomain returns an error unless root's <domain> is a real
// directory, not a link; a missing one gives an fs.ErrNotExist error.
func refuseLinkedDomain(root *os.Root, domain string) error {
	info, err := root.Lstat(domain)
	if err != nil {
		return err
	}

	if !info.IsDir() {
		return fmt.Errorf("refusing to touch %s: not a directory", domain)
	}

	return nil
}

// removedMailboxes is the local parts previous had and current no longer has:
// mailboxes deleted from the domain. Taken from the previous generation, never
// from what is on disk, so a mailbox is only ever removed because the panel
// removed it.
func removedMailboxes(previous, current Payload) []string {
	kept := make(map[string]bool, len(current.Accounts))
	for _, account := range current.Accounts {
		kept[account.LocalPart] = true
	}

	var removed []string
	for _, account := range previous.Accounts {
		if !kept[account.LocalPart] {
			removed = append(removed, account.LocalPart)
		}
	}

	return removed
}
