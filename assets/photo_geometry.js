// Coordinates are fractions of the source image, in ten-thousandths.
export const extent = 10000;
export const fullFrame = { left: 0, top: 0, width: extent, height: extent };
export const clamp = (value, max = extent) => Math.max(0, Math.min(max, value));

export function moveFrame(frame, dx, dy) {
    return {
        ...frame,
        left: clamp(frame.left + dx, extent - frame.width),
        top: clamp(frame.top + dy, extent - frame.height),
    };
}

export function frameBetween(x1, y1, x2, y2) {
    const width = Math.abs(x2 - x1);
    const height = Math.abs(y2 - y1);
    if (width < 100 || height < 100) return null;
    return { left: Math.min(x1, x2), top: Math.min(y1, y2), width, height };
}
