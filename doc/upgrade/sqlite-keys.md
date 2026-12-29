# SQLite: tables that prevent editing

Twelve tables have a numbered `id` in a key of several columns, among them `ezcontentclass`, `ezcontentclass_attribute` and
`ezcontentobject_attribute` with the key `(id, version)`. In existing SQLite databases they can have two faults:

- **The `id` is mandatory.** Affected is a platform 2.5 on SQLite installed with kernel v7.5.43 to v7.5.45, if Exponential
  up to 6.0.14 uses the same database. Exponential stores a row first and numbers it right after that, as its own schema
  allows. With a mandatory `id` it cannot create content and classes. The platform itself is not affected, and later
  versions of Exponential cope with it.
- **The key is `(id)`.** Installations with an older kernel can have it. Content and content types can be created, but
  editing them fails with `UNIQUE constraint failed: ezcontentobject_attribute.id`.

New installations have neither. MySQL, MariaDB and PostgreSQL are not affected.

## Check

    php bin/console exponential:sqlite:repair-keys

The command lists the tables that have one of the faults. It changes nothing.

## Repair

    php bin/console exponential:sqlite:repair-keys --apply

1. The command keeps all other programs from writing. They wait; on a big database choose a quiet hour.
2. It writes a copy of the database next to it, named `<database>.before-key-repair-<date>-<time>`, and compares every row
   of the copy with the database. `--copy=<file>` names another place. An existing file is never overwritten.
3. It rebuilds the tables in one transaction. Columns, indexes, triggers and rows stay the same.
   Only the key and the mandatory `id` change.
4. It compares the structure, the number of rows and the contents of every table with the state before, and runs SQLite's
   integrity check and foreign key check. If anything differs, or the computer loses power, the database stays as it was.

A second run finds nothing to repair. The database needs about twice its own size as free space for the time of the repair.
SQLite 3.27 or newer is needed.

The copy contains everything the database contains. Keep it until you have checked the site, and keep it as private as the
database itself.

## Go back to the copy

Stop the web server and all other programs that use the database. Move the present files aside, also those with `-wal` and
`-shm` at the end if there are any, then put the copy in place:

    mv data.db data.db.repaired
    mv data.db-wal data.db.repaired-wal
    mv data.db-shm data.db.repaired-shm
    cp data.db.before-key-repair-20270101-120000 data.db

The owner and the permissions of `data.db` must be the same as before.
