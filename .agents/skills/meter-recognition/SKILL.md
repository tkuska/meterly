---
name: meter-recognition
description: Implement meter-photo processing, OCR/vision recognition, confidence/probability tracking, recognition attempts, candidate parsing and the Python recognition service boundary.
---

# Meter recognition skill

## Architecture

Symfony owns the workflow and business data.

Python owns image analysis.

Use a project-owned Symfony boundary, for example:

```php
interface MeterReadingRecognizerInterface
{
    public function recognize(RecognitionInput $input): RecognitionResult;
}
```

A concrete adapter may call the internal Python HTTP service.

## Python service response

A response may contain:

- candidates,
- raw text,
- normalized value,
- confidence/probability,
- display-region metadata,
- warnings,
- model name,
- model version,
- processing metadata.

Use a versioned internal API contract.

## Persistence

Preserve:

- source photo reference,
- recognition attempt,
- raw result,
- candidate value,
- confidence,
- provider/model/version,
- final confirmed value,
- whether it was corrected.

Do not overwrite the machine result after correction.

## Confidence

- Store exact decimal `0..1` when available.
- Confidence is not the same as business plausibility.
- Different providers may have incomparable confidence scales.
- Keep enough metadata to analyze quality by model/version.

## Processing workflow

1. Securely store and validate image.
2. Create pending recognition attempt.
3. Dispatch asynchronous message.
4. Call Python service.
5. Validate service response.
6. Store candidates and metadata.
7. Move reading to review state.
8. User confirms or corrects.
9. Confirmed value becomes official.

## Python service rules

- Keep HTTP contract explicit and versioned.
- Set timeouts.
- Handle malformed images.
- Return structured errors.
- Make model loading efficient.
- Do not embed Symfony business rules.
- Default tests must not require live paid APIs.

## Parsing

- Never parse decimal values through float.
- Preserve raw representation.
- Normalize separators cautiously.
- Reject ambiguous values instead of guessing silently.
