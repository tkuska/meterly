---
name: docker-environment
description: Create or modify Dockerfiles, Docker Compose, container networking, healthchecks and local development services for the Symfony app and Python recognition service.
---

# Docker environment skill

## Default services

- `app` — PHP-FPM Symfony application
- `web` — Caddy
- `db` — PostgreSQL
- `worker` — Symfony Messenger worker using the same app image
- `recognition` — Python/FastAPI internal recognition service

## Rules

- Use one application image for `app` and `worker`.
- Keep PostgreSQL internal by default.
- Keep Python recognition internal by default.
- Expose only the web service unless a development need requires otherwise.
- Mount source code for development.
- Use named volumes for database data.
- Use healthchecks when startup ordering depends on service readiness.
- Read credentials and URLs from environment variables.
- Do not bake secrets into images.

## PHP image

Include only required extensions.

Typical Symfony/PostgreSQL needs:

- `pdo_pgsql`
- `intl`
- `opcache`
- `zip`

Install Composer from the official Composer image.

## Python image

- Use a slim Python base image.
- Install dependencies from `requirements.txt`.
- Run as a non-root user when practical.
- Keep model/runtime dependencies explicit.
- Use a simple health endpoint.

## Completion checklist

- `docker compose config` is valid,
- containers share expected networks,
- service names match environment configuration,
- worker command matches configured Messenger transport,
- storage/cache permissions are considered,
- README includes startup commands.
