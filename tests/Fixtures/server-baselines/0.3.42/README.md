# Historical server-DB baseline for 0.3.42

`mysql-5.7.44-logical.sql` is not an edited copy of the released DDL. It is a
reproducible logical dump of a real disposable MySQL 5.7.44 database created by
executing the exact release `schema.sql` and `seed.sql`, then adding synthetic
business rows.

The released DDL is accepted by MySQL 5.7.44. Its unquoted `row_number` and
`column_number` identifiers are rejected by MySQL 8.4 and MariaDB 11.4, while
the historical server's logical dump quotes them and imports into both target
engines. Server upgrade tests therefore begin from an existing 0.3.42 database
state rather than executing corrected old DDL on a new engine.

`manifest.json` pins the historical image digest, source release entry hashes,
dump hash, size, table count and synthetic business keys.
