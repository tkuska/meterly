---
name: quality-gate
description: Verify Symfony/PHP/Python/Docker changes, add regression tests, run targeted checks and report exact evidence.
---

# Quality gate skill

## Workflow

1. Inspect the diff.
2. Map changed behavior to tests.
3. Add regression tests for bugs where practical.
4. Run narrow tests during implementation.
5. Run broader applicable checks.
6. Review for unrelated changes.
7. Report exact commands and results.

## Typical Symfony checks

```bash
composer validate
php bin/console lint:container
php bin/console doctrine:schema:validate
php bin/phpunit
```

## Typical Python checks

Use repository tooling if configured, for example:

```bash
python -m pytest
python -m compileall .
```

## Typical Docker checks

```bash
docker compose config
```

## Review for

- float usage for meter values,
- topology cycles,
- unsafe arbitrary formulas,
- missing authorization,
- unvalidated uploads,
- provider coupling in the domain,
- recognition retry duplication,
- missing migrations,
- Docker secrets baked into images.

Do not claim success for a command that was not actually run.
