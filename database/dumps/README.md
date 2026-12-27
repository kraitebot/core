# Symbol data

`symbols.sql` fills the `symbols` table on a fresh installation.
`KraiteSeeder` reads it only when the table is empty, and removes rows without a
CoinMarketCap ID. A running installation keeps its coins, because trading pairs
point at their ids. If the file is missing, the seeder skips this step.

Trading pairs are not part of the dump. Load them after seeding with:

```bash
php artisan kraite:cron-refresh-exchange-symbols
```

To renew the file:

```bash
mysqldump -u <user> -p <database> symbols --no-create-info --skip-extended-insert --complete-insert --compact --skip-add-locks --skip-comments > database/dumps/symbols.sql
```

`--complete-insert` writes the column names, so the file still loads after a
column is added.
