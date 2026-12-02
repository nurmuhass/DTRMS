# Local DTRMS demo data

Use the demo initializer only with `APP_ENV=development`, `DB_HOST=127.0.0.1`, and a dedicated `dtrms_test_demo_*` schema. Apply the normal migrations and role seeds first. Run `php bin/seed-local-demo.php` with a private, development-only password on stdin. All demo addresses use `example.test`, outbound email is disabled, and the password is never printed by the seeder. Keep demo credentials private and exclude this database from deployment.

The seeder leaves a manifest of the exact rows it created. Rerunning the seeder on an initialized demo performs no inserts.

Run `php bin/reset-local-demo.php` without arguments to review the proposed table counts. The old preview lacks a managed manifest and cannot be cleared with this tool. For a managed demo, stop its web process and workers, dump the schema, and test-restore it into a separate `dtrms_test_demo_backup_*` schema on the same loopback instance. Then run the following after approving the reported scope.

```text
php bin/reset-local-demo.php dtrms_test_demo_backup_example "RESET dtrms_test_demo_example"
```

The reset checks every base table against the restored backup and compares the proposed rows against the seed manifest. Activity that changes the seeded rows, including login timestamps, can cause the comparison to fail. Preserve that database and seed a fresh schema in that case. The reset keeps the schema, migration history, roles, permissions, position catalogue, and operational settings. It removes only the seed manifest and the listed synthetic rows in a transaction with foreign keys enabled. Afterward, rerun the seeder to populate the schema.
