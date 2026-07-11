---
name: symfony-feature
description: Implement Symfony features using controllers, forms, DTOs, services, Doctrine, Messenger, UX Turbo, Stimulus and AssetMapper.
---

# Symfony feature skill

## Workflow

1. Inspect project conventions.
2. Identify HTTP/UI entry point and use case.
3. Keep controllers thin.
4. Put business behavior in services/domain objects.
5. Validate input.
6. Persist with clear transaction boundaries.
7. Use Turbo/Stimulus only where useful.
8. Add tests.
9. Run targeted and broader checks.

## Controllers

Controllers should generally:

- authorize,
- map request/input,
- call an application service,
- return a response.

Avoid calculations, graph logic, OCR calls and complex queries in controllers.

## Messenger

Recognition handlers should be retry-safe and idempotent where practical.

Never confirm a reading merely because recognition completed.

## UX

The mobile flow should support:

```text
choose meter
→ take/upload photo
→ processing
→ review recognized value + confidence
→ correct if needed
→ confirm
```
