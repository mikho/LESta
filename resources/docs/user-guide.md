# LESta User Guide

This guide is for a hosting customer — someone with a real account on LESta, either as its **owner** or as a **member**.

**Note before anything else:** you cannot sign yourself up. There is no public registration — an administrator (or, later, a reseller) creates your account and login for you and emails you a link to set your own password the first time. If you don't have a login yet, ask your administrator.

---

## Chapter 1: Getting started

- **Log in** at the site's login page with the email and password your administrator gave you (or the password you set via the emailed link).
- **Dashboard** (the page you land on after logging in) starts by saying whether your hosting is in order: "Everything is up to date on the server", how many changes are still being applied, or a list of anything the server could not apply, each with the reason and a link to the page where you can fix it. Below that are your plan, your usage and how many websites, DNS zones, mail domains, mailboxes, databases and cron jobs you have, each linking to its list. A new, empty account gets a short **Get started** path instead. If your account is suspended, the dashboard says so and what it means.
- **Sidebar.** Under the menu, a small panel shows your account and plan, your main domain and your previous sign-in, on every page. It hides when the sidebar is collapsed to icons.
- **Tools** (in the sidebar, under Dashboard) gathers shortcuts: Files, Logs and Settings for your first eight websites, then Mail, Databases (with Adminer), Backups, Usage, Security, a download of your data, and the documentation. Staff also get an Administration section with Customer accounts, Packages, Nodes, Node backups, Roles and the audit log, according to what they may use.
- **Lists and status.** Every list (Domains, DNS, Mail, Databases, Cron jobs) works the same way: click a name or **Manage** to open it; the **⋯** button next to it holds the rest (such as Files, Suspend and Delete). The **Status** column stays quiet while all is well and shows **In progress** while the server applies a change, or **Failed** with the server's reason. Lists and pages update by themselves while a change is in progress. Each resource's own page starts with the same status in a sentence.
- If you belong to more than one account, **Your accounts** in the sidebar (`/accounts/mine`) lists all of them; each row links to that account's own page. The dashboard itself only ever shows your _first_ account if you have several — there is no account switcher yet, so if you manage more than one, use "Your accounts" to get to the others.

---

## Chapter 2: Your account

Click through from "Your accounts," or from the dashboard, to reach your account's own page.

- **View**: name, package, suspension status, resource counts, and the list of people (members) on the account.
- **Update** name, contact email, or package — available to the account **owner** only. A **member** sees a plain, read-only summary instead of the edit form, so there's nothing to click that wouldn't work.
- **Suspend / Unsuspend your own account**, and **Delete it**: also owner-only. Suspending cascades to every web domain, DNS zone, mail domain, tenant database, and cron job you have. Deleting removes everything permanently: the domains, mailboxes, databases and cron jobs, and on the server your website files, your SFTP key and every backup of the account. Download a backup first (Chapter 8) if you might want anything back.
- **Invite or remove a member**: an owner invites another person to the account (name, email, and role, member or owner) right from this page. The person gets a mail with a link that works once, for 7 days. Nobody is added until they accept it: signed in with that address, or by choosing a password if the address has no login yet. Invitations that are not accepted yet are listed under the members, each with **Withdraw**; inviting the same address again replaces the earlier link. The page answers the same whatever the address is, so an invitation tells nothing about who has a login here. An owner can also remove a member. Removing a member switches off any webhooks they created on the account, so events stop going to an address that person chose (an owner can switch one back on with **Send a test**, or add their own, in `Settings → Webhooks`).
- **Leave an account**: **Leave this account** under the members removes your own membership. The last owner cannot leave.
- **Files**: only an owner opens a site's file manager. A member can read the site's logs but not its files, which hold things like database passwords.

**Note:** if your account is managed by a reseller, you won't see that relationship reflected here in any special way — reseller access is invisible from the account's own page; it just means the reseller's own users can manage it too, the same as if they were a direct owner.

---

## Chapter 3: Web domains

`Domains` in the sidebar (`/domains`).

- **Add domain**: the domain name, optional other addresses for the same site (one per line, such as the www address), **HTTPS** (automatic, with a free Let's Encrypt certificate, is chosen for you when the server offers it; or your own certificate; or off) and **PHP** (the newest version is chosen when the server offers PHP; pick "No PHP" for plain HTML files). **Advanced** holds the web server (nginx, or Apache where offered) and the template.
- **A name that is already used**: a domain name, and every name under it, belongs to the first account that adds it here, as a website, another address of one, a mail domain or a DNS zone. If the panel says a name is, or lies under, a domain another account already uses, and the domain is yours, contact support. A public suffix such as `co.uk` is not a domain of its own and cannot be added; a name under it can.
- **PHP and `.htaccess`**: your site's PHP keeps uploads and temp files in the site's own `tmp` folder (beside its web root), not in the server's `/tmp`. Set PHP options in a `.user.ini` file in your site's folder. On an Apache site, `.htaccess` may hold rewrites, redirects, error pages, headers, types, password protection and environment variables; `SetHandler`, `AddHandler`, `Action` and `php_value` lines answer an error 500 and must be removed.
- **The domain's page** (click its name or **Manage**) groups its settings into Site, HTTPS, Protection (hotlink protection and the web application firewall; fine-tuning is folded away) and Advanced, followed by Redirects, Password-protected folders, SFTP access and, last, Suspend or delete. **This domain here** shows whether the same domain also has a DNS zone and mail on the server, with a link to each or to add it.
- **Shortcuts on each row**: beside **Manage**, icons open the site in a new tab, its **Files** and its **Logs and traffic**. On a phone they are in the row's **⋯** menu instead.
- **Suspend / Unsuspend**: takes the site offline/back online without deleting it.
- **Delete**: removes it permanently, and with it the site's files and logs on the server. Take a backup first (Chapter 8) if you might want them back.

On a domain's own page you also find:

- **Files**: a file manager in the browser (from the Domains list, or the domain's page): browse, upload, edit, rename and delete the site's files. Every change is made on the server as your account's own user, so nothing can reach outside your own site.
- **SFTP access**: paste your SSH public key to upload files with any SFTP client. You are kept inside your own account's folder; there is no shell.
- **Redirects**: send a path, or everything under a path, to another path or address, permanently (301) or temporarily (302). Up to 100 per domain.
- **Password-protected folders**: ask for a username and password before a folder of the site is shown, with as many logins per folder as you need.
- **Hotlink protection**: stop other sites from showing your images; an allow list lets chosen partner sites through.
- **Web application firewall** (nginx sites): **Off**, **Detect** (log what would be blocked, block nothing) or **Block**. A **preset** for WordPress, Drupal, Nextcloud, DokuWiki or XenForo avoids false alarms from that application's normal requests. Start with Detect and look at the logs before switching to Block. One limit of Detect: requests for pages that do not exist (what scanners mostly send) are not logged there, because the error page takes over before the firewall's record is written; Block refuses and logs them.
- **Logs and traffic**: requests by status and by hour, top pages, missing pages (404), referrers, browsers and visitors from the recent access log, the last lines of the access and error logs, a download of the recent log, and 30 days of requests and bandwidth.

**IP access rules** (`IP access rules` on the Domains page, `/ip-rules`): allow or deny addresses and ranges for every site of your account. An allow is an exception to a wider deny; to let only some addresses in, add them as allows and deny `0.0.0.0/0` and `::/0`.

---

## Chapter 4: DNS

`DNS` in the sidebar (`/dns`). DNS is organized as **zones** (one per domain) containing **records**.

- **Add zone**: domain name and TTL (how long resolvers should cache answers, in seconds).
- A zone's page shows the **Name servers** to enter where you registered the domain, so the world asks this server about it.
- Inside a zone's page, **Add record**: name (e.g. `www`, or `@` for the domain itself), type (A, AAAA, NS, CNAME, MX, TXT, SRV, PTR, or CAA — a priority field appears for MX/SRV), and value. Records can be individually edited, suspended/unsuspended, or deleted without touching the rest of the zone.
- The zone itself can also be suspended/unsuspended (stops/resumes DNS answering for the whole domain) or deleted (removes it and every record in it).

---

## Chapter 5: Mail

`Mail` in the sidebar (`/mail`). Mail is organized as **domains** containing **mailboxes**, the same shape as DNS.

- **Add domain**: the domain name, a **catch-all email** (optional — where mail to unrecognized addresses at this domain goes), and three toggles: scan incoming mail for viruses, scan for spam (both on by default, where your server has the scanner; otherwise the page says it is not installed on this server, and the list shows **Not available**), and sign outgoing mail with DKIM (off by default — turning it on starts real key generation, and the key rotates automatically on a schedule you don't need to manage).
- **Show that the domain is yours.** A new mail domain starts as **Waiting for DNS record**, and mail for it is off. Its page shows one DNS record of type TXT, with a name that starts with `_lesta-verify.` and a value that starts with `lesta-verify=`. Add that record where the domain's DNS is managed (here under DNS, if the zone is hosted here, or at your registrar). The panel looks for it every five minutes for 30 days, and **Check now** looks at once; a new record can take a while to show. When it is found the domain becomes **Verified**, mail is switched on, and you can remove the record. You can add mailboxes while you wait. You are not asked when your website for that domain, or for a parent of it, already has a Let's Encrypt certificate here. If you cannot add the record, ask your provider to approve the domain.
- Inside a domain's edit page, **Add mailbox**: a name (the part before the `@`), optional quota in MB, optional forwarding address, a "forward only, don't keep a copy" toggle, and an autoreply toggle with its own message.
    - **Read this before adding a mailbox:** the mailbox's password is generated automatically and shown to you **exactly once**, in a dialog, right after you create it (or after you rotate it). It cannot be recovered afterward — if you close the dialog without copying it, use **New password** (under **⋯** next to the mailbox) to get a new one.
- Each mailbox can be edited (quota, forwarding, autoreply — not its name), have its password rotated, suspended/unsuspended, or deleted, all from the same page. Deleting a mailbox deletes its mail on the server too.
- **Spam settings per mailbox** (in the mailbox's Edit dialog, when the domain has antispam on): **Move spam to the Junk folder** never, only for obvious spam, for likely spam (the default) or for anything suspicious; **Always accept from**, addresses or domains whose mail is never moved to Junk; and **Block**, addresses or domains whose mail is deleted without being delivered (the block list works even when the domain's antispam is off). One entry per line. Mail moved to Junk is not forwarded and gets no autoreply. Overwhelming spam (a score of 15 or more) is still refused for every mailbox before it arrives. The lists match the From address people see, which a spammer can fake, so keep the allow list to senders you need.
- The domain itself can be suspended/unsuspended (stops/resumes all mail for every mailbox on it) or deleted (removes it and every mailbox in it, with all their mail).
- **Mailing lists** (`Lists` on a mail domain): a list address that sends each message on to its members, open to anyone or to members only, with an owner address, a subject prefix and an optional reply-to.
- **Webmail**: read and send mail in the browser. Open it from the mail pages; it signs you in to the mailbox without asking for the password again.

---

## Chapter 6: Databases

`Databases` in the sidebar (`/tenant-databases`).

- **Add database**: just a label (lowercase letters, digits, and underscores, starting with a letter — this is used to build the real database name and **cannot be changed later**). This creates a real MariaDB database plus a matching database user.
- The database's password is shown once, the same one-time-reveal rule as mailbox passwords (Chapter 5) — copy it immediately, or use **New password** on its page later if you missed it.
- **Open Adminer** on a database's page opens Adminer, a database tool in the browser, already signed in to that database, in a new tab.
- **Extra users**: on a database's page you can add up to 20 more users, for another application or a person. Each is named after the database plus a short label you choose (lowercase letters and digits, starting with a letter, for example `report`), and has either **Full access** (the same as the database's own user) or **Read only** (it can read tables and views, never change them). You can change a user's access at any time; the change applies straight away. A new user's password is shown once, like the database's own; **New password** gives it another, and **Remove** takes the user away without touching the data.
- **Remote access**: an extra user can also connect from other computers, for example a reporting tool or your own workstation. Under **Remote access**, list the IP addresses it may connect from, one per line (up to 20, single addresses only, no ranges). Those connections go to the server's hostname on port 3307 and must use TLS; the page shows the exact address. Only the addresses you list can reach the database from outside, and only as that user. Leave the list empty to allow local connections only. While no user on the server has remote access, the database server does not listen for outside connections at all; the first address added anywhere on the server, and the last one removed, restart it, which interrupts open database connections for a second or two. Remote access needs a certificate for the server's hostname; if the page says it is not available, ask your provider. The database's own user always stays local.
- Suspend/unsuspend (blocks/restores access for the database's own user and every extra user) or delete (removes the database and all its users permanently) from the same page.

---

## Chapter 7: Cron jobs

`Cron jobs` in the sidebar (`/cron-jobs`).

- **Add cron job**: pick when it runs (every 5 minutes, every hour, every day, every week, every month, or **Custom** for the five standard cron fields) and the command. The page says in words when the job will run, for example "Daily at 03:30".
- Your job runs as your account's own system user on the node, never as root and never as another account. It can reach your own files and nothing else on the server.
- Open a job (its command, or **Manage**) to change it, see its recent runs, or suspend or delete it; suspend and delete are also under **⋯** in the list.

---

## Chapter 8: Backups

`Backups` in the sidebar, under Your account. A backup is a snapshot of your **website files**, **databases** and **mailboxes** (choose which), kept encrypted on the server.

- **Back up now**: pick what to include and, optionally, a name. It takes a few minutes for a large account.
- **Automatic backups**: daily or weekly, with the parts you choose. They run at night (between 01:00 and 04:00 UTC). The latest seven automatic backups are kept; older ones are removed.
- **Restore this backup**: choose which parts to put back. A backup of the current data is taken first, automatically, so a restore can itself be undone.
- **Download**: prepares a copy you can download for an hour (a large backup takes a few minutes to prepare).
- **Copy to your own storage**: send a backup to S3-compatible storage of your own (endpoint, region, bucket and keys, saved once). Copies there are yours; LESta never deletes them.
- **Restore from a copy**: import a downloaded backup (**A file from this computer**) or one from your own storage, then restore it like any other.

Manual backups keep the latest five, imported ones three.

---

## Chapter 9: Usage & statistics

`Usage` in the sidebar (`/usage`). Shows your own resource usage: raw daily snapshots for the last 90 days (per web domain, mailbox, and database), plus monthly rollups kept indefinitely once the raw data ages out.

If your account hasn't been fully set up yet, this page (like Domains, DNS, Mail, Databases, and Cron jobs) simply says there's no hosting account yet, rather than showing an error — ask your administrator to finish setting things up.

---

## Chapter 10: Personal settings

Separate from your hosting account — these control your own login, not anything you host.

- **Profile** (`/settings/profile`): your name and email. A new email address needs your password, and it becomes yours only when you open the link we mail to it (within 60 minutes, while signed in); until then the old address stays. Also here: and **Download my data** (a JSON file with the personal data we hold about you, asks for your password again), and a way to delete your own login entirely (not your hosting account — ask your administrator if you actually want the account gone, see Chapter 2). The only owner of an account cannot delete their login until another owner exists, and the last full administrator cannot either.
- **Security** (`/settings/security`): change your password, turn on two-factor authentication (with recovery codes), and register passkeys. You get a mail when your password, your address, your two-factor setting or a passkey changes, with the time and the address it came from; when you change your email address the mail goes to the old one. If you get one you did not expect, sign in yourself (do not follow a link in a mail), change your password and contact your provider. The page asks for your password again after 15 minutes. **Sessions** lists where you are signed in, with **Sign out everywhere else**. Resetting a forgotten password also removes your API tokens; create new ones afterwards. Changing your password signs you out of every other browser and device (the one you changed it in stays signed in), and so does resetting it from the emailed link.
- **Appearance**: light/dark/system theme. The choice is remembered only if you accepted preference cookies in the banner; if you declined, it resets when you close the browser.
- **What is kept, and for how long**: when a hosting account is deleted, the logins of members who have no other account here are deleted with it. A file you open in the file manager and log lines you view are kept by the panel for 24 hours, then cleared. The output of cron jobs is kept for 30 days. The privacy page lists the times that apply on this panel.
- **Privacy, terms and cookies** (`/privacy`, `/terms`, `/cookies`): public pages, linked from every page footer. The cookie page lets you change your cookie choice, and the privacy page explains what is stored and how to ask for deletion or access.
- **API tokens** (`/settings/api-tokens`, account owners only): tokens that let your own scripts use the LESta API. See the **API Guide**.
- **Webhooks** (`/settings/webhooks`, account owners only): an address of yours that LESta calls when a change finishes on the server (applied or failed), when a backup is ready or failed, and when a restore finishes. The address must be HTTPS and public. When you add one, its **signing secret** is shown once: your receiver uses it to check each call came from LESta (the API Guide shows how). Each webhook lists its last deliveries, whether they arrived and what your receiver answered. **Send a test** sends a harmless `ping`. A delivery that fails is tried again for about a day; a webhook whose deliveries keep failing switches itself off, and sending a test switches it back on.

---

## Chapter 11: The audit log

`Audit log` in the sidebar (`/audit-log`). Every change to your account, newest first: what was done (for example `web_domain.created`), to what, by whom, and how: **Panel**, **API token** (with the token's name, or "revoked" once it is gone), or **Platform** (something automatic, such as a scheduled backup or a node reporting back). Every member of an account sees its log. When LESta's own staff did something (for example suspended the account), the log says "Platform administrator" rather than a name. Events are kept for two years unless your provider has set another time; the privacy page shows the time that applies.

Filter by account (if you are in more than one), by the start of the action (`web_domain.` for everything about web domains), and by how it was made. The log cannot be edited; each entry is chained to the one before it, so a change to an old entry would show.

---

## Chapter 12: If a LESta administrator is helping you

If you contact support about a problem with your account, an administrator may briefly sign in as you to see exactly what you're seeing, with your permission, to diagnose it faster. When they do, a clearly labeled banner appears at the top of every page for the whole time they're doing this, naming who is doing it, with a button to end it immediately. This is always logged.

---

## Chapter 13: Summary of gaps and notes

1. **No account switcher** — the dashboard only ever reflects your first account if you belong to several; use "Your accounts" to reach the others.
2. Mailbox and database passwords are genuinely one-time — there's no "show password again" anywhere, only "New password" (which invalidates the old one immediately).
3. No self-service sign-up, ever, by design — only an administrator (or later, a reseller) can create your account.
4. The data download covers your profile, memberships, passkeys, API tokens, webhooks you created, where you are signed in, the audit events you caused and the events about your login (sign-ins, failed sign-ins, security changes), each with the address and browser it came from. Content you host (files, mail, databases) is yours already and is not part of it.
