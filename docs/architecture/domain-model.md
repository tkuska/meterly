# Meterly domain model — initial direction

See also: [MVP architecture plan](mvp-architecture-plan.md).

## Physical measurement

```text
User
 └─ Meter
     └─ MeterRegister
         └─ MeterReading
```

## Reading workflow

```text
MeterPhoto
  └─ RecognitionAttempt
      └─ RecognitionCandidate

RecognitionCandidate
  └─ reviewed/corrected by user
      └─ MeterReading (confirmed)
```

## Coordinated readings

```text
ReadingSession
 ├─ Main meter reading
 ├─ Sub-meter reading A
 ├─ Sub-meter reading B
 └─ Sub-meter reading C
```

## Topology

```text
MeterRelation
parent → child
```

The graph must be acyclic.

## Balance

For an aligned period/session:

```text
remainder =
parent consumption
- sum(child consumptions)
```

## Calculated meter

```text
CalculatedMeter
 ├─ Component: MAIN  +1
 ├─ Component: SUB_A -1
 ├─ Component: SUB_B -1
 └─ Component: SUB_C -1
```

The calculated result is scoped to a period/session and is not a physical reading.
