# VPN Cabinet 0.3.42 release fixtures

The four SQL files in this directory are immutable byte-for-byte entries from
`vpn-cabinet-aaPanel-v0.3.42.zip`. `manifest.json` pins the source archive and
each extracted entry by filename, SHA-256 and size.

Run the automatic archive comparison with:

```bash
TEST_LEGACY_RELEASE_ARCHIVE=/path/to/vpn-cabinet-aaPanel-v0.3.42.zip \
php tests/run-suite.php --suite=db_sqlite
```

`tests/Fixtures/normalized/0.3.42/` is retained only for diagnostic comparison.
It is forbidden as an input to a release-upgrade test.
