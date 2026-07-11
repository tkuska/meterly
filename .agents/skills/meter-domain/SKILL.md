---
name: meter-domain
description: Design or change meters, registers, readings, reading sessions, consumption, confirmation/correction and reading history. Use for core meter-domain entities, services and invariants.
---

# Meter domain skill

## Workflow

1. Read relevant entities, enums, repositories, services, migrations and tests.
2. State the invariant being changed.
3. Choose the correct owner: entity, value object, domain service, application service or repository.
4. Implement the smallest coherent change.
5. Add normal and edge-case tests.
6. Run relevant tests and schema validation.

## Core rules

- `Meter` represents a physical device.
- `MeterRegister` represents one measurable channel/tariff.
- `MeterReading` belongs to one register.
- `ReadingSession` groups logically related readings.
- Keep `measuredAt` separate from the session/effective accounting boundary.
- Use exact decimal arithmetic, never `float`.
- Only confirmed readings are official unless explicitly specified otherwise.
- Preserve recognized and confirmed values separately.
- A correction must not destroy the machine result.

## Consumption

For a register:

1. Find the previous confirmed reading before the current effective measurement time.
2. Compare exact decimal values.
3. Return a result that can represent:
   - normal consumption,
   - no previous reading,
   - lower-than-previous reading,
   - rollover/reset/replacement requiring explicit handling.
4. Never silently treat a negative delta as normal consumption.

## Completion checklist

- invariant is explicit,
- deterministic ordering is used,
- migration exists when needed,
- edge cases are tested,
- no OCR provider concerns leaked into the core domain.
