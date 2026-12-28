# Meterly Codex starter pack

This package contains repository instructions, specialized Codex skills and a Docker development environment.

## Included skills

- `$meter-domain`
- `$meter-topology`
- `$calculated-meters`
- `$meter-recognition`
- `$symfony-feature`
- `$docker-environment`
- `$quality-gate`

## Docker services

For automatic deployment after tests on `main`, see [GitHub Actions and OVHcloud over SSH](docs/deploy.md).
For phone installation at `meterly.site`, see [Meterly PWA](docs/pwa.md).

- `web` — Caddy, exposed on `http://localhost:8080`
- `app` — PHP 8.6 FPM
- `worker` — Symfony Messenger worker
- `db` — PostgreSQL 16
- `recognition` — Python 3.12 + FastAPI

The Python service is intentionally only a contract/placeholder. It exposes:

- `GET /health`
- `POST /v1/recognize`

The actual OCR/vision model should be added later without moving business logic out of Symfony.

## Initial setup

After creating the Symfony project and merging these files:

```bash
docker compose build
docker compose up -d
docker compose exec app composer install
docker compose exec app php bin/console doctrine:database:create --if-not-exists
docker compose exec app php bin/console doctrine:migrations:migrate --no-interaction
```

If Doctrine Messenger transport is used, generate/apply the Messenger transport table migration according to the Symfony project configuration.

## Suggested first Codex prompt

```text
Read AGENTS.md and all relevant repository skills.

Inspect the Symfony project and create a detailed MVP architecture plan. Do not write code yet.

Required MVP:

1. Users own physical meters.
2. A physical meter can have one or more registers.
3. Readings can belong to a ReadingSession.
4. A user can take/upload a meter photo.
5. Recognition runs asynchronously through Symfony Messenger.
6. Symfony calls the internal Python recognition service through a project-owned interface.
7. Recognition stores raw output, normalized candidate value, confidence, model and model version.
8. The user confirms or manually corrects the recognized value.
9. The original machine result must remain auditable after correction.
10. Confirmed readings are used to calculate consumption.
11. Parent/child meter relationships must be configurable and acyclic.
12. For aligned periods, parent consumption must be compared with the sum of child consumptions.
13. A negative remainder creates an inconsistent balance result.
14. Virtual/calculated meters must support a safe component model such as:
    MAIN * 1 + SUB_A * -1 + SUB_B * -1 + SUB_C * -1
15. No use of float for meter values.
16. No use of eval or arbitrary executable formulas.

Propose:
- entities,
- value objects,
- enums,
- repositories,
- domain services,
- application services,
- Messenger messages/handlers,
- HTTP clients/adapters,
- controllers/forms,
- authorization rules,
- database constraints/indexes,
- migrations,
- test strategy.

Call out open architectural decisions and risks.
```
