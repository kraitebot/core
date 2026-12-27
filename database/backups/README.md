# Database backups

A place for local database dumps. Git ignores every `.sql` file here, because
dumps hold production data. Nothing in the package reads this folder.

```bash
mysqldump -u <user> -p <database> > database/backups/backup_$(date +%Y%m%d_%H%M%S).sql
mysql -u <user> -p <test database> < database/backups/<file>.sql
```

Restore into a test database first.
