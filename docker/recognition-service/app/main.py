from decimal import Decimal, InvalidOperation
import io
import re
from typing import Annotated, Iterable

from fastapi import FastAPI, File, Form, HTTPException, UploadFile
from PIL import Image, ImageEnhance, ImageFilter, ImageOps
from pydantic import BaseModel, Field
import pytesseract
from pytesseract import Output

app = FastAPI(title="Meterly Recognition Service", version="0.1.0")


class RecognitionCandidate(BaseModel):
    raw_value: str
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
async def recognize(
    image: Annotated[UploadFile, File(description="Meter photo")],
    crop_left: Annotated[int | None, Form()] = None,
    crop_top: Annotated[int | None, Form()] = None,
    crop_width: Annotated[int | None, Form()] = None,
    crop_height: Annotated[int | None, Form()] = None,
) -> RecognitionResponse:
    if image.content_type is None or not image.content_type.startswith("image/"):
        raise HTTPException(status_code=415, detail="Unsupported media type")

    payload = await image.read()
    if not payload:
        raise HTTPException(status_code=400, detail="Empty image payload")

    try:
        source = Image.open(io.BytesIO(payload))
        source = ImageOps.exif_transpose(source).convert("RGB")
    except Exception as exc:  # pragma: no cover - defensive boundary
        raise HTTPException(status_code=400, detail="Invalid image file") from exc

    if None not in (crop_left, crop_top, crop_width, crop_height):
        source = crop_image(source, crop_left or 0, crop_top or 0, crop_width or 10000, crop_height or 10000)

    variants = build_variants(source)
    candidate = best_candidate(variants)
    warnings: list[str] = []

    if candidate is None:
        warnings.append("Nie udało się odczytać żadnej liczby z obrazu.")
        return RecognitionResponse(
            model="tesseract",
            model_version="5",
            candidates=[],
            warnings=warnings,
        )

    return RecognitionResponse(
        model="tesseract",
        model_version="5",
        candidates=[candidate],
        warnings=warnings,
    )


def best_candidate(variants: list[Image.Image]) -> RecognitionCandidate | None:
    configs = [
        "--oem 1 --psm 7 -c tessedit_char_whitelist=0123456789,.",
        "--oem 1 --psm 8 -c tessedit_char_whitelist=0123456789,.",
        "--oem 1 --psm 13 -c tessedit_char_whitelist=0123456789,.",
    ]
    best: tuple[tuple[int, Decimal], RecognitionCandidate] | None = None

    for variant in variants:
        for config in configs:
            texts: list[str] = []
            confidences: list[Decimal] = []

            raw_text = pytesseract.image_to_string(variant, config=config).strip()
            if raw_text:
                texts.append(raw_text)

            data = pytesseract.image_to_data(variant, output_type=Output.DICT, config=config)
            for text, confidence in zip(data["text"], data["conf"]):
                cleaned = (text or "").strip()
                if not cleaned:
                    continue

                texts.append(cleaned)
                try:
                    conf_value = Decimal(str(confidence))
                except InvalidOperation:
                    continue

                if conf_value >= 0:
                    confidences.append(conf_value)

            candidate = candidate_from_texts(texts, confidences)
            if candidate is None:
                continue

            score = (len(candidate.raw_value), candidate.confidence)
            if best is None or score > best[0]:
                best = (score, candidate)

    return best[1] if best is not None else None


def build_variants(source: Image.Image) -> list[Image.Image]:
    crops = [
        source,
        crop_ratio(source, 0.16, 0.10, 0.86, 0.48),
        crop_ratio(source, 0.20, 0.14, 0.80, 0.40),
    ]

    variants: list[Image.Image] = []
    for crop in crops:
        variants.extend(preprocess_variants(crop))

    return variants


def preprocess_variants(image: Image.Image) -> list[Image.Image]:
    grayscale = ImageOps.autocontrast(image.convert("L"))
    enlarged = grayscale.resize((grayscale.width * 4, grayscale.height * 4))

    variants = [
        enlarged.filter(ImageFilter.SHARPEN),
        ImageEnhance.Sharpness(enlarged).enhance(2),
        enlarged.filter(ImageFilter.MedianFilter(size=3)),
    ]

    for threshold in (130, 150, 170):
        variants.append(enlarged.point(lambda pixel, threshold=threshold: 255 if pixel > threshold else 0))

    return variants


def crop_ratio(image: Image.Image, left: float, top: float, right: float, bottom: float) -> Image.Image:
    width, height = image.size
    box = (
        int(width * left),
        int(height * top),
        int(width * right),
        int(height * bottom),
    )
    return image.crop(box)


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


def candidate_from_texts(texts: Iterable[str], confidences: list[Decimal]) -> RecognitionCandidate | None:
    raw_text = " ".join(texts).strip()
    if raw_text == "":
        return None

    numeric_chunks = re.findall(r"\d[\d\s,\.]*\d|\d", raw_text.replace("\n", " "))
    if not numeric_chunks:
        return None

    best_value: Decimal | None = None
    best_raw = ""
    for chunk in numeric_chunks:
        normalized = normalize_decimal_text(chunk)
        if normalized is None:
            continue

        compact = chunk.replace(" ", "")
        if best_value is None or len(compact) > len(best_raw):
            best_value = normalized
            best_raw = compact

    if best_value is None:
        return None

    confidence = Decimal("0")
    if confidences:
        confidence = (sum(confidences, Decimal("0")) / Decimal(len(confidences))) / Decimal("100")
    confidence = max(Decimal("0"), min(Decimal("1"), confidence))

    return RecognitionCandidate(
        raw_value=best_raw,
        normalized_value=best_value,
        confidence=confidence.quantize(Decimal("0.0001")),
    )


def normalize_decimal_text(raw_text: str) -> Decimal | None:
    cleaned = re.sub(r"[^0-9,.\-]", "", raw_text.replace(" ", ""))
    if cleaned == "":
        return None

    if cleaned.count(",") > 0 and cleaned.count(".") > 0:
        last_comma = cleaned.rfind(",")
        last_dot = cleaned.rfind(".")
        if last_comma > last_dot:
            cleaned = cleaned.replace(".", "").replace(",", ".")
        else:
            cleaned = cleaned.replace(",", "")
    elif cleaned.count(",") > 0:
        cleaned = cleaned.replace(",", ".")

    if cleaned.count("-") > 1:
        return None
    if cleaned.startswith("-"):
        unsigned = cleaned[1:]
    else:
        unsigned = cleaned

    if not re.fullmatch(r"\d+(\.\d+)?", unsigned):
        return None

    try:
        value = Decimal(cleaned)
    except InvalidOperation:
        return None

    return value
