---
name: calculated-meters
description: Implement virtual/calculated meters and derived consumption using safe declarative components, coefficients and period/session-scoped evaluation.
---

# Calculated meters skill

## Goal

Support virtual meters such as:

```text
unassigned =
main
- submeter A
- submeter B
- submeter C
```

## Preferred model

- `CalculatedMeter`
- `CalculatedMeterComponent`

Each component should reference an allowed source and a coefficient/operator.

Example:

```text
MAIN   +1
SUB_A  -1
SUB_B  -1
SUB_C  -1
```

## Rules

- Do not use `eval()`.
- Do not execute arbitrary user code.
- Evaluate against a defined period/session.
- Use exact decimal arithmetic.
- Detect missing inputs.
- Detect dependency cycles between calculated meters if calculated meters may depend on other calculated meters.
- Keep physical and calculated meters distinguishable.

## Result model

An evaluation should be able to represent:

- success with value,
- incomplete inputs,
- invalid dependency graph,
- incompatible units,
- upstream error.

## Tests

Cover:

- simple subtraction,
- positive and negative coefficients,
- missing source reading,
- nested calculation if supported,
- dependency cycle,
- exact decimal behavior.
