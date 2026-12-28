from decimal import Decimal
import io
import re
from typing import Annotated

from fastapi import FastAPI, File, Form, HTTPException, UploadFile
from PIL import Image, ImageOps
from pydantic import BaseModel, Field
import pytesseract
from pytesseract import Output

from app.drums import digit_line, fractional_digits, windows

app = FastAPI(title="Meterly Recognition Service", version="0.2.0")


class RecognitionCandidate(BaseModel):
    raw_value: str
    ocr_text: str
    normalized_value: Decimal
    confidence: Decimal = Field(ge=Decimal("0"), le=Decimal("1"))


class RecognitionResponse(BaseModel):
    model: str
    model_version: str
    candidates: list[RecognitionCandidate]
    warnings: list[str] = Field(default_factory=list)


@app.get("/health")
def health() -> dict[str, str]:
    return {"status": "ok"}


@app.post("/v1/recognize", response_model=RecognitionResponse)
def recognize(
    image: Annotated[UploadFile, File(description="Meter photo")],
    crop_left: Annotated[int | None, Form()] = None,
    crop_top: Annotated[int | None, Form()] = None,
    crop_width: Annotated[int | None, Form()] = None,
    crop_height: Annotated[int | None, Form()] = None,
) -> RecognitionResponse:
    if image.content_type is None or not image.content_type.startswith("image/"):
        raise HTTPException(status_code=415, detail="Unsupported media type")

    payload = image.file.read()
    if not payload:
        raise HTTPException(status_code=400, detail="Empty image payload")

    try:
        source = Image.open(io.BytesIO(payload))
        source = ImageOps.exif_transpose(source).convert("RGB")
    except Exception as exc:  # pragma: no cover - defensive boundary
        raise HTTPException(status_code=400, detail="Invalid image file") from exc

    if None not in (crop_left, crop_top, crop_width, crop_height):
        source = crop_image(source, crop_left or 0, crop_top or 0, crop_width or 10000, crop_height or 10000)

    try:
        candidates = read_meter(source)
    except RuntimeError as exc:
        raise HTTPException(status_code=503, detail="OCR unavailable") from exc
    warnings = []
    if not candidates:
        warnings.append("Nie udało się jednoznacznie odczytać wskazania. Zaznacz same cyfry lub wpisz wartość ręcznie.")
    elif len(candidates) > 1:
        warnings.append("Warianty OCR dały różne odczyty. Sprawdź wskazanie na zdjęciu.")

    if candidates and candidates[0].raw_value != candidates[0].ocr_text:
        warnings.append("Odczyt uwzględnia układ bębenków. Sprawdź zera i położenie przecinka.")

    return RecognitionResponse(
        model="tesseract",
        model_version="5-meterly-2",
        candidates=candidates,
        warnings=warnings,
    )


def crop_image(image: Image.Image, left: int, top: int, width: int, height: int) -> Image.Image:
    left = max(0, min(10000, left))
    top = max(0, min(10000, top))
    width = max(1, min(10000 - left, width))
    height = max(1, min(10000 - top, height))

    image_width, image_height = image.size
    box = (
        round(image_width * left / 10000),
        round(image_height * top / 10000),
        round(image_width * (left + width) / 10000),
        round(image_height * (top + height) / 10000),
    )
    return image.crop(box)


def parse_candidate(text: str, score: int, *, ocr_text: str | None = None) -> RecognitionCandidate | None:
    # Symfony stores DECIMAL(20, 6). Never concatenate separate OCR tokens.
    raw = text.strip()
    if not re.fullmatch(r"[0-9]{1,14}(?:[.,][0-9]{1,6})?", raw) or not 0 <= score <= 100:
        return None
    return RecognitionCandidate(
        raw_value=raw,
        ocr_text=ocr_text or raw,
        normalized_value=Decimal(raw.replace(",", ".")),
        confidence=(Decimal(score) / 100).quantize(Decimal("0.0001")),
    )


def rank_candidates(votes: list[RecognitionCandidate]) -> list[RecognitionCandidate]:
    groups: dict[Decimal, list[RecognitionCandidate]] = {}
    for vote in votes:
        groups.setdefault(vote.normalized_value, []).append(vote)
    ranked = sorted(
        (group for group in groups.values() if len(group) >= 2),
        key=lambda group: (len(group), sum(v.confidence for v in group) / len(group)),
        reverse=True,
    )
    return [max(group, key=lambda v: v.confidence) for group in ranked[:3]]


def ocr_line(image: Image.Image, mode: int, digits_only: bool = False) -> tuple[str, int] | None:
    config = f"--oem 1 --psm {mode}"
    if digits_only:
        config += " -c tessedit_char_whitelist=0123456789"
    data = pytesseract.image_to_data(image, output_type=Output.DICT, config=config, timeout=3)
    words = [(word.strip(), score) for word, score in zip(data["text"], data["conf"]) if word.strip()]
    return words[0] if len(words) == 1 else None


def read_meter(source: Image.Image) -> list[RecognitionCandidate]:
    source.thumbnail((1600, 1600))
    if min(source.size) < 12:
        return []
    patches = windows(source)
    if patches is None:
        return rank_candidates(plain_votes(source))

    fraction = fractional_digits(patches)
    if fraction is None:
        return []
    votes = []
    for threshold in (110, 160):
        line = digit_line(patches, threshold)
        if line is None:
            continue
        leading, image = line
        for mode in (7, 8):
            result = ocr_line(image, mode, digits_only=True)
            if result is None:
                continue
            text, score = result
            digits = "0" * leading + text
            if len(digits) != len(patches):
                continue
            if fraction:
                digits = digits[:-fraction] + "." + digits[-fraction:]
            candidate = parse_candidate(digits, score, ocr_text=text)
            if candidate:
                votes.append(candidate)
    return rank_candidates(votes)


def plain_votes(source: Image.Image) -> list[RecognitionCandidate]:
    gray = ImageOps.autocontrast(source.convert("L"))
    gray.thumbnail((1200, 800))
    if gray.width < 600:
        scale = min(600 / gray.width, 800 / gray.height)
        gray = gray.resize((round(gray.width * scale), round(gray.height * scale)))

    # Single-word mode and a digit whitelist can silently join separate
    # numbers. Only use them above, where each drum has been located.
    votes = []
    for variant in (gray, gray.point(lambda v: 255 if v > 140 else 0)):
        for mode in (7, 11) if gray.width >= 2 * gray.height else (11,):
            result = ocr_line(variant, mode)
            if result and (candidate := parse_candidate(*result)):
                votes.append(candidate)
    return votes
