// Package posixacl sets a POSIX access ACL on a directory, with the standard
// library only: the ACL is the system.posix_acl_access extended attribute in
// the kernel's own binary layout (linux/posix_acl_xattr.h). LESta uses it where
// owner, group and other bits cannot say who may enter a folder, such as an
// account's domains folder that the tenant and the web server must pass and
// every other tenant must not (audit A-02, 2026-12-17).
package posixacl

import (
	"encoding/binary"
	"sort"
)

// Permission bits of one ACL entry.
const (
	Read    uint16 = 4
	Write   uint16 = 2
	Execute uint16 = 1
)

const (
	xattrVersion = 2

	tagUserObj  uint16 = 0x01
	tagUser     uint16 = 0x02
	tagGroupObj uint16 = 0x04
	tagMask     uint16 = 0x10
	tagOther    uint16 = 0x20

	undefinedID uint32 = 0xffffffff
)

// UserEntry grants Perm to one uid.
type UserEntry struct {
	UID  uint32
	Perm uint16
}

// ACL is an access ACL with named users only. The mask is the union of the
// named users' and the owning group's permissions, so no entry is cut back.
type ACL struct {
	Owner uint16
	Group uint16
	Other uint16
	Users []UserEntry
}

// Encode returns the extended attribute value for a.
func (a ACL) Encode() []byte {
	users := append([]UserEntry(nil), a.Users...)
	sort.Slice(users, func(i, j int) bool { return users[i].UID < users[j].UID })

	mask := a.Group
	for _, u := range users {
		mask |= u.Perm
	}

	buf := make([]byte, 0, 4+8*(4+len(users)))
	buf = binary.LittleEndian.AppendUint32(buf, xattrVersion)

	entry := func(tag, perm uint16, id uint32) {
		buf = binary.LittleEndian.AppendUint16(buf, tag)
		buf = binary.LittleEndian.AppendUint16(buf, perm)
		buf = binary.LittleEndian.AppendUint32(buf, id)
	}

	entry(tagUserObj, a.Owner, undefinedID)
	for _, u := range users {
		entry(tagUser, u.Perm, u.UID)
	}
	entry(tagGroupObj, a.Group, undefinedID)
	if len(users) > 0 {
		entry(tagMask, mask, undefinedID)
	}
	entry(tagOther, a.Other, undefinedID)

	return buf
}
