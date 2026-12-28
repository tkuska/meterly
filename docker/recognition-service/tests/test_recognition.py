import io
from decimal import Decimal
import unittest
from unittest.mock import patch

from fastapi import HTTPException, UploadFile
import numpy as np
from PIL import Image, ImageDraw, ImageFont
from starlette.datastructures import Headers

from app.drums import fractional_digits, vertical_edges
from app.main import ocr_line, parse_candidate, rank_candidates, read_meter, recognize


class RecognitionTest(unittest.TestCase):
    @patch("app.drums.cv2.createLineSegmentDetector")
    def test_vertical_edges_accepts_both_opencv_line_shapes(self, detector):
        gray = np.zeros((80, 120), dtype=np.uint8)
        lines = np.array([[10, 10, 10, 50], [40, 35, 40, 5], [5, 5, 50, 5]], dtype=np.float32)
        for segments in (lines, lines[:, None, :]):
            with self.subTest(shape=segments.shape):
                detector.return_value.detect.return_value = (segments, None, None, None)
                np.testing.assert_array_equal(vertical_edges(gray), [[10, 30, 40, 1], [40, 20, 30, 0]])

    @patch("app.main.pytesseract.image_to_data")
    def test_single_pass_never_duplicates_or_joins_numbers(self, data):
        image = Image.new("L", (120, 40))
        data.return_value = {"text": ["", "01474"], "conf": [-1, 84]}
        self.assertEqual(("01474", 84), ocr_line(image, 7))
        data.assert_called_once()
        data.return_value = {"text": ["123", "456"], "conf": [90, 80]}
        self.assertIsNone(ocr_line(image, 7))

    def test_agreement_beats_longer_outlier(self):
        ranked = rank_candidates([
            parse_candidate("00021,231", 84),
            parse_candidate("1234567890", 99),
            parse_candidate("21.231", 72),
        ])
        self.assertEqual(1, len(ranked))
        self.assertEqual("00021,231", ranked[0].raw_value)
        self.assertEqual(Decimal("21.231"), ranked[0].normalized_value)
        self.assertEqual(Decimal("0.84"), ranked[0].confidence)

    def test_ambiguous_or_out_of_range(self):
        for text in ["1.234,56", "3 45", "-1", "3a4", "1.1234567", "9" * 15, ""]:
            self.assertIsNone(parse_candidate(text, 80))
        self.assertIsNone(parse_candidate("12", -1))

    def test_fraction_requires_contiguous_red_suffix(self):
        black = np.zeros((10, 10, 3), dtype=np.uint8)
        red = black.copy()
        red[:, :, 0] = 180
        self.assertEqual(0, fractional_digits([black, black]))
        self.assertEqual(2, fractional_digits([black, red, red]))
        self.assertIsNone(fractional_digits([red, red]))
        self.assertIsNone(fractional_digits([black, red, black]))

    def test_conflicting_single_votes_are_discarded(self):
        self.assertEqual([], rank_candidates([parse_candidate("123", 99), parse_candidate("127", 80)]))

    def test_invalid_upload(self):
        with self.assertRaises(HTTPException) as error:
            recognize(upload(b"broken"))
        self.assertEqual(400, error.exception.status_code)

    @patch("app.main.ocr_line", side_effect=RuntimeError("timeout"))
    def test_timeout(self, _):
        with self.assertRaises(HTTPException) as error:
            recognize(upload(png(plain_image("123"))))
        self.assertEqual(503, error.exception.status_code)

    @patch("app.main.ocr_line", return_value=("123", 95))
    def test_incomplete_drum_read_is_rejected(self, ocr):
        result = recognize(upload(png(drum_image("123456"))))
        self.assertFalse(result.candidates)
        self.assertTrue(result.warnings)
        self.assertLessEqual(ocr.call_count, 4)

    def test_real_ocr_with_decimal_drums_and_serial_number(self):
        image = drum_image("00078231")
        ImageDraw.Draw(image).text((100, 8), "9876543210", font=ImageFont.load_default(size=38), fill="black")
        response = recognize(upload(png(image))).model_dump(mode="json")
        candidate = response["candidates"][0]
        self.assertEqual("00078.231", candidate["raw_value"])
        self.assertEqual("78.231", candidate["normalized_value"])
        self.assertIsInstance(candidate["confidence"], str)
        self.assertTrue(candidate["ocr_text"])

    def test_real_ocr_with_black_drums(self):
        candidate = read_meter(drum_image("09514"))[0]
        self.assertEqual("09514", candidate.raw_value)

    def test_zero_is_a_valid_reading(self):
        candidate = read_meter(drum_image("00000000"))[0]
        self.assertEqual("00000.000", candidate.raw_value)
        self.assertEqual(Decimal("0"), candidate.normalized_value)

    def test_tilted_jpeg(self):
        buffer = io.BytesIO()
        drum_image("12345678").rotate(6, fillcolor="white").save(buffer, "JPEG", quality=88)
        candidate = read_meter(Image.open(buffer))[0]
        self.assertEqual("12345.678", candidate.raw_value)

    def test_real_ocr_without_windows(self):
        self.assertEqual(Decimal("12345.678"), read_meter(plain_image("12345,678"))[0].normalized_value)
        self.assertEqual([], read_meter(plain_image("123 456")))


def upload(content):
    return UploadFile(io.BytesIO(content), headers=Headers({"content-type": "image/png"}))


def png(image):
    buffer = io.BytesIO()
    image.save(buffer, format="PNG")
    return buffer.getvalue()


def plain_image(text):
    image = Image.new("RGB", (420, 100), "white")
    ImageDraw.Draw(image).text((25, 8), text, font=ImageFont.load_default(size=72), fill="black")
    return image


def drum_image(digits):
    image = Image.new("RGB", (480, 220), "white")
    draw = ImageDraw.Draw(image)
    for index, digit in enumerate(digits):
        x = 40 + 50 * index
        draw.rectangle((x, 70, x+35, 130), fill="#dddddd", outline="black", width=2)
        draw.text((x+5, 84), digit, font=ImageFont.load_default(size=40), fill="red" if index >= 5 else "black")
    return image
