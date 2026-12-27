# Fresh Linux installation: petuja.email 1.7.0

This procedure is for a **new, isolated installation with an empty data
directory**. It does not migrate an existing installation or authorize a
production cutover. The release files and the persistent private data must be
separate. Keep the old webmailer running until its own transfer and cutover
checks have been accepted.

## Inputs to decide on the target host

Record the actual webroot, canonical private data path, PHP-FPM pool and user,
PHP binary/socket, public origin and HTTPS configuration. Obtain the IMAP and
SMTP hostnames, ports, transport modes and trust-chain configuration from the
mail operator; configure Sieve only if it is provided. Do not put credentials
or private keys into the release tree, this document, or shared logs.

The reference requirements are 64-bit Linux, PHP **8.5.14 or newer**, and the
application's required extensions (including OpenSSL, mbstring, zlib, DOM and
fileinfo). Fresh mode also requires POSIX `posix_geteuid`, `flock`, `fsync`, and
a local filesystem supporting the locking, atomic rename and file/directory
sync operations used by account storage. PHP-FPM workers must run as a
dedicated **non-root** user. Enable intl, PDO SQLite for the local Contacts
backend, and GD for image thumbnails; use the extensions required by the chosen
mail and Contacts configuration. Node, Python, ZIP and Phar are build tools and
are not required merely to serve an already built archive.

## Prepare the release and private directory

1. Verify the archive's SHA-256 and its manifest against the reviewed source
   commit. Extract it into a new, versioned release directory. Serve that
   directory as the webroot. Set its ownership to a deployment user distinct
   from the PHP-FPM user, and verify that the PHP-FPM user can read the release
   but cannot modify any release file or directory. Check directory permissions
   as well as file permissions, and repeat this check for every reinstall. The
   `data/` directory shipped in the archive contains only bootstrap files and
   is **not** the persistent data directory.
2. Have the operator create a new, empty directory outside the webroot and
   outside the release tree, owned by the effective PHP-FPM user with mode
   `0700`. Use its canonical absolute Linux path without symlink components,
   and retain it across release reinstalls. Do not reuse a directory containing
   legacy, customer, or unknown data.
3. In the extracted release, create `include.php` from the included
   `_include.php` example and set the following two values to the actual path:

   ```php
   <?php
   define('APP_DATA_FOLDER_PATH', '/srv/petuja-email-private/');
   define('PETUJA_NATIVE_STORAGE_ONLY', true);
   ```

   The path is an example; the trailing slash is required. Keep this file
   operator-controlled and readable by PHP-FPM. It contains a path, not mail
   credentials. Repeat the same configuration in each new release directory;
   never replace or empty the persistent data directory during a reinstall.
4. Configure the web server to serve the release root and send the application
   entry point to the intended PHP-FPM pool. `DOCUMENT_ROOT` supplied to PHP
   must resolve to the actual served root. Deny HTTP access to the packaged
   `data/` path, configuration, hidden files and any private data; do not add a
   webroot symlink or alias to the private directory. Enforce HTTPS and arrange
   a trusted certificate for the eventual origin. The exact CloudPanel and
   server configuration is an operator input and must be checked on that host.

### Nginx: keep application internals private

The release ships Apache deny rules that Nginx ignores. In the versioned engine
directory only `static/` is meant for browsers. Deny everything else, including
`app/` and the PHP files next to it; PHP reads them from the filesystem. This is
the rule used and tested in
`.docker/release/files/etc/nginx/nginx.conf`:

```nginx
location ^~ /data {
    deny all;
}

location ~* ^/snappymail/v/[^/]+/(?!static/) {
    deny all;
}
```

Put both inside the `server` block of the petuja.email site. Nginx picks the
first matching regular-expression location in file order, so the second rule
must come **before** every other `location ~` or `location ~*` block, including
the static asset and PHP blocks, also those a hosting panel template adds. Do
not replace `[^/]+` with one version number.

Then check the configuration with `nginx -t`, reload, and verify against the
public origin with the actual version directory:

- `/snappymail/v/<version>/app/`, `.../app/petuja-product.json` and
  `.../app/domains/default.json` answer 403 or 404, and both files exist in the
  release directory;
- `include.php`, `setup.php`, `imapsync.php` and `index.php` directly below
  `/snappymail/v/<version>/` answer 403 or 404;
- the login page, a login, `/?/AppData`, scripts, styles, a language change and
  the Service Worker still work.

Verify this on every host itself: a hosting panel can add its own rules.

With fresh mode enabled, startup refuses a non-canonical, overlapping,
non-private, missing or root-owned data path. It also refuses an unexpected
nonempty initial directory and malformed or interrupted initialization state.
Do not remove the private marker, lock, salt, registry or account data to bypass
a refusal. Inspect the state and restore from a verified backup or start a new
empty test directory. The marker `.petuja-native-install` identifies this
installation mode; it is **not** M9 migration, ownership, admission or
production-acceptance evidence.

## Initialize and smoke-test while isolated

1. Keep external admission closed. Request the application through the actual
   web server and PHP-FPM pool so the normal product bootstrap initializes the
   empty directory. Confirm the login page and the installed petuja.email
   version together with the separate SnappyMail engine version. Verify that the private path
   and its files cannot be fetched through the web server.
2. Restrict access to the admin interface (`/?admin`). On its first use the
   generated initial admin password is held in the private
   `_data_/_default_/admin_password.txt` file. Retrieve it only through the
   authorized host procedure, change it, and configure the mail domains and
   IMAP/SMTP endpoints. Preserve TLS peer and hostname verification and install
   any private CA in the PHP/system trust store. Configure the intended Contacts
   backend and permissions separately.
3. With **synthetic test accounts and data**, verify login and an invalid-login
   response, folders, message reading, a saved draft, a message sent only to a
   local SMTP sink, contacts, a linked account, and new 2FA enrollment followed
   by a fresh factor login. Restart PHP-FPM and verify the new settings and 2FA
   remain usable. Reinstall the same release code with the same data directory
   and repeat the relevant smoke checks before considering the host ready.

No candidate source tag is published by this procedure. Before any public use,
the exact reviewed source for the running product version must be published
and the rendered Source Code link verified against it. A dated changelog and
the release-freeze validator remain separate release steps.

## Update to a newer version

An update replaces the program files only. The private data directory stays
where it is and is never copied, because accounts are bound to their
directories.

1. Read the changelog of every version since the installed one. Back up the
   private data directory and an external Contacts database while the
   application is stopped.
2. Compare the SHA-256 of the archive with the published value and unpack it
   into a new, empty directory next to the running one. Do not unpack it over
   the running version: files that no longer exist would stay.
3. Copy your `include.php` into the new directory.
4. In `_data_/_default_/configs/application.ini`, set `index` in the section
   `[cache]` to a new value, for example `petuja-email-<version>`. Rendered
   pages are cached under this name, and several versions can share one
   SnappyMail engine.
5. Point the web server to the new directory, reload PHP-FPM and repeat the
   smoke test. To go back, restore the old directory and the old `index`.

## Log files

Logging is switched off by default. Log files carry the date in their name and
are **never deleted** by the application. The log of failed sign-ins
(`auth_logging`) contains IP addresses and user names, so decide how long you
keep it and delete older files on a schedule, for example daily with:

```sh
find /absolute/private/_data_/_default_/logs -type f -mtime +30 -delete
```

## Storage and recovery boundaries

Native account metadata uses registry schema **2** at
`_data_/_default_/storage-v2/.identity.json`. Main-account IDs are full,
domain-separated SHA-256 digests of the effective canonical account identity;
additional-account IDs include both the main and child identities. The native
main directory is `storage-v2/<main-id>/`; additional-account local state is
under `.accounts-v2/<parent-child-id>/` in that main directory. Account
identity is not inferred from a legacy filename or a successful login. Unknown
schemas, unrecognized entries, legacy roots and legacy bindings are refused in
fresh mode. The sibling `storage/` directory is retained for shared operational
entries such as locks; it is not a legacy account root.

Preserve `SALT.php`, the installation marker, registry, account data, Contacts
backend and configuration together. Storage binds account roots to filesystem
device and inode receipts. A host or container restart, remount, restore or
copy can change the device number even when the data and inodes remain intact;
the application then refuses access rather than silently changing the binding.
Test the intended host and persistent filesystem across a restart before
opening access. If the receipt changes, recovery requires stopped services, an
independently verified complete ownership map and the offline re-attestation
procedure in `docs/account-storage.md` from the corresponding source export.
The release archive alone does not contain that source tool. Do not run mixed
versions against the same data, bypass a refusal or manufacture M9 evidence. A
backup and a restore rehearsal are separate prerequisites for operating and
later switching service.

See `docs/MANUAL_TRANSFER.md` for data classes and unresolved transfer checks.
