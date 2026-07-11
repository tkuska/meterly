from decimal import Decimal
from typing import Annotated

from fastapi import FastAPI, File, HTTPException, UploadFile
from pydantic import BaseModel, Field

app = FastAPI(title="Meterly Recognition Service", version="0.1.0")


class RecognitionCandidate(BaseModel):
    raw_value: str
    normalized_value: Decimal
    confidence: Decimal = Field(ge=Decimal("0"), le=Decimal("1"))


class RecognitionResponse(BaseModel):
    model: str
    model_version: str
    candidates: list[RecognitionCandidate]
    warnings: list[str] = []


@app.get("/health")
def health() -> dict[str, str]:
    return {"status": "ok"}


@app.post("/v1/recognize", response_model=RecognitionResponse)
async def recognize(
    image: Annotated[UploadFile, File(description="Meter photo")],
) -> RecognitionResponse:
    if image.content_type is None or not image.content_type.startswith("image/"):
        raise HTTPException(status_code=415, detail="Unsupported media type")

    # Placeholder only.
    # The real implementation should:
    # 1. decode and validate the image,
    # 2. preprocess/crop the meter display,
    # 3. run OCR or a vision model,
    # 4. return one or more candidates with calibrated confidence metadata.
    return RecognitionResponse(
        model="placeholder",
        model_version="0.1.0",
        candidates=[],
        warnings=["Recognition model is not implemented yet."],
    )
