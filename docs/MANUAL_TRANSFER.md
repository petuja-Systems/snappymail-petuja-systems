# Manual data transfer to the fresh candidate

The old service remains separate. This is a mapping for a later, operator-led
transfer; it is not an importer or an instruction to copy the old data tree.
Use synthetic data for the candidate rehearsal and independently verify the
actual data inventory, ownership and destination before a customer change.

| Data class | Supported input or transfer path | Required check |
| --- | --- | --- |
| Signature and sender identities | Re-enter each identity and its signature in Settings → Accounts and identities. | Compare display name, address, reply-to, signature and chosen sent folder; send a synthetic message through the local sink. |
| General preferences and folder assignments | Re-enter settings and select the intended special folders in Settings. | Compare language, appearance, composing preferences, folder visibility/subscriptions and Drafts, Sent, Spam, Trash and Archive mappings. |
| Mail and IMAP folder tree | Connect the new instance to the intended IMAP service. Mail and actual server folders are managed by that service; this candidate does not copy them. | Confirm account ownership, folder names, subscriptions, message counts and representative messages against the authoritative mail service. |
| Sieve rules and scripts | Rules are managed by the Sieve service; transfer to a different service has not been rehearsed. | Determine whether the old host provides Sieve, inventory the active scripts, arrange an operator-supported transfer or re-entry if needed, and verify the rules and active script on the destination. Keep this data class open until verified. |
| Additional accounts | Add each account again through Settings → Accounts and enter its credentials there. | Verify the intended parent/child association, login, mailbox and isolation. A target account with 2FA requires its own valid assurance. |
| Local contacts | Export a VCard or CSV from the old interface and import it through Contacts in the new interface. Reconfigure a CardDAV source separately when used. | Reconcile contact count and representative names, addresses and other required fields; check duplicates and the selected per-account/global/external Contacts backend. Prefer VCard: CSV holds only one private and one business address, phone number and postal address. |
| Saved passwords and authentication secrets | Re-enter credentials through the normal account setup. Do not copy saved credential blobs as a portable format. | Verify access with the authorized account holder; saved additional-account passwords depend on the main account's cryptographic context. |
| OpenPGP/GnuPG, Mailvelope and S/MIME keys | The UI exposes key import and, for some stores, armored or PEM material, but a complete private-key transfer for the actual source and its cryptographic context has **not** been verified for this candidate. | Keep this data class open for the later cutover until a synthetic export/import using the same key store, passphrase and encryption context succeeds; verify fingerprints and decrypt/sign with the intended key. Do not place private key material in shared artifacts or logs. |
| S/MIME trust certificates | Import the required public trust certificates separately using the Security settings. | Verify the certificate fingerprint and the independently established sender identity. A valid cryptographic signature alone does not establish that identity. |
| Webmail 2FA | The operator reports no existing Webmail 2FA enrollment. Set up new factors in the new instance rather than copying factor records. | Complete enrollment, store recovery codes securely, log out and sign in again with the factor; confirm recovery and refusal behavior with synthetic fixtures before cutover. |
| Sessions and Remember-Me | Excluded from transfer. | Require one fresh login after the change; do not copy old session or Remember-Me files. |

The VCard/CSV interface does not include CardDAV credentials or all account
settings. Browser OpenPGP.js storage, server backups, GnuPG and Mailvelope are
distinct key stores. The application does not establish a general encryption
guarantee for every private-key representation. A readable private key or
successful login is not proof that an old storage tree belongs to an account.

Before cutover, reconcile each data class with the owner, verify backup and
restore separately, and record the remaining open classes. Ask whether the old
host also provides IMAP, SMTP or Sieve before shutting it down. Once new
production writes begin, a return to the old service requires a separate data
reconciliation; changing traffic back alone is not a complete rollback.

## CardDAV upgrade to 1.4.0

1. Before moving 1.0.1 accounts, verify the existing destination and finish
   pending edits there where possible. Disable sync, back up contacts and
   settings together and verify the account mapping. No importer change,
   schema migration or ETag rewrite is required for ID-preserving DB transfers.
2. Keep the private `contacts-sync/` directory persistent and outside the web root.
   All workers must share it and support exclusive file locks and atomic rename.
   Back it up and restore it consistently with the contact DB. Binding JSON
   contains a digest, generation and isolated row IDs, no credentials. Never
   transplant files across accounts or unrelated database snapshots.
3. Check Settings → Contacts, the DAV username, approved origin and exact
   collection. Start sync manually from Contacts. A fresh store binds on
   first successful listing. Saving settings on an empty store reserves the
   direct destination for new contacts created before that listing. Discovery
   of a different collection with local rows requires confirmation. Any
   existing contacts or deletion records without a binding
   (including 1.0.1) require confirmation even at the same URL. Restoring a
   different DSN or losing the binding can trigger the same pause.
4. Cancel if the displayed destination is unexpected. Restore the original
   settings and retry. For an intentional switch or legacy adoption, confirm
   the resolved destination. Confirmation transfers nothing. All current
   contacts, pending edits and deletion records are isolated by local row ID.
   They remain outside later syncs, including later edits to those rows.
   The next manual or scheduled run imports separate copies, so duplicates
   are expected even for a previously synchronized book. Reconcile manually
   from the backup before removing any copies. Never clear ETags to force sync.

An empty listing with prior server history pauses transfers. The user is told
when local changes are waiting. To resume with an intentionally emptied book,
add one contact to it on the server, start sync manually and confirm the link;
earlier contacts, including the waiting changes, then stay local. Losing the
last matching key in a nonempty listing also interrupts ordinary bulk
replacements. Individual server deletions still propagate while other keys
match. A partially overlapping replacement can be indistinguishable from
normal sync. Disable sync before replacing a collection in place, and use a
distinct collection URL.

The URL must name an address book, or a server root from which one can be
discovered. A discovered address book, whose URL differs from the entered one,
is only linked after the user has confirmed it, also without local contacts. A
URL of a user's collection home, which 1.0.1 accepted without transferring
anything, now fails.

A listing or a single contact may have up to 8 MiB, which is enough for about
20,000 contacts. Contacts that cannot be read are counted and reported.

The binding is tied to the configured contacts DSN and the database user row.
Set the final `[contacts] pdo_dsn` before users link their books: changing even
the host spelling pauses every account again, and confirming then duplicates.

### Avoiding and removing duplicates

Contacts that exist locally before the first link are never sent to the server,
whether or not they were synchronized before. This also applies to a first-time
setup on an account that already has contacts. Offer users these steps:

- **Before the first link**, to get no duplicates: export all contacts to vCard,
  then delete all contacts while synchronization is still paused, confirm the
  link and start sync. Deletions made before the link never reach the server.
  Import from the export only what the server does not have; imported contacts
  are uploaded. Do not delete in this way once a book is linked.
- **After the link**, to remove duplicates: set synchronization to read only,
  delete the surplus entries and start sync once before switching back. The two
  copies look alike. If the linked one was deleted, it is imported again;
  nothing is deleted on the server. In read/write mode, deleting the linked copy
  deletes it on the server.
