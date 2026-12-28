"""Locate a row of regularly spaced mechanical digit windows."""

from math import atan, cos, degrees, sin

import cv2
import numpy as np
from PIL import Image


def vertical_edges(gray: np.ndarray) -> np.ndarray:
    lines = cv2.createLineSegmentDetector(cv2.LSD_REFINE_NONE).detect(gray)[0]
    if lines is None:
        return np.empty((0, 4))
    # OpenCV 4 returns (N, 1, 4), OpenCV 5 returns (N, 4).
    x, y, u, v = lines.reshape(-1, 4).T
    h = abs(v - y)
    keep = (h >= max(14, gray.shape[1] / 28)) & (abs(u - x) < h * 0.16)
    # Bound work on textured images. Opposite sides have opposite gradients.
    indices = np.flatnonzero(keep)
    indices = indices[np.argsort(-h[indices])[:100]]
    return np.column_stack(((x + u) / 2, (y + v) / 2, h, v > y))[indices]


def locate(gray: np.ndarray) -> tuple[float, float, float, float, float, int] | None:
    edges = vertical_edges(gray)
    # Downsampling suppresses fine print and joins broken window borders.
    if min(gray.shape) >= 160:
        for scale in (0.75, 0.5):
            small = cv2.resize(gray, None, fx=scale, fy=scale, interpolation=cv2.INTER_AREA)
            extra = vertical_edges(small)
            extra[:, :3] /= scale
            edges = np.vstack((edges, extra[:40]))
    ex, ey, eh, es = edges.T
    best, row = 0, None
    for left, cy, height, side in edges:
        if side:
            continue
        for right, end_y, end_h, end_side in edges:
            span = right - left
            if not end_side or not 0.72 < end_h / height < 1.35 or span < height * 2.4:
                continue
            slope = (end_y - cy) / span
            if abs(slope) > 0.14:
                continue
            size = (height + end_h) / 2
            aligned = (abs(ey - cy - slope * (ex - left)) < 0.16 * size) & (abs(eh - size) < 0.3 * size)
            for count in range(4, 13):
                pitch = span / (count - 0.3)
                if not 0.63 < pitch / size < 1.12:
                    continue
                # A window occupies roughly 70% of the distance between digits.
                positions = (ex - left) / pitch - 0.7 * es
                cells = np.rint(positions)
                matches = aligned & (abs(positions - cells) < 0.11) & (cells >= 0) & (cells < count)
                hits = np.unique(2 * cells[matches] + es[matches])
                if len(hits) < 1.2 * count or len(np.unique(hits // 2)) < count - 1:
                    continue
                # Barcode stripes also repeat, but many lie inside the cells.
                inside = aligned & (ex > left) & (ex < right)
                if np.count_nonzero(inside & ~matches) > np.count_nonzero(matches):
                    continue
                score = (len(hits) - 0.55 * count) * size
                if score > best:
                    best = score
                    row = (left, cy, slope, pitch, size, count)
    return row


def windows(image: Image.Image) -> list[np.ndarray] | None:
    rgb = np.asarray(image)
    row = locate(cv2.cvtColor(rgb, cv2.COLOR_RGB2GRAY))
    if row is None:
        return None
    left, cy, slope, pitch, height, count = row
    if abs(slope) > 0.08:
        # Recover outer windows lost to tilt. Accept a longer row only if
        # it covers the same location and has a similar digit spacing.
        angle = atan(slope)
        corrected = image.rotate(degrees(angle), Image.Resampling.BICUBIC)
        aligned = locate(np.asarray(corrected.convert("L")))
        if aligned is not None:
            start, y, tilt, step, _, total = aligned
            dx, dy = left - image.width / 2, cy - image.height / 2
            x0 = image.width / 2 + dx * cos(angle) + dy * sin(angle)
            y0 = image.height / 2 - dx * sin(angle) + dy * cos(angle)
            if (
                total > count and abs(tilt) < abs(slope)
                and abs(y - y0) < height / 3 and abs(step - pitch) < pitch / 5
                and start <= x0 + pitch / 2
                and start + total * step >= x0 + (count - 0.5) * pitch
            ):
                rgb = np.asarray(corrected)
                left, cy, slope, pitch, height, count = aligned
    patches = []
    for index in range(count):
        x = left + (index + 0.35) * pitch
        y = cy + slope * (x - left)
        patches.append(cv2.getRectSubPix(rgb, (round(0.55 * pitch), round(height)), (float(x), float(y))))
    return patches


def fractional_digits(patches: list[np.ndarray]) -> int | None:
    """Only a contiguous red suffix following black digits implies a fraction."""
    red = []
    for patch in patches:
        r, g, b = cv2.split(patch.astype(np.int16))
        red.append(np.mean(r - np.maximum(g, b) > 30) > 0.06)
    if not any(red):
        return 0
    start = red.index(True)
    if start == 0 or not all(red[start:]) or len(red) - start > 6:
        return None
    return len(red) - start


def isolate(patch: np.ndarray, threshold: int) -> np.ndarray | None:
    # Ignore the top shadow and the preceding digit. Green contrasts both
    # red and black ink against the light background of a drum.
    green = patch[round(len(patch) * 0.22):, :, 1]
    low, high = np.percentile(green, [5, 85])
    if high - low < 25:
        return None
    gray = np.clip((green - low) * 255 / (high - low), 0, 255).astype(np.uint8)
    _, _, stats, _ = cv2.connectedComponentsWithStats((gray < threshold).astype(np.uint8))
    if len(stats) < 2:
        return None
    x, y, w, h, _ = stats[1 + stats[1:, cv2.CC_STAT_AREA].argmax()]
    if h < len(gray) * 0.45 or w < gray.shape[1] * 0.12:
        return None
    return gray[y:y + h, x:x + w]


def looks_like_zero(digit: np.ndarray, threshold: int) -> bool:
    # A rolling zero can be open at the bottom. Require an arch above
    # two distinct vertical strokes with an empty middle.
    ink = cv2.resize(digit, (24, 40)) < threshold
    mid = ink[9:31]
    sides = mid[:, :7].any(1) & mid[:, 17:].any(1)
    return bool(ink[:9, 10:14].any() and np.mean(sides & ~mid[:, 10:14].any(1)) > 0.90)


def digit_line(patches: list[np.ndarray], threshold: int) -> tuple[int, Image.Image] | None:
    leading = 0
    digits = []
    for patch in patches:
        digit = isolate(patch, threshold)
        if digit is None:
            return None
        if leading == len(digits) and looks_like_zero(digit, threshold):
            leading += 1
        h, w = digit.shape
        scaled = cv2.resize(digit, (min(44, round(75 * w / h)), 75))
        digits.append(np.pad(scaled, ((0, 0), (7, 7)), constant_values=255))
    # For an all-zero display, require OCR evidence as for any other reading.
    if leading == len(digits):
        leading = 0
    return leading, Image.fromarray(np.pad(np.hstack(digits[leading:]), 16, constant_values=255))
