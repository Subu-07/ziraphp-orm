# Contributing

Thanks for helping build ziraphp/orm, a component of [ZiraPHP](https://github.com/Subu-07/ZiraPHP).

## Setup

```shell
git clone <your fork>
cd ziraphp-orm
composer install
```

## Before opening a pull request

```shell
composer check
```

This runs, in order:

| Command | Tool |
| --- | --- |
| `composer cs` | PHP-CS-Fixer (dry run) and PHP_CodeSniffer, PSR-12 |
| `composer stan` | PHPStan level 9 |
| `composer psalm` | Psalm level 1 |
| `composer test` | PHPUnit |

`composer cs:fix` fixes most style problems automatically.

## Rules

- Every file starts with `declare(strict_types=1);`.
- New behaviour comes with tests. The goal is full coverage of `src`; check with
  `composer test:coverage` (needs PCOV or Xdebug).
- Do not silence PHPStan or Psalm with ignores or baselines. Fix the type, or
  explain in the pull request why the tool is wrong.
- Classes are `final` unless they are designed for extension.
- Public API changes need a note in `CHANGELOG.md`.

## Commit messages

Use [Conventional Commits](https://www.conventionalcommits.org/):
`feat(router): add route caching`, `fix(container): ...`, `docs: ...`.

## Releases

Maintainers tag `vX.Y.Z` on `master`. The release workflow runs the full check,
creates the GitHub release and notifies Packagist. Versions follow SemVer; in
`0.x`, minor versions may break the API.
