---
name: meter-topology
description: Implement parent-child meter relationships, main/sub-meter hierarchies, cycle prevention, compatibility checks and balance validation between related meter consumptions.
---

# Meter topology skill

## Goal

Model meter relationships as a directed acyclic graph rather than fixed MAIN/SUBMETER types.

## Rules

- A meter/register may be parent, child or both.
- No self-relation.
- No duplicate active relation.
- No cycles.
- Validate compatible units and semantics where required.
- Keep topology changes auditable when business requirements require history.

## Balance evaluation

For a parent and direct children in the same logical period/session:

```text
remainder = parent consumption - sum(child consumptions)
```

Typical statuses:

- `OK`
- `INCOMPLETE`
- `WARNING`
- `INCONSISTENT`

A negative remainder is inconsistent but should not silently delete or rewrite confirmed readings.

## Workflow

1. Inspect topology entities and graph queries.
2. Check cycle risk before persistence.
3. Determine the evaluation scope: session, period or aligned interval.
4. Calculate using exact decimals.
5. Persist or return a clear evaluation result.
6. Test:
   - self-link,
   - direct cycle,
   - indirect cycle,
   - nested hierarchy,
   - missing child readings,
   - negative balance.

## Do not

- encode permanent mutually exclusive `MAIN` and `SUBMETER` roles,
- evaluate unrelated time intervals as if they were aligned,
- use floating-point arithmetic.
