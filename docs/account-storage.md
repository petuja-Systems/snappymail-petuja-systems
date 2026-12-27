# Account storage and offline recovery

For a new, empty Linux installation, `docs/FRESH_INSTALLATION.md` describes the
explicit native-only mode and its private-directory requirements. That mode
uses registry schema 2, refuses legacy main and child bindings, and creates no
M9 migration or acceptance evidence. Its sibling `storage/` directory remains
available for shared operational entries; account data uses native
`storage-v2/` identities. Unknown schemas and ambiguous data fail closed.

petuja.email keeps account-storage ownership in a private registry. Existing
legacy storage cannot be assigned from directory names, credentials or a
successful login: an unassigned legacy tree blocks access until the operator
supplies an independently verified ownership map. An ordinary restore that
changes file identity may require re-attestation. No data is moved by the
adoption tool.

Every access checks the ownership of all accounts, so one unexpected object
refuses all of them. The PHP error log then has a line starting with
`petuja.email: account storage refused by` that names the check and the object
inspected last. Investigate it before changing anything.

If the offline tool refuses, it prints a line starting with `Reason:` with the
check and the object inspected last. Leftovers of GnuPG in an account's
`.gnupg` directory, such as the socket `S.gpg-agent` or a lock with a second
name, are a common reason after a restore. They can be deleted while no GnuPG
process runs.

Use the `cli/account-storage.php` from the corresponding source with PHP 8.5.14
or newer. First back up the private data and metadata, and stop all web/PHP
workers, old-version workers, scheduled garbage collection and GPG processes.
The `--offline` flag asserts this quiescence; the tool does not establish it.
Do not run mixed versions against the storage afterward.

Create a complete one-to-one ownership map using authoritative records, never
inference. Place the JSON file outside the web root with mode 0600 on POSIX,
or a private Windows ACL. The following is a synthetic shape:

```json
{
  "authoritative_ownership": true,
  "accounts": [{
    "identity": "canonical@example.test",
    "source": "example.test/canonical",
    "children": [{
      "identity": "additional@example.test",
      "source": "additional@example.test"
    }]
  }]
}
```

Each identity is the exact effective canonical email address. Each main
`source` is the explicit relative two-component legacy root and each child
`source` is one component under that root. Account for every legacy root and
child; omit children only when none exist. Do not include credentials, keys or
account contents. Ambiguous or historically shared trees need independent
resolution, not an invented assignment.

Run a read-only preflight from the corresponding-source directory:

```sh
php cli/account-storage.php --offline --dry-run \
  --storage=/absolute/private/storage --map=/private/authoritative.json
```

The storage base must exist. This check is advisory: it does not acquire
adoption locks, establish quiescence, prove write access or durable publication.
After reviewing its result and the ownership evidence, run the same command
without `--dry-run` to adopt. Adoption requires a local filesystem with
locking, atomic rename and working file/directory `fsync`; unsupported or
ambiguous layouts are refused. Do not delete or alter data merely to bypass a
refusal.

For an interrupted adoption, keep services stopped and use `--resume` with the
same complete map after investigating the failure. For an ordinary restore,
`--reattest` requires the existing registry and a complete authoritative map
for exactly the same identities, paths and children; it cannot assign new
paths. A v2 main entry uses `"layout": "v2"` and its full main-identity digest
as `source`; a v2 child uses its full parent-scoped digest.
`--reattest --resume` repeats an interrupted re-attestation. Preserve the
existing registry and data if the tool refuses;
never remove a pending marker to force startup.

## Restoring a native installation

A restore onto other files (a new volume, disk or host, or an unpacked archive)
gives the account directories new device and inode numbers. The application
then refuses the accounts until the operator re-attests them. This is intended:
do not edit the registry, delete markers or automate a confirmation for data
whose ownership has not been checked.

1. Keep the service closed. Stop the web server, PHP-FPM, scheduled jobs and
   GPG processes, for the backup as well as for the restore.
2. Back up together and keep together: the private data directory with numeric
   ownership and modes (`tar --numeric-owner -p`), `SALT.php`, the installation
   marker, the registry, and an external Contacts database dumped while the
   application is stopped.
3. Keep the ownership map with your operating records, outside the server and
   updated when accounts are added. It names every main identity and every
   additional account. A v2 main account uses `"layout": "v2"` with its
   directory name under `storage-v2/` as `source`; a v2 child uses its
   directory name under that account's `.accounts-v2/`.
   Without such a map, let the tool write a draft from the registry:

   ```sh
   php cli/account-storage.php --offline --draft \
     --storage=/absolute/private/_data_/_default_/storage \
     --map=/private/new-file.json
   ```

   The draft contains `"authoritative_ownership": false`, so the tool does not
   accept it. Compare every address with independent records, such as the
   mailboxes of the mail server, before you set the value to `true`.
4. Restore into an empty directory outside the webroot, owned by the PHP-FPM
   user with mode 0700, and restore the database into an empty database.
5. Compare the restored registry identities with your map. Investigate every
   difference; never build the map only from the data you are about to attest.
6. As the PHP-FPM user, run the tool from the corresponding source:

   ```sh
   php cli/account-storage.php --offline --reattest \
     --storage=/absolute/private/_data_/_default_/storage \
     --map=/private/authoritative.json
   ```

   After an interruption, investigate the cause and repeat it with
   `--reattest --resume` and the same map.
7. Before opening access, sign in with a test account that uses two-factor
   authentication and check settings, additional accounts and contacts against
   the state recorded before the backup.

### MySQL dumps

On MySQL 8, `mysqldump` asks for the global `PROCESS` privilege to read
tablespace definitions and reports an error without it, while still ending with
exit status 0, so check its error output. Contacts tables use the
default tablespace, so the application database can be dumped without that
information and without the privilege:

```sh
mysqldump --single-transaction --no-tablespaces --databases <database> > contacts.sql
```

Tested with MySQL 8.4 and a dump user holding only `SELECT` on the Contacts
database. `--single-transaction` gives a consistent copy of InnoDB tables only.
If you add views, triggers, routines or your own tablespaces, this command and
grant do not cover them.
