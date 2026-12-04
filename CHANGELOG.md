# Changelog

All notable changes to this package are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the package
follows [Semantic Versioning](https://semver.org/). Until 1.0, minor versions
may contain breaking changes.

## [0.1.1] - 2026-12-05

### Fixed

- `OrmServiceProvider` resolves relative SQLite `database` paths against the
  application's base path. Before, the web server (running in `public/`) and
  the console opened different files.

## [0.1.0] - 2026-12-04

### Added

- `Connection`: lazy PDO connections for MySQL, PostgreSQL and SQLite, with
  read replicas (sticky after writes, primary inside transactions, fallback
  when the replica is down), nested transactions with savepoints and query
  listeners.
- `ConnectionFactory` and `ConnectionManager` for named connections built
  from configuration arrays.
- Query builder with bound values, validated identifiers, joins, subqueries,
  aggregates, pagination, chunking, locks and per-driver grammars.
- Active Record `Model` with casts, mass-assignment protection, timestamps,
  `hasMany` / `hasOne` / `belongsTo` relations and eager loading.
- Schema builder (`create`, `table`, `drop`, `rename`, inspection) with
  indexes and foreign keys.
- Migrations: `Migrator`, `MigrationRepository` and `MigrationCreator`, run
  in transactions where the database supports transactional DDL.
- Commands for `ziraphp/console`: `migrate`, `migrate:rollback`,
  `migrate:reset`, `migrate:fresh`, `migrate:status` and `make:migration`.
- `PdoDataStore`, implementing ZiraPHP's `DataStoreInterface`.
- `OrmServiceProvider`, configured from `config/database.php` and
  discoverable by `ziraphp/service-provider`.
