# Meterly — repository instructions for Codex

## Project overview

Meterly is a Symfony application for monitoring physical and calculated utility meters.

Main workflow:

1. A user selects or scans a physical meter.
2. The user takes or uploads a photo.
3. Symfony stores the photo and creates a pending recognition attempt.
4. Symfony dispatches asynchronous recognition work.
5. A separate Python recognition service analyzes the image.
6. The recognition service returns one or more candidate values plus confidence/probability metadata.
7. The user confirms the recognized value or corrects it manually.
8. Meterly stores:
   - the raw recognition result,
   - the recognized candidate value,
   - confidence/probability,
   - provider/model/version metadata,
   - the final confirmed value,
   - whether the user corrected the machine result.
9. Confirmed readings are used to calculate consumption.
10. Meter relationships and calculated meters are evaluated for the relevant reading period/session.

The application must support:

- electricity, gas and water meters,
- multiple registers/tariffs per physical meter,
- parent/child meter relationships,
- main meters and sub-meters,
- calculated/virtual meters,
- balance validation,
- user review of machine-recognized readings,
- confidence tracking and recognition quality analysis.

## Technology

Use the actual repository configuration as the source of truth.

Expected stack:

- PHP 8.4
- Symfony 7.x
- Doctrine ORM
- PostgreSQL
- Symfony Messenger
- Symfony UX Turbo
- Stimulus
- AssetMapper
- Bootstrap 5.3
- PHPUnit
- Docker Compose
- PHP-FPM application container
- Caddy web container
- Python recognition service
- FastAPI for the recognition HTTP boundary

Do not introduce Webpack Encore unless the repository is explicitly migrated to it.

## Mandatory skill usage

Use repository skills from `.agents/skills` when the task matches them.

- `$meter-domain` — meters, registers, readings, sessions, consumption.
- `$meter-topology` — parent/child relationships, meter hierarchies, cycle prevention and balance rules.
- `$calculated-meters` — virtual meters, expressions/components and derived consumption.
- `$meter-recognition` — image analysis, OCR/vision, confidence and Python recognition service.
- `$symfony-feature` — controllers, forms, application services, Doctrine, Messenger, UX.
- `$docker-environment` — Dockerfiles, Compose, container networking, healthchecks and local development.
- `$quality-gate` — tests, regressions, verification and evidence.

Use multiple skills for cross-cutting work.

## Core architectural boundaries

### Symfony owns

- authentication and authorization,
- meters and registers,
- reading sessions,
- official readings,
- confirmation/correction workflow,
- consumption calculations,
- meter topology,
- calculated meters,
- business validation,
- persistence,
- UI and API orchestration.

### Python recognition service owns

- image preprocessing,
- meter display/region detection,
- OCR/vision inference,
- candidate extraction,
- confidence/probability metadata,
- optional model-specific diagnostics.

The Python service must not own:

- official reading confirmation,
- meter hierarchy logic,
- consumption logic,
- balance validation,
- calculated meter formulas.

## Domain vocabulary

Prefer these concepts unless established repository naming differs:

- `Meter` — a physical meter.
- `MeterRegister` — one measurable register/channel/tariff of a physical meter.
- `ReadingSession` — a logical observation period or coordinated reading event.
- `MeterReading` — a confirmed or reviewable reading for one register.
- `MeterPhoto` — uploaded source image.
- `RecognitionAttempt` — one machine-processing attempt.
- `RecognitionCandidate` — one parsed candidate from a recognition attempt.
- `MeterRelation` — a directed relationship between parent and child physical meters/registers.
- `CalculatedMeter` — a virtual/derived meter.
- `CalculatedMeterComponent` — one input and coefficient/operator used by a calculated meter.
- `BalanceEvaluation` — result of validating a main meter against related sub-meters for a period.

## Reading workflow

A machine-recognized value is not an official reading until confirmed.

Persist separately:

- raw recognized representation,
- normalized recognized value,
- confidence/probability,
- provider,
- model name,
- model version,
- processing timestamp,
- final confirmed value,
- correction flag,
- confirmer and confirmation timestamp when relevant.

Do not overwrite the original machine output when the user corrects a value.

## Reading sessions

Use `ReadingSession` to group readings that logically belong to the same accounting period or coordinated reading event.

A session may include readings captured at slightly different wall-clock times but intended to represent the same reporting boundary.

Keep both:

- the session/effective period,
- the actual `measuredAt` timestamp of each reading.

Do not assume all meter relationships can be safely evaluated from unrelated timestamps.

## Consumption rules

- Consumption is calculated between confirmed readings of the same register.
- Order by effective measurement time, not insertion order.
- Never use binary floating-point for meter values.
- Use exact decimal arithmetic.
- Lower values require explicit handling: rollover, replacement, reset or inconsistency.
- Never silently produce negative normal consumption.

## Meter topology rules

A meter can be:

- a parent relative to some meters,
- a child relative to another meter,
- both at the same time.

Do not encode `MAIN` or `SUBMETER` as permanent mutually exclusive meter types.

Topology must:

- be directed,
- prevent cycles,
- prevent self-relations,
- enforce compatible units/register semantics where required,
- support nested hierarchies.

For a parent with children:

```text
parent consumption >= sum(child consumptions)
```

If the rule is violated, preserve the data and create an explicit warning/inconsistent balance result unless product requirements explicitly require blocking.

## Calculated meters

Calculated meters are virtual and must not pretend to be physical devices.

Example:

```text
unassigned consumption =
main meter
- sub-meter A
- sub-meter B
- sub-meter C
```

Prefer a generic component model with coefficients, for example:

```text
MAIN   coefficient  1
SUB_A  coefficient -1
SUB_B  coefficient -1
SUB_C  coefficient -1
```

Calculated values should be derived for a defined session/period.

Do not use `eval()` or arbitrary user-supplied executable expressions.

## Recognition confidence

Store confidence/probability as an exact decimal value in the range `0..1` when available.

Keep provider/model-specific confidence semantics separate from business validity.

Do not assume confidence values from different models/providers are directly comparable unless explicitly calibrated.

The application should support later analysis such as:

- recognition accuracy by model/version,
- correction rate,
- accuracy by confidence bucket,
- accuracy by meter type,
- accuracy by image quality.

## Symfony conventions

- Thin controllers.
- Constructor injection.
- No business logic in Twig.
- Use Symfony validation.
- Use application/domain services for workflows and invariants.
- Use Doctrine repositories for persistence queries.
- Avoid N+1 queries.
- Use migrations for schema changes.
- Use `DateTimeImmutable`.
- Use enums for finite states.
- Use transactions for atomic multi-object workflows.

## Messenger

Recognition should normally be asynchronous.

The message handler must:

- be idempotent where practical,
- load fresh state,
- avoid duplicate official readings,
- record failures safely,
- support retry without corrupting state,
- never auto-confirm unless an explicit product rule allows it.

## Security and privacy

Meter photos may expose serial numbers, addresses and other identifying information.

- Treat uploads as untrusted.
- Validate MIME type and image decodability.
- Generate internal storage names.
- Do not use raw client filenames as storage paths.
- Apply user ownership authorization.
- Keep secrets out of source code and logs.
- Minimize provider payload retention.
- Document image retention/deletion policy.

## Docker development rules

The default local environment should expose:

- Caddy/web server,
- PHP-FPM Symfony app,
- PostgreSQL,
- Messenger worker,
- Python recognition service.

Keep containers on the internal Compose network.

Do not expose PostgreSQL or the Python service publicly unless development needs require it.

Use environment variables for service URLs and credentials.

## Testing expectations

At minimum:

- unit tests for decimal parsing and consumption,
- unit tests for topology cycle prevention,
- unit tests for calculated meter evaluation,
- integration tests for previous-reading selection,
- application tests for recognition confirmation/correction,
- tests for recognition retries/idempotency,
- authorization tests,
- regression tests for bug fixes.

External paid APIs must not be required by the default test suite.

## Working method

1. Inspect existing code and repository conventions.
2. Identify domain invariants and boundaries.
3. Use the relevant skill(s).
4. Implement the smallest coherent change.
5. Add/update tests.
6. Run targeted checks.
7. Run broader applicable checks.
8. Summarize:
   - changes,
   - design decisions,
   - commands run,
   - test results,
   - remaining risks.

Do not claim a check passed unless it actually ran successfully.
