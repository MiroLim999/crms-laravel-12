r"""
flex_grid.py
Fit a ledger layout's grid onto a page whose printed rules are faint, broken
or curved: an old register scanned or photographed as it lies in the book.

detect_grid (line_markers.py) finds printed rules one by one: a rule must be
clearly darker than the paper along most of a 60-px window. On a worn page
most rules fail that test somewhere, and a page that curls near the spine
bends every rule. Then there is no table to fit, and Snap to table leaves the
markers where they were. Measured on copies of a synthetic birth register
made old (faded, curled, stained, blurred), a fade to 55% alone left
detect_grid with no rows on every page.

This module asks a different question. The layout already says how many rows
and columns the table has and how they are spaced, so it never has to find a
rule on its own: it lays the whole grid over the page and bends it until its
lines lie on as much faint line evidence as possible, all at once. A rule
that is missing over half its length still pulls on its line where it shows,
and its neighbours hold the rest in place.

    1. Line evidence (line_evidence): how much each pixel looks like part of a
       thin straight line, along rows and down columns, at any angle within a
       few degrees, without a threshold. Handwriting is masked out first (it is
       far darker than a faint rule, and would pull lines onto the writing),
       and the evidence is scaled by the local contrast, so a faded corner of
       the page counts as much as a crisp one.
    2. Global search: the layout turned, stretched and moved over the page;
       the placements whose row lines and column edges meet the most evidence
       are kept.
    3. Bending: from each kept placement a smooth displacement field (a few
       control points, coarse to fine) moves the grid's nodes onto the
       evidence; it is smooth, so one stain or a word cannot drag one line
       away from its neighbours. The placement with the most evidence wins.

Everything runs locally on the CPU in about a second (numpy and scipy). torch
is left out on purpose: Snap runs as a script of its own, and loading torch
alone took longer than all the work here.

fit_grid returns where every row line meets every column edge (the nodes),
and how strongly each line was seen. line_markers.snap_page turns those into
the Align step's markers: columns, row lines, each line's own tilt and its
bends at the column edges.
"""

import math
import os
import time
import weakref

import numpy as np

# The page is looked at this wide (pixels). Rules on a 2,016-px register page
# are 2-3 px thick; at 1,400 they are still about 2.
WORK_WIDTH = 1400

# The thin-line filter: a ridge this thick (sigma, pixels across), averaged
# this far along the line (sigma), at these angles (degrees from level).
RIDGE_SIGMA = 1.5
RIDGE_LENGTH = 13.0
RIDGE_ANGLES = np.arange(-7.0, 7.01, 1.4)

# Darker than this share below the local paper is ink, not print: a faint
# rule is a few per cent darker than its paper, handwriting tens of per cent.
INK_DARKNESS = 0.16
# Darkness counts up to this share: a dark stroke crossing a rule may not
# outshout the faint rest of it.
MAX_DARKNESS = 0.12
# Writing is masked this many pixels wider (at WORK_WIDTH) than its dark core.
INK_GROW = 2
# Whether the last step (refine_rows) runs.
REFINE = True

# Global search: the layout's own tilt give or take this much (degrees), its
# size give or take ROW/COLUMN_SCALE, moved up to SHIFT of the page's width.
SEARCH_TILT = 5.0
SEARCH_TILT_STEP = 0.5
SEARCH_SCALE = 0.10
SEARCH_SCALE_STEP = 0.01
# Rows and columns stretch together, within this of each other.
SCALE_AGREEMENT = 0.05
SEARCH_SHIFT = 0.08
# Placements refined (the best ones that differ by at least 0.4 of a row or column).
CANDIDATES = 3

# Bending, coarse to fine: blur of the evidence (pixels) and control points (rows, columns).
LEVELS = ((7.0, (4, 4)), (4.0, (5, 6)), (2.2, (7, 8)), (1.2, (9, 10)))
ITERATIONS = 60
# How strongly the displacement field resists bending (second differences).
SMOOTHNESS = 0.0022
# Points sampled along each line.
SAMPLES = 120
# The table's first and last row lines (the header's rule and the bottom
# border) are printed bolder than the rest and fix which row is which: they
# count this much extra in a placement's score.
FRAME_WEIGHT = 0.15
# A row's height above the first row line is the header, and below the last
# one the paper: a printed line found there means the grid sits a row or two
# off (evenly ruled rows repeat, so a grid one row off meets nearly as many
# lines). Evidence there counts against a placement this much.
OUTSIDE_WEIGHT = 0.15
# The grid is sent where the person (or the previous page) left it. Evenly
# ruled rows repeat, so on a badly faded page a grid a row or two off can meet
# almost as much evidence as the right one; moving it more than a quarter of a
# row from where it was costs this much per row.
PRIOR_WEIGHT = 0.03


def line_evidence(image):
    """(along rows, down columns, scale): line evidence maps 0..1 at WORK_WIDTH.

    `scale` is WORK_WIDTH over the page's width (page pixels times scale are
    map pixels).
    """
    from PIL import Image
    from scipy import fft, ndimage

    image = image.convert("RGB")
    scale = WORK_WIDTH / image.width
    small = image.resize((WORK_WIDTH, max(1, round(image.height * scale))), Image.LANCZOS)
    rgb = np.asarray(small, dtype=np.float32)
    # A red or brown rule on yellowed paper is darkest in green (as _rule_grey).
    grey = np.minimum(rgb @ np.array([0.299, 0.587, 0.114], np.float32), rgb[..., 1])
    paper = ndimage.gaussian_filter(ndimage.grey_closing(ndimage.gaussian_filter(grey, 0.7), size=(17, 17)), 8)
    darkness = 1.0 - grey / np.maximum(paper, 1.0)

    # Handwriting: much darker than any faint rule, and not on a printed rule
    # the ordinary rule test can already see.
    from line_markers import _rule_pixels

    h_rule, v_rule = _rule_pixels(np.clip(grey, 0, 255).astype(np.uint8))
    printed = h_rule | v_rule
    ink = (darkness > INK_DARKNESS) & ~ndimage.binary_dilation(printed, iterations=2)
    ink = ndimage.binary_dilation(ink, iterations=INK_GROW) & ~ndimage.binary_dilation(printed, iterations=1)
    # Masked ink is unknown, not blank: it takes its surroundings' darkness, so a
    # rule running under a word stays one line.
    clipped = np.where(ink, 0.0, np.clip(darkness, 0.0, MAX_DARKNESS)).astype(np.float32)
    seen = (~ink).astype(np.float32)
    around = ndimage.uniform_filter(clipped, 15) / np.maximum(ndimage.uniform_filter(seen, 15), 0.1)
    signal = np.where(ink, around, clipped).astype(np.float32)

    height, width = signal.shape
    kernels_h = _ridge_kernels(vertical=False)
    kernels_v = _ridge_kernels(vertical=True)
    pad = max(kernels_h.shape[1], kernels_h.shape[2])
    shape = (fft.next_fast_len(height + pad), fft.next_fast_len(width + pad))
    spectrum = fft.rfft2(signal, shape, workers=-1)

    def kernel_spectrum(kernel):
        """rfft2 of a kernel padded to `shape`, without transforming its empty rows."""
        return fft.fft(fft.rfft(kernel, shape[1], axis=1), shape[0], axis=0, workers=-1)

    maps = []
    for kernels in (kernels_h, kernels_v):
        kh, kw = kernels.shape[1:]
        best = None
        for kernel in kernels:
            response = fft.irfft2(spectrum * kernel_spectrum(kernel), shape, workers=-1)
            response = response[kh // 2:kh // 2 + height, kw // 2:kw // 2 + width]
            best = response if best is None else np.maximum(best, response, out=best)
        best = np.maximum(best, 0.0).astype(np.float32)
        # Scaled by the contrast around it (over some 60 px), so faded and crisp
        # parts of the page count alike.
        energy = ndimage.zoom(ndimage.gaussian_filter(ndimage.zoom(best * best, 0.25, order=1), 15),
                              (height / max(1, round(height * 0.25)), width / max(1, round(width * 0.25))), order=1)
        energy = energy[:height, :width]
        if energy.shape != best.shape:
            energy = np.pad(energy, ((0, height - energy.shape[0]), (0, width - energy.shape[1])), mode="edge")
        maps.append(np.clip(best / (np.sqrt(np.maximum(energy, 0.0)) + 0.0015) / 3.0, 0.0, 1.0).astype(np.float32))
    return maps[0], maps[1], scale


def _ridge_kernels(vertical):
    """A bank of zero-mean thin-ridge filters (a dark line on light paper scores high)."""
    half_across, half_along = 8, 30
    y, x = np.mgrid[-half_across:half_across + 1, -half_along:half_along + 1].astype(np.float32)
    kernels = []
    for degrees in RIDGE_ANGLES:
        theta = math.radians(degrees)
        across = y * math.cos(theta) - x * math.sin(theta)
        along = x * math.cos(theta) + y * math.sin(theta)
        sigma = RIDGE_SIGMA
        kernel = (1 - across ** 2 / sigma ** 2) * np.exp(-across ** 2 / (2 * sigma ** 2)) \
            * np.exp(-along ** 2 / (2 * RIDGE_LENGTH ** 2))
        kernel -= kernel.mean()
        kernel /= np.abs(kernel).sum()
        kernels.append(kernel.T if vertical else kernel)
    return np.stack(kernels).astype(np.float32)


_blurred_maps = {}


def blurred(evidence_map, down=0.0, across=0.0):
    """`evidence_map` gaussian-blurred by these sigmas. Kept as long as the map
    itself is: a snap asks for the same few blurs several times over."""
    from scipy import ndimage

    key = (id(evidence_map), down, across)
    kept = _blurred_maps.get(key)
    if kept is not None and kept[0]() is evidence_map:
        return kept[1]
    result = ndimage.gaussian_filter(evidence_map, (down, across))
    result.setflags(write=False)
    _blurred_maps[key] = (weakref.ref(evidence_map, lambda _: _blurred_maps.pop(key, None)), result)
    return result


def _blur_together(wanted):
    """Several blurs at once ((map, down, across) each): scipy lets the cores share them."""
    from concurrent.futures import ThreadPoolExecutor

    with ThreadPoolExecutor(max(1, min(4, os.cpu_count() or 1))) as pool:
        return list(pool.map(lambda w: blurred(*w), wanted))


def _turned_back(picture, angle, top, bottom):
    """Rows top..bottom of picture.rotate(angle, BILINEAR), without turning the rest."""
    from PIL import Image

    width, height = picture.size
    radians = -math.radians(angle)
    a, b = round(math.cos(radians), 15), round(math.sin(radians), 15)
    d, e = round(-math.sin(radians), 15), round(math.cos(radians), 15)
    cx, cy = width / 2.0, height / 2.0
    c, f = a * -cx + b * -cy + cx, d * -cx + e * -cy + cy
    return np.asarray(picture.transform((width, bottom - top), Image.AFFINE,
                                        (a, b, c + b * top, d, e, f + e * top), resample=Image.BILINEAR))


_column_searches = {}


def _column_search(v_map, xs, tilt, scales, shifts):
    """[(angle, scores)]: how well the column edges meet the page's column rules at
    each turn, stretch and shift. page_rows and _placements both look at these."""
    from PIL import Image

    key = (id(v_map), xs.tobytes(), float(tilt))
    kept = _column_searches.get(key)
    if kept is not None and kept[0]() is v_map:
        return kept[1]
    height = v_map.shape[0]
    top, bottom = int(0.2 * height), int(0.9 * height)
    picture = Image.fromarray(blurred(v_map, 0, 3))
    found = []
    for turn in np.arange(-SEARCH_TILT, SEARCH_TILT + 1e-6, SEARCH_TILT_STEP):
        angle = tilt + turn
        profile = _turned_back(picture, angle, top, bottom).mean(0)
        found.append((float(angle), _profile_scores(profile, xs, scales, shifts)))
    _column_searches[key] = (weakref.ref(v_map, lambda _: _column_searches.pop(key, None)), found)
    return found


def _bilinear(flat, stride, limits, x, y):
    """Samples of a zero-padded map (see _padded) at (x, y), with their slopes: (value, d/dx, d/dy)."""
    x = np.clip(x + 2.0, 0.0, limits[0])
    y = np.clip(y + 2.0, 0.0, limits[1])
    x0, y0 = x.astype(np.intp), y.astype(np.intp)
    fx, fy = x - x0, y - y0
    at = y0 * stride + x0
    a, b = flat.take(at), flat.take(at + 1)
    at += stride
    c, d = flat.take(at), flat.take(at + 1)
    top, low = a + (b - a) * fx, c + (d - c) * fx
    return top + (low - top) * fy, (b - a) * (1 - fy) + (d - c) * fy, low - top


def _padded(evidence_map):
    """A map ready for _bilinear: two empty pixels all round, so off the page is zero and flat."""
    height, width = evidence_map.shape
    wide = np.zeros((height + 4, width + 4), np.float32)
    wide[2:-2, 2:-2] = evidence_map
    return wide.ravel(), width + 4, (width + 2.0, height + 2.0)


def _cubic_weights(at, size):
    """Matrix (len(at), size): cubic interpolation (a = -0.75, the edge values held
    beyond the ends) of `size` control points spread over -1..1, at `at`."""
    position = (np.asarray(at, float) + 1) / 2 * (size - 1)
    base = np.floor(position)
    t = position - base
    a = -0.75
    far = lambda s: ((a * s - 5 * a) * s + 8 * a) * s - 4 * a  # noqa: E731  (1 <= s < 2)
    near = lambda s: ((a + 2) * s - (a + 3)) * s * s + 1  # noqa: E731  (0 <= s < 1)
    weights = np.zeros((len(position), size))
    rows = np.arange(len(position))
    for step, part in ((-1, far(t + 1)), (0, near(t)), (1, near(1 - t)), (2, far(2 - t))):
        np.add.at(weights, (rows, np.clip(base + step, 0, size - 1).astype(int)), part)
    return weights


def _bend(starts, frames, maps):
    """The displacement fields (candidates, 2, control rows, control columns) that move
    the grid's lines onto the most evidence, coarse to fine.

    `starts`: (row points, column points) of every candidate, map pixels:
    (candidates, 2, row lines, SAMPLES) and (candidates, 2, column edges, SAMPLES).
    `frames`: where they lie in the layout's frame (-1..1): (across, rows' y, down, columns' x).
    `maps`: per level of LEVELS, the (rows, columns) evidence.

    The field is linear in its control points, and the points lie on a grid, so
    moving them is two small matrix products (Wy C Wx'); Adam climbs the evidence
    less SMOOTHNESS times the field's second differences, its slopes worked out by hand.
    """
    base_rows, base_columns = starts
    across, rows_y, down, columns_x = frames
    count = len(base_rows)
    control = None
    for (blur, size), (row_map, column_map) in zip(LEVELS, maps):
        high, wide = size
        if control is None:
            control = np.zeros((count, 2, high, wide))
        else:
            # The coarser field, read at the finer control points.
            control = _cubic_weights(np.linspace(-1, 1, high), control.shape[2]) @ control \
                @ _cubic_weights(np.linspace(-1, 1, wide), control.shape[3]).T
        row_y, row_x = _cubic_weights(rows_y, high), _cubic_weights(across, wide)
        column_y, column_x = _cubic_weights(down, high), _cubic_weights(columns_x, wide)
        second_y, second_x = np.diff(np.eye(high), 2, axis=0), np.diff(np.eye(wide), 2, axis=0)
        stiff_y = SMOOTHNESS * 2 / (2 * (high - 2) * wide) * second_y.T @ second_y
        stiff_x = SMOOTHNESS * 2 / (2 * high * (wide - 2)) * second_x.T @ second_x
        row_flat, column_flat = _padded(row_map), _padded(column_map)
        row_share = 1.0 / base_rows[0, 0].size
        column_share = 1.0 / base_columns[0, 0].size
        rate = 0.35 * blur ** 0.5 + 0.1
        mean, square = np.zeros_like(control), np.zeros_like(control)
        for step in range(1, ITERATIONS + 1):
            moved = base_rows + row_y @ control @ row_x.T
            _, gx, gy = _bilinear(*row_flat, moved[:, 0], moved[:, 1])
            slope = -row_share * (row_y.T @ np.stack([gx, gy], 1) @ row_x)
            moved = base_columns + np.swapaxes(column_y @ control @ column_x.T, 2, 3)
            _, gx, gy = _bilinear(*column_flat, moved[:, 0], moved[:, 1])
            slope -= column_share * (column_y.T @ np.swapaxes(np.stack([gx, gy], 1), 2, 3) @ column_x)
            slope += stiff_y @ control + control @ stiff_x
            mean = 0.9 * mean + 0.1 * slope
            square = 0.999 * square + 0.001 * slope * slope
            control = control - rate / (1 - 0.9 ** step) * mean \
                / (np.sqrt(square) / math.sqrt(1 - 0.999 ** step) + 1e-8)
    return control


def _displacement(control, frame_points):
    """The field of one candidate (2, control rows, control columns) at scattered frame points (n, 2)."""
    wy = _cubic_weights(frame_points[:, 1], control.shape[1])
    wx = _cubic_weights(frame_points[:, 0], control.shape[2])
    return np.einsum("ni,cij,nj->nc", wy, control, wx, optimize=True)


def _profile_scores(profile, positions, scales, shifts, outside=None):
    """For each scale (about the positions' middle) and shift: the mean of `profile` at the moved positions,
    less OUTSIDE_WEIGHT times its sum at the `outside` positions (moved the same way)."""
    index = np.arange(len(profile))
    middle = positions.mean()
    out = []
    for scale in scales:
        moved = (positions - middle) * scale + middle
        values = np.interp((moved[:, None] + shifts[None, :]).ravel(), index, profile, left=0.0, right=0.0)
        score = values.reshape(len(moved), -1).mean(0)
        if outside is not None:
            away = (np.asarray(outside) - middle) * scale + middle
            beyond = np.interp((away[:, None] + shifts[None, :]).ravel(), index, profile, left=0.0, right=0.0)
            score = score - OUTSIDE_WEIGHT * beyond.reshape(len(away), -1).sum(0)
        out.append(score)
    return np.array(out)


def _homography(source, target):
    """3x3 matrix taking four source points onto four target points."""
    rows, values = [], []
    for (x, y), (u, v) in zip(source, target):
        rows.append([x, y, 1, 0, 0, 0, -u * x, -u * y])
        rows.append([0, 0, 0, x, y, 1, -v * x, -v * y])
        values += [u, v]
    h = np.linalg.solve(np.array(rows, float), np.array(values, float))
    return np.append(h, 1.0).reshape(3, 3)


def _apply_homography(h, x, y):
    x = np.asarray(x, float)
    y = np.asarray(y, float)
    w = h[2, 0] * x + h[2, 1] * y + h[2, 2]
    return (h[0, 0] * x + h[0, 1] * y + h[0, 2]) / w, (h[1, 0] * x + h[1, 1] * y + h[1, 2]) / w


def outline_map(corners, edge_points=None):
    """The table's outline as clicked: a function taking (u, v) in the unit
    square (0, 0 top-left, 1, 1 bottom-right) to page points.

    `corners`: top-left, top-right, bottom-right, bottom-left. Without
    `edge_points` the outline is the four corners' perspective (a homography).
    `edge_points`: extra dots a person put on the outline where the page curls,
    each taken onto the side it is nearest. Each side then runs through its
    dots: how far each dot is from the straight side is spread smoothly along
    the side (nothing at its corners), and across the table from one side to
    the opposite one (a Coons patch), so a curled page's lines start curled.
    """
    corners = np.asarray(corners, float)
    h = _homography([(0, 0), (1, 0), (1, 1), (0, 1)], corners)
    if edge_points is None or len(edge_points) == 0:
        def straight(u, v):
            return _apply_homography(h, u, v)
        # Where along each side (top, right, bottom, left) a dot was put: none.
        straight.side_points = [[], [], [], []]
        return straight

    from scipy.interpolate import PchipInterpolator

    inverse = np.linalg.inv(h)
    # Per side (top, right, bottom, left): (where along it 0..1, its dot's offset from the straight side).
    sides = [[], [], [], []]
    for x, y in np.asarray(edge_points, float):
        u, v = (float(value) for value in _apply_homography(inverse, x, y))
        side = int(np.argmin([abs(v), abs(1 - u), abs(1 - v), abs(u)]))
        t = u if side in (0, 2) else v
        if not 0.01 < t < 0.99:
            continue  # On a corner: the corner itself is moved instead.
        straight = [(t, 0.0), (1.0, t), (t, 1.0), (0.0, t)][side]
        bx, by = _apply_homography(h, *straight)
        sides[side].append((t, x - float(bx), y - float(by)))

    curves = []
    for dots in sides:
        dots.sort()
        kept = [(0.0, 0.0, 0.0)]
        for dot in dots:
            if dot[0] - kept[-1][0] > 1e-3:
                kept.append(dot)
        if 1.0 - kept[-1][0] <= 1e-3:
            kept.pop()
        kept.append((1.0, 0.0, 0.0))
        if len(kept) <= 2:
            curves.append(None)
            continue
        ts = np.array([dot[0] for dot in kept])
        offsets = np.array([dot[1:] for dot in kept])
        # Through every dot without overshooting between them.
        curves.append(PchipInterpolator(ts, offsets, axis=0))

    def offset(curve, t):
        if curve is None:
            return np.zeros(t.shape + (2,))
        return curve(np.clip(t, 0.0, 1.0))

    def mapped(u, v):
        u = np.asarray(u, float)
        v = np.asarray(v, float)
        x, y = _apply_homography(h, u, v)
        top, right, bottom, left = (offset(curve, t) for curve, t in zip(curves, (u, v, u, v)))
        moved = ((1 - v)[..., None] * top + v[..., None] * bottom
                 + (1 - u)[..., None] * left + u[..., None] * right)
        return x + moved[..., 0], y + moved[..., 1]

    # Where along each side (0..1: top and bottom left to right, the sides top to bottom) a dot was put.
    mapped.side_points = [[dot[0] for dot in dots] for dots in sides]
    return mapped


def _placements(h_map, v_map, xs, ys, tilt):
    """The best few ways to lay the grid on the page: (score, mapper) pairs.

    A mapper takes layout pixels (map scale) to page pixels (map scale): the
    layout turned `angle` degrees clockwise about the page's centre,
    stretched about its own middle and moved.
    """
    from PIL import Image

    height, width = h_map.shape
    cx, cy = width / 2, height / 2
    picture_h = Image.fromarray(blurred(h_map, 3, 0))
    shifts = np.arange(-SEARCH_SHIFT * width, SEARCH_SHIFT * width + 1e-6, 2.0 * width / WORK_WIDTH)
    scales = np.arange(1 - SEARCH_SCALE, 1 + SEARCH_SCALE + 1e-6, SEARCH_SCALE_STEP)
    pitch = float(np.median(np.diff(ys)))
    outside = np.array([ys[0] - pitch, ys[-1] + pitch])
    x_middle, y_middle = float(np.mean(xs)), float(np.mean(ys))
    found = []
    for angle, columns in _column_search(v_map, xs, tilt, scales, shifts):
        # Turning the page back by `angle` levels a table turned `angle` clockwise.
        level_h = np.asarray(picture_h.rotate(angle, resample=Image.BILINEAR))
        rows = _profile_scores(level_h[:, int(0.1 * width):int(0.9 * width)].mean(1), ys, scales, shifts,
                               outside=outside)
        column_best = columns.max(1)
        for i, sy in enumerate(scales):
            near = [j for j in range(len(scales)) if abs(scales[j] - sy) <= SCALE_AGREEMENT + 1e-9]
            j = max(near, key=lambda k: column_best[k])
            # How many rows the first row line moves at the table's middle (turned about the page's centre).
            first = (ys[0] - y_middle) * sy + y_middle + shifts - cy
            moved = (x_middle - cx) * math.sin(math.radians(angle)) + first * math.cos(math.radians(angle)) + cy - ys[0]
            total = rows[i] - PRIOR_WEIGHT * np.maximum(0.0, np.abs(moved) / pitch - 0.25)
            for k in np.argsort(-total)[:6]:
                found.append((float(total[k] + column_best[j]), float(angle), float(sy), float(shifts[k]),
                              float(scales[j]), float(shifts[int(columns[j].argmax())])))
    found.sort(key=lambda c: -c[0])
    pitch_y = float(np.median(np.diff(ys))) if len(ys) > 1 else 20.0
    pitch_x = float(np.median(np.diff(xs))) if len(xs) > 1 else 20.0
    picked = []
    for candidate in found:
        if all(abs(candidate[3] - p[3]) > 0.4 * pitch_y or abs(candidate[5] - p[5]) > 0.4 * pitch_x for p in picked):
            picked.append(candidate)
        if len(picked) >= CANDIDATES:
            break

    def mapper(candidate):
        _, angle, sy, ty, sx, tx = candidate
        r = math.radians(angle)
        cos, sin = math.cos(r), math.sin(r)

        def to_page(x, y):
            dx = (np.asarray(x, float) - x_middle) * sx + x_middle + tx - cx
            dy = (np.asarray(y, float) - y_middle) * sy + y_middle + ty - cy
            return dx * cos - dy * sin + cx, dx * sin + dy * cos + cy
        return to_page

    return [(c[0], mapper(c), {"tilt": c[1], "row_scale": c[2], "column_scale": c[4]}) for c in picked]


# Rows read off the page (page_rows): the table's width is cut into this many
# strips, whose rules are lined up one strip after the next.
ROW_STRIPS = 28
# Sliding a strip by a map pixel costs this much: where there is nothing to meet
# (below the table, where the paper's torn edge runs) it follows its neighbours.
SLIDE_COST = 0.0015
# Row heights looked for: from this many map pixels up to this share of the page.
MIN_ROW_HEIGHT = 12
MAX_ROW_HEIGHT = 0.25
# A repeat this strong, against the strongest one, can be the row height (the
# smallest such repeat is: two rows repeat as well as one).
ROW_REPEAT = 0.5
# Going from one row line to the next: a row may differ this much from the row
# height. It costs ROW_UNEVEN times its difference from the row before it,
# squared, and ROW_DRIFT times that from the row height (in row heights): rows
# get shorter down a page photographed at a slant, but little by little.
ROW_GAP = 0.28
ROW_UNEVEN = 8.0
ROW_DRIFT = 2.0
# Fainter than this share of the page's median line, and further than this share
# of a row from where the good lines around it say it should be: not its rule.
ROW_GOOD = 0.85
ROW_STRAY = 0.12
# What a row line is worth when it is printed, and costs when nothing is there.
# One missing rule costs more than the line beyond it is worth, so a header
# band (no rules across it) ends the rows, while a faded rule within the table
# (several good lines beyond it) does not.
# It counts as printed from ROW_SEEN of a typical line on.
ROW_SEEN = 0.6
ROW_PRINTED = 0.6
ROW_MISSING = 1.2
# A header one row tall reads as a row; the layout's own first row line says it
# is not. Starting further from it than half a layout row costs this per row.
ROW_START = 0.7
# This close to the page's top or bottom edge (map pixels) nothing is a rule.
PAGE_EDGE = 5
# Not read off the page: fewer rows than this, or more missing rules than this share.
MIN_PAGE_ROWS = 3
MAX_MISSING_ROWS = 0.15


def _row_height(strips):
    """The height (map pixels) the strips' rules repeat at, or None."""
    from scipy import ndimage

    height = strips.shape[1]
    centred = strips - ndimage.uniform_filter1d(strips, 161, axis=1)
    spectrum = np.fft.rfft(centred, 2 * height, axis=1)
    repeat = np.fft.irfft(np.abs(spectrum) ** 2, axis=1)[:, :height].mean(0)
    # A longer lag has fewer pairs to add up.
    repeat = repeat * height / np.maximum(height - np.arange(height), 0.4 * height)
    lags = [k for k in range(MIN_ROW_HEIGHT, int(MAX_ROW_HEIGHT * height))
            if repeat[k] > 0 and repeat[k] >= repeat[max(0, k - 3):k + 4].max()]
    if not lags:
        return None
    strongest = max(repeat[k] for k in lags)
    return float(next(k for k in lags if repeat[k] >= ROW_REPEAT * strongest))


def _line_up(strips, pitch):
    """How far each strip's rules lie below the middle strip's, at every height.

    Strip by strip outwards from the middle, each is slid (differently at
    different heights: a page curls more at its foot than its head, or the
    other way round) onto the ones before it. Neighbouring strips' rules are
    far less than half a row apart, so the rows cannot be mixed up even where
    the curl adds up to more than a row across the page.
    """
    from scipy import ndimage

    count, height = strips.shape
    block = 4
    blocks = height // block
    y = np.arange(height)
    centres = (np.arange(blocks) + 0.5) * block - 0.5

    shifts = np.arange(-max(2.0, 0.4 * pitch), max(2.0, 0.4 * pitch) + 1e-6, 1.0)
    smooth = 1.5 * pitch / block
    drops = np.zeros((count, height))
    middle = count // 2
    for direction in (1, -1):
        reference = strips[middle].copy()
        before, trend = np.zeros(height), np.zeros(height)
        s = middle + direction
        while 0 <= s < count:
            base = before + trend
            meet = np.stack([reference * np.interp(y + base + shift, y, strips[s]) for shift in shifts])
            meet = meet[:, :blocks * block].reshape(len(shifts), blocks, block).mean(2)
            meet = ndimage.gaussian_filter1d(meet, smooth, axis=1) - SLIDE_COST * np.abs(shifts)[:, None]
            weight = np.maximum(meet.max(0) - np.median(meet, 0), 1e-6)
            step = ndimage.gaussian_filter1d(shifts[meet.argmax(0)] * weight, smooth) \
                / ndimage.gaussian_filter1d(weight, smooth)
            moved = base + np.interp(y, centres, step)
            trend = 0.5 * trend + 0.5 * (moved - before)
            before = moved
            drops[s] = moved
            reference = 0.7 * reference + 0.3 * np.interp(y + moved, y, strips[s])
            s += direction
    return drops


def _row_run(profile, pitch, first=None, first_pitch=None):
    """The best run of about evenly spaced lines in a profile.

    Returns (positions, how much each is printed, 0..1 of a typical line).
    """
    height = len(profile)
    half = max(2, int(0.5 * pitch))
    near = max(1, int(0.15 * pitch))

    def a_row_away(k):
        """The stronger line a row above or below k (the weaker of it and k's own)."""
        away = [profile[max(0, c - near):c + near + 1] for c in (int(k - pitch), int(k + pitch))]
        return min(profile[k], max((part.max() for part in away if len(part)), default=0.0))

    # A typical line: one with another a row away. The frame's bold rules on
    # their own would make every faint row rule look missing.
    tops = sorted((a_row_away(k) for k in range(2, height - 2)
                   if profile[k] >= profile[max(0, k - half):k + half + 1].max()), reverse=True)
    if not tops:
        return [], []
    typical = float(np.median(tops[:max(3, int(0.3 * height / pitch))]))
    if typical <= 0:
        return [], []
    seen = np.minimum(profile / typical, 1.0)
    worth = np.where(seen >= ROW_SEEN, (seen - ROW_SEEN) / (1 - ROW_SEEN) * ROW_PRINTED,
                     (seen - ROW_SEEN) / ROW_SEEN * ROW_MISSING)
    gaps = np.arange(max(3, math.ceil((1 - ROW_GAP) * pitch)), int((1 + ROW_GAP) * pitch) + 1)
    drift = ROW_DRIFT * ((gaps - pitch) / pitch) ** 2
    uneven = ROW_UNEVEN * ((gaps[:, None] - gaps[None, :]) / pitch) ** 2
    start = np.zeros(height)
    if first is not None:
        start = -ROW_START * np.maximum(0.0, np.abs(np.arange(height) - first) / first_pitch - 0.5)
    # reached[y, g]: the best run whose last row is gaps[g] tall and ends at y; came[y, g]: the
    # row before it (an index into gaps), or -1 when it is the first.
    reached = np.full((height, len(gaps)), -np.inf)
    came = np.full((height, len(gaps)), -1)
    # The first row: nothing to differ from but the row height.
    first_row = ROW_UNEVEN * ((gaps - pitch) / pitch) ** 2
    for y in range(int(gaps[0]), height):
        fits = int(np.searchsorted(gaps, y, side="right"))  # gaps are in order: these reach no higher than the top
        above = y - gaps[:fits]
        before = reached[above] - uneven[:fits]
        k = before.argmax(1)
        carried = before[np.arange(fits), k]
        alone = start[above] + worth[above] - first_row[:fits]
        follows = carried > alone
        reached[y, :fits] = np.where(follows, carried, alone) + worth[y] - drift[:fits]
        came[y, :fits] = np.where(follows, k, -1)
    y, g = np.unravel_index(int(reached.argmax()), reached.shape)
    if not np.isfinite(reached[y, g]):
        return [], []
    run = [int(y)]
    while g >= 0:
        y, g = run[-1] - int(gaps[g]), int(came[run[-1], g])
        run.append(int(y))
    run.reverse()
    values = [float(seen[k]) for k in run]

    # A line fainter than the rest and out of step with the good lines around
    # it is writing, where the rule itself has gone.
    good = [k for k, value in enumerate(values) if value >= ROW_GOOD * float(np.median(values))]
    if len(good) >= 2:
        even = np.interp(np.arange(len(run)), good, [run[k] for k in good])
        values = [0.0 if good[0] < k < good[-1] and abs(run[k] - even[k]) > ROW_STRAY * pitch else value
                  for k, value in enumerate(values)]
    # A line with nothing printed lies evenly between its printed neighbours.
    printed = [k for k, value in enumerate(values) if value >= ROW_SEEN]
    if len(printed) >= 2:
        run = [float(y) for y in np.interp(np.arange(len(run)), printed, [run[k] for k in printed])]
    return run, values


def page_rows(evidence, xs, ys, tilt=0.0):
    """The page's own rows, however many and however tall, or None.

    fit_grid bends the layout's rows onto the page, give or take 10% of their
    height: a page ruled for 20 rows where the layout has 12 has no place for
    them, and the 12 are bent onto whichever of its rules are nearest. Here
    the rows are read off the page instead: the layout only says where the
    table lies across the page (`xs`, its column edges) and about where its
    rows begin (`ys`), in page pixels.

    The columns are placed first (turned, stretched and moved). The table's
    width is then cut into strips, the height at which their rules repeat is
    the row height (_row_height: it does not matter that a curled page's
    strips lie at different heights), the strips are lined up (_line_up), and
    in the profile of them all the row lines are the best run of evenly
    spaced rules (_row_run). A header or the paper below has none.

    Returns {"ys": row lines (page pixels, at the table's middle), "pitch",
    "seen": how much each is printed (0..1), "start": where fit_grid should
    start from (its `start`), "column_scale", "tilt"}.
    """
    from PIL import Image
    from scipy import ndimage

    h_map, v_map, scale = evidence
    height, width = h_map.shape
    xs = np.asarray(sorted(float(x) for x in xs)) * scale
    ys = np.asarray(sorted(float(y) for y in ys)) * scale
    cx, cy = width / 2, height / 2
    middle = float(xs.mean())

    # The columns alone, as _placements finds them.
    shifts = np.arange(-SEARCH_SHIFT * width, SEARCH_SHIFT * width + 1e-6, 2.0 * width / WORK_WIDTH)
    scales = np.arange(1 - SEARCH_SCALE, 1 + SEARCH_SCALE + 1e-6, SEARCH_SCALE_STEP)
    placed = None
    for angle, scores in _column_search(v_map, xs, tilt, scales, shifts):
        i, j = np.unravel_index(int(scores.argmax()), scores.shape)
        if placed is None or scores[i, j] > placed[0]:
            placed = (float(scores[i, j]), float(angle), float(scales[i]), float(shifts[j]))
    _, angle, stretch, moved = placed
    left, right = [(x - middle) * stretch + middle + moved for x in (xs[0], xs[-1])]

    level = np.asarray(Image.fromarray(h_map).rotate(angle, resample=Image.BILINEAR))
    edges = np.linspace(max(0.0, left), min(float(width), right), ROW_STRIPS + 1)
    if edges[-1] - edges[0] < 4 * ROW_STRIPS:
        return None
    strips = np.stack([level[:, int(a):max(int(a) + 1, int(b))].mean(1) for a, b in zip(edges[:-1], edges[1:])])
    strips = ndimage.gaussian_filter1d(strips, 1.0, axis=1)
    centres = (edges[:-1] + edges[1:]) / 2

    pitch = _row_height(strips)
    if pitch is None:
        return None
    drops = _line_up(strips, pitch)
    y = np.arange(height)
    profile = np.mean([np.interp(y + drops[s], y, strips[s], left=0.0, right=0.0)
                       for s in range(ROW_STRIPS)], axis=0)
    profile = ndimage.gaussian_filter1d(profile, 1.2)
    # The picture's own edge looks like a line, and is not one.
    profile[:PAGE_EDGE] = profile[-PAGE_EDGE:] = 0.0
    run, seen = _row_run(profile, pitch, first=float(ys[0]), first_pitch=float(np.median(np.diff(ys))))
    if len(run) < MIN_PAGE_ROWS + 1 or np.mean(np.asarray(seen) < ROW_SEEN) > MAX_MISSING_ROWS:
        return None

    cos, sin = math.cos(math.radians(angle)), math.sin(math.radians(angle))

    def start(x, at):
        x = (np.asarray(x, float) - middle) * stretch + middle + moved
        at = np.asarray(at, float)
        strip = np.interp(x, centres, np.arange(ROW_STRIPS))
        drop = ndimage.map_coordinates(drops, [strip, np.clip(at, 0, height - 1)], order=1, mode="nearest")
        dx, dy = x - cx, at + drop - cy
        return dx * cos - dy * sin + cx, dx * sin + dy * cos + cy

    return {
        "ys": [float(k) / scale for k in run],
        "pitch": float(np.median(np.diff(run))) / scale,
        "seen": seen,
        "start": start,
        "column_scale": stretch,
        "tilt": angle,
    }


# count_rows: a row line may sit this share of a row off where even spacing puts
# it (rows ruled by hand differ), and the outline is read this share beyond its
# top and bottom (a corner clicked a little off its rule).
COUNT_REACH = 0.18
COUNT_PAD = 0.03


def count_rows(image, corners, edge_points=None, evidence=None, most=200):
    """How many rows lie between the outline's top and bottom (the first and
    last row lines, as clicked), read off the page's printed rules; or None
    when there are none to read.

    The table is straightened along the outline (outline_map) and cut into
    strips; the height its rules repeat at is the row height (_row_height),
    the strips are lined up where the outline did not undo a curl (_line_up),
    and of the counts near "the table's height over the row height" the one
    whose evenly spaced lines meet the most rule, and the least between, wins
    (half or twice the rows each leave half their lines on paper).
    """
    from scipy import ndimage

    h_map, _, scale = evidence if evidence is not None else line_evidence(image)
    corners = np.asarray(corners, float) * scale
    outline = outline_map(corners, None if edge_points is None else np.asarray(edge_points, float) * scale)
    # One sample per map pixel down the table, as tall as its sides.
    height = 0.5 * (np.hypot(*(corners[3] - corners[0])) + np.hypot(*(corners[2] - corners[1])))
    down = max(60, int(round(height * (1 + 2 * COUNT_PAD))))
    v = np.linspace(-COUNT_PAD, 1 + COUNT_PAD, down)
    per_strip = 6
    u = np.linspace(0.02, 0.98, ROW_STRIPS * per_strip)
    uu, vv = np.meshgrid(u, v)
    px, py = outline(uu.ravel(), vv.ravel())
    level = _bilinear(*_padded(h_map), px, py)[0].reshape(down, len(u))
    strips = level.reshape(down, ROW_STRIPS, per_strip).mean(2).T
    strips = ndimage.gaussian_filter1d(strips, 1.0, axis=1)

    top = COUNT_PAD / (1 + 2 * COUNT_PAD) * (down - 1)
    bottom = (1 + COUNT_PAD) / (1 + 2 * COUNT_PAD) * (down - 1)
    span = bottom - top
    pitch = _row_height(strips)
    if pitch is not None:
        drops = _line_up(strips, pitch)
        # Lined up on the two end strips, not the middle one: they run from the
        # corners themselves, where the first and last row lines are, while the
        # middle of a page curled past four corners sags below the outline.
        drops = drops - (drops[0] + drops[-1]) / 2
        y = np.arange(down)
        profile = np.mean([np.interp(y + drops[s], y, strips[s], left=0.0, right=0.0)
                           for s in range(ROW_STRIPS)], axis=0)
        guess = span / pitch
        counts = range(max(1, int(guess * 0.7)), min(most, int(math.ceil(guess * 1.3)) + 1) + 1)
    else:
        profile = strips.mean(0)
        counts = range(1, min(most, int(span / MIN_ROW_HEIGHT)) + 1)
    profile = ndimage.gaussian_filter1d(profile, 1.2)
    if profile.max() <= 0 or len(counts) == 0:
        return None
    profile = profile / profile.max()
    index = np.arange(down)

    def score(rows):
        step = span / rows
        reach = max(1.0, COUNT_REACH * step)
        offsets = np.arange(-reach, reach + 1e-6, 0.5)
        lines = top + step * np.arange(rows + 1)
        middles = lines[:-1] + step / 2
        on = np.interp(lines[:, None] + offsets[None, :], index, profile).max(1).mean()
        between = np.interp(middles[:, None] + offsets[None, :], index, profile).mean()
        return on - between

    scores = [(score(rows), rows) for rows in counts]
    best, rows = max(scores)
    return rows if best > 0.05 else None


def keep_to_outline(nodes, outline):
    """The grid's nodes (rows, edges, 2) with its frame through every point a
    person put on the outline, and the rest inside it.

    The frame (first and last row lines, first and last column edges) runs
    exactly through the corners and the extra dots clicked on its side, and
    between them follows the page's rule as the fit found it: how far the fit
    is from each clicked point is made up, shared out along the side between
    the points (a page's curl between two dots is the rule's, not a straight
    line's). Every other line stays where the fit put it, but never past the frame.

    `outline`: outline_map's function, in the nodes' pixels.
    """
    nodes = np.array(nodes, float)
    rows, edges = nodes.shape[:2]

    def clicked(side, ts):
        """The clicked points of one side, in order along it (corners at 0 and 1): (x, y) arrays."""
        t = np.array([0.0] + sorted(ts) + [1.0])
        u, v = [(t, 0 * t), (1 + 0 * t, t), (t, 1 + 0 * t), (0 * t, t)][side]
        x, y = outline(u, v)
        return np.asarray(x, float), np.asarray(y, float)

    def through(line_along, line_across, at_along, at_across):
        """A line (positions along it, positions across) moved across so it meets each clicked point."""
        order = np.argsort(line_along)
        here = np.interp(at_along, line_along[order], line_across[order])
        anchors = np.argsort(at_along)
        return line_across + np.interp(line_along, at_along[anchors], (at_across - here)[anchors])

    sides = outline.side_points
    # The outer column edges (x across, along y), then the outer row lines (y across, along x).
    for e, side in ((0, 3), (-1, 1)):
        px, py = clicked(side, sides[side])
        nodes[:, e, 0] = through(nodes[:, e, 1], nodes[:, e, 0], py, px)
    for k, side in ((0, 0), (-1, 2)):
        px, py = clicked(side, sides[side])
        nodes[k, :, 1] = through(nodes[k, :, 0], nodes[k, :, 1], px, py)
    for (k, e), (u, v) in (((0, 0), (0, 0)), ((0, -1), (1, 0)), ((-1, -1), (1, 1)), ((-1, 0), (0, 1))):
        nodes[k, e] = [float(np.asarray(value)) for value in outline(np.float64(u), np.float64(v))]
    # Nothing outside the frame (a pixel inside it).
    for k in range(1, rows - 1):
        above = np.interp(nodes[k, :, 0], nodes[0, :, 0], nodes[0, :, 1])
        below = np.interp(nodes[k, :, 0], nodes[-1, :, 0], nodes[-1, :, 1])
        nodes[k, :, 1] = np.clip(nodes[k, :, 1], above + 1.0, np.maximum(above + 1.0, below - 1.0))
    for e in range(1, edges - 1):
        before = np.interp(nodes[:, e, 1], nodes[:, 0, 1], nodes[:, 0, 0])
        after = np.interp(nodes[:, e, 1], nodes[:, -1, 1], nodes[:, -1, 0])
        nodes[:, e, 0] = np.clip(nodes[:, e, 0], before + 1.0, np.maximum(before + 1.0, after - 1.0))
    return nodes


def fit_grid(image, xs, ys, tilt=0.0, corners=None, evidence=None, start=None, edge_points=None,
             keep_outline=False):
    """Bend a ledger grid onto a page.

    `xs`: the layout's column edges, `ys`: its row lines, both in page pixels
    of this page as the layout would put them (sorted; at least 2 of each).
    `tilt`: the layout's tilt in degrees clockwise. `corners`: four page
    points where the first row line's left and right ends and the last row
    line's right and left ends are (top-left, top-right, bottom-right,
    bottom-left), when a person clicked them: then no search is made, and the
    grid is bent from there. `edge_points`: with `corners`, extra page points
    clicked on the outline where the page curls (see outline_map): the grid
    starts bent through them. `keep_outline`: with `corners`, the outline as
    clicked is the table's frame (the area to be read): the grid's outer lines
    stay on it and the rest inside it (keep_to_outline); else the frame is
    fitted to the page's rules like every other line. `start`: the same for rows read off the page
    (page_rows): a function taking layout points to page points, in map pixels.

    Returns {"nodes": array (len(ys), len(xs), 2) in page pixels, "score",
    "rows": each row line's evidence 0..1, "columns": each column edge's,
    "map": a function taking layout points (page pixels) to the page,
    "placement", "seconds"}.
    """
    started = time.time()
    h_map, v_map, scale = evidence if evidence is not None else line_evidence(image)
    height, width = h_map.shape
    xs = np.asarray(sorted(float(x) for x in xs)) * scale
    ys = np.asarray(sorted(float(y) for y in ys)) * scale
    if len(xs) < 2 or len(ys) < 2:
        raise ValueError("A grid needs at least two column edges and two row lines.")
    cols = len(xs)

    if corners is not None:
        outline = outline_map(np.asarray(corners, float) * scale,
                              None if edge_points is None else np.asarray(edge_points, float) * scale)

        def clicked(x, y):
            return outline((np.asarray(x, float) - xs[0]) / (xs[-1] - xs[0]),
                           (np.asarray(y, float) - ys[0]) / (ys[-1] - ys[0]))
        placements = [(0.0, clicked, {"corners": True})]
    elif start is not None:
        placements = [(0.0, start, {"page_rows": True})]
    else:
        placements = _placements(h_map, v_map, xs, ys, tilt)

    # Points along every row line and down every column edge, in layout pixels,
    # and where they lie in the layout's frame (-1..1) for the displacement field.
    across = np.linspace(xs[0], xs[-1], SAMPLES)
    down = np.linspace(ys[0], ys[-1], SAMPLES)
    # A row's height above the first row line and below the last (see OUTSIDE_WEIGHT).
    pitch = float(np.median(np.diff(ys)))
    beyond = np.array([ys[0] - pitch, ys[-1] + pitch])

    def frame_x(x):
        return (np.asarray(x, float) - xs[0]) / (xs[-1] - xs[0]) * 2 - 1

    def frame_y(y):
        return (np.asarray(y, float) - ys[0]) / (ys[-1] - ys[0]) * 2 - 1

    def on_page(to_page, x, y):
        """Layout points where a candidate puts them: (2, ...) like x and y."""
        px, py = to_page(x.ravel(), y.ravel())
        return np.stack([np.asarray(px, float).reshape(x.shape), np.asarray(py, float).reshape(x.shape)])

    wanted = [(h_map, blur, 0) for blur, _ in LEVELS] + [(v_map, 0, blur) for blur, _ in LEVELS]
    soft = _blur_together(wanted + [(h_map, 1.2, 0), (v_map, 0, 1.2)])
    maps = [(soft[k] * np.float32(blur ** 0.5), soft[len(LEVELS) + k] * np.float32(blur ** 0.5))
            for k, (blur, _) in enumerate(LEVELS)]

    row_at = np.meshgrid(across, ys)  # (rows, SAMPLES)
    column_at = np.meshgrid(down, xs)[::-1]  # (edges, SAMPLES): x, then y
    beyond_at = np.meshgrid(across, beyond)
    node_at = np.meshgrid(xs, ys)
    base_rows = np.stack([on_page(to_page, *row_at) for _, to_page, _ in placements])
    base_columns = np.stack([on_page(to_page, *column_at) for _, to_page, _ in placements])
    controls = _bend((base_rows, base_columns), (frame_x(across), frame_y(ys), frame_y(down), frame_x(xs)), maps)

    row_flat, column_flat = _padded(maps[2][0]), _padded(maps[2][1])
    best = None
    for c, (_, to_page, placement) in enumerate(placements):
        control = controls[c]

        def moved_by(x, y):
            return _cubic_weights(frame_y(y), control.shape[1]) @ control @ _cubic_weights(frame_x(x), control.shape[2]).T

        moved_rows = base_rows[c] + moved_by(across, ys)
        moved_columns = base_columns[c] + np.swapaxes(moved_by(xs, down), 1, 2)
        moved_beyond = on_page(to_page, *beyond_at) + moved_by(across, beyond)
        row_seen = _bilinear(*row_flat, *moved_rows)[0].mean(1)
        column_seen = _bilinear(*column_flat, *moved_columns)[0].mean(1)
        beyond_seen = _bilinear(*row_flat, *moved_beyond)[0].mean(1)
        placed = np.moveaxis(on_page(to_page, *node_at) + moved_by(xs, ys), 0, -1)
        score = float(row_seen.mean() + column_seen.mean()) + FRAME_WEIGHT * float(row_seen[0] + row_seen[-1]) \
            - OUTSIDE_WEIGHT * float(beyond_seen.sum())
        # How far the first row line moved, at the table's middle (see PRIOR_WEIGHT).
        if corners is None and start is None:
            moved = abs(float(placed[0, cols // 2, 1]) - ys[0])
            score -= PRIOR_WEIGHT * max(0.0, moved / pitch - 0.25)
        if best is None or score > best["score"]:
            best = {
                "score": float(score),
                "nodes": placed / scale,
                # Evidence is scaled ~sqrt(blur): back to 0..1-ish per line.
                "rows": (row_seen / 2.2 ** 0.5).tolist(),
                "columns": (column_seen / 2.2 ** 0.5).tolist(),
                "placement": placement,
                "_control": control,
                "_to_page": to_page,
            }

    control, to_page = best.pop("_control"), best.pop("_to_page")

    def to_page_pixels(x, y):
        """Layout points (page pixels) where the bent grid puts them (page pixels)."""
        x = np.atleast_1d(np.asarray(x, float)) * scale
        y = np.atleast_1d(np.asarray(y, float)) * scale
        moved = np.stack(to_page(x, y), -1) + _displacement(control, np.stack([frame_x(x), frame_y(y)], -1))
        return moved[:, 0] / scale, moved[:, 1] / scale

    best["map"] = to_page_pixels
    best["nodes"] = settle_lines(best["nodes"], h_map, v_map, scale)
    if REFINE:
        best["nodes"] = refine_rows(best["nodes"], h_map, scale)
    if corners is not None and keep_outline:
        best["nodes"] = keep_to_outline(best["nodes"], outline_map(
            np.asarray(corners, float), None if edge_points is None else np.asarray(edge_points, float)))
    best["seconds"] = round(time.time() - started, 2)
    return best


# Each row line's very last step (refine_rows): at each column edge it may move
# up or down by at most REFINE_REACH of the row, onto the evidence around that
# edge, while staying smooth along the row (a jump costs REFINE_JUMP per pixel,
# any move REFINE_STAY per pixel, so without evidence it stays put).
REFINE_REACH = 0.3
REFINE_JUMP = 0.012
REFINE_STAY = 0.002
# Around a column edge where even the best place within reach has less than this
# share of what a typical edge's best place has, there is no rule to go to (worn
# away, or never printed): the line stays there as the bending put it.
REFINE_FLOOR = 0.5


def refine_rows(nodes, h_map, scale):
    """Every row line nudged at each column edge onto the rule printed there.

    The bending is smooth over the whole page, so where a column is full of
    writing resting on its rules (the writing is masked out, and the rules
    under it with it) its stretch of each row line follows the rest of the
    page instead of its own rule, 10-15 px off on a worn page. Here each row
    line is looked at column by column: around every column edge, the line
    may move up or down on its own, wherever the evidence there is strongest,
    and a dynamic programme along the row keeps neighbouring edges from
    jumping apart. Measured on copies of the synthetic register made old:
    cells right at medium wear 92% -> 96%, at heavy wear 71% -> 77%.
    """
    from scipy import ndimage

    nodes = np.array(nodes, float)
    rows, edges = nodes.shape[:2]
    if edges < 2 or rows < 2:
        return nodes
    sharp = blurred(h_map, 1.2, 0)
    step = 1.0 / scale  # one map pixel, in page pixels

    # Per row line: the shifts it may take, and the evidence around each edge at each shift.
    plans = []
    for k in range(rows):
        gaps = []
        if k > 0:
            gaps.append(np.median(nodes[k, :, 1] - nodes[k - 1, :, 1]))
        if k + 1 < rows:
            gaps.append(np.median(nodes[k + 1, :, 1] - nodes[k, :, 1]))
        reach = REFINE_REACH * float(min(gaps))
        shifts = np.arange(-reach, reach + 1e-6, step)
        line = nodes[k]
        evidence = np.zeros((edges, len(shifts)))
        for e in range(edges):
            # The row's stretch around edge e: half way to the edges either side;
            # at the table's own ends only the inside half (outside is margin, where
            # the book's edge and shadows run along the page too).
            lo = line[e] + 0.5 * (line[e - 1] - line[e]) if e > 0 else line[e]
            hi = line[e] + 0.5 * (line[e + 1] - line[e]) if e + 1 < edges else line[e]
            t = np.linspace(0, 1, 24)[:, None]
            path = np.concatenate([(1 - t) * lo + t * line[e], (1 - t) * line[e] + t * hi]) * scale
            ys = path[:, 1][None, :] + shifts[:, None] * scale
            xs = np.broadcast_to(path[:, 0][None, :], ys.shape)
            values = ndimage.map_coordinates(sharp, [ys.ravel(), xs.ravel()], order=1, mode="constant")
            evidence[e] = values.reshape(ys.shape).mean(1)
        plans.append((shifts, evidence))

    typical = float(np.median([evidence.max(1) for _, evidence in plans]))
    for k, (shifts, evidence) in enumerate(plans):
        unary = REFINE_STAY * np.abs(shifts)[None, :] * scale + np.zeros_like(evidence)
        # Only edges with something like a rule within reach pull the line.
        strong = evidence.max(1) >= REFINE_FLOOR * typical
        unary[strong] -= evidence[strong]
        # Along the row: the cheapest smooth set of shifts.
        jump = REFINE_JUMP * np.abs(shifts[:, None] - shifts[None, :]) * scale
        cost = unary[0].copy()
        back = np.zeros((edges, len(shifts)), int)
        for e in range(1, edges):
            total = cost[:, None] + jump
            back[e] = total.argmin(0)
            cost = total.min(0) + unary[e]
        pick = [int(cost.argmin())]
        for e in range(edges - 1, 0, -1):
            pick.append(int(back[e][pick[-1]]))
        pick.reverse()
        nodes[k, :, 1] += shifts[pick]
    # Rows stay in order.
    for k in range(1, rows):
        nodes[k, :, 1] = np.maximum(nodes[k, :, 1], nodes[k - 1, :, 1] + 1.0)
    return nodes


# Each line's last step (settle_lines): moved as a whole up to this share of
# the gap to its neighbours, when evidence there is SETTLE_GAIN times stronger.
SETTLE_REACH = 0.3
SETTLE_GAIN = 1.15


def settle_lines(nodes, h_map, v_map, scale):
    """Every row line, then every column edge, moved as a whole onto the
    strongest evidence near it.

    The bending is smooth on purpose, so it follows a page's curl but not one
    row a few pixels taller than the next: rows ruled by hand, or a page
    photographed at a slant, differ that much (35 to 45 px down one of the
    sample registers). Each line is then slid on its own, at most SETTLE_REACH
    of the way to its neighbours, so it cannot reach another line's rule.
    """
    from scipy import ndimage

    nodes = np.array(nodes, float)
    sharp_h = blurred(h_map, 1.2, 0)
    sharp_v = blurred(v_map, 0, 1.2)

    def along(points, evidence_map, axis, shifts, steps=16):
        """Mean evidence along the polyline through `points`, moved by each of `shifts` on `axis`."""
        points = np.asarray(points, float) * scale
        t = np.linspace(0, 1, steps)[:, None]
        path = np.concatenate([(1 - t) * a + t * b for a, b in zip(points[:-1], points[1:])])
        at = [np.broadcast_to(path[:, k], (len(shifts), len(path))) for k in (0, 1)]
        at[axis] = at[axis] + np.asarray(shifts, float)[:, None] * scale
        values = ndimage.map_coordinates(evidence_map, [at[1].ravel(), at[0].ravel()], order=1, mode="constant")
        return values.reshape(len(shifts), -1).mean(1)

    def settle(lines, axis, evidence_map):
        count = len(lines)
        middles = [float(np.median(line[:, axis])) for line in lines]
        values = [float(along(line, evidence_map, axis, [0.0])[0]) for line in lines]
        # Only onto something that looks like a printed line: a line whose rule
        # has faded away stays where its neighbours put it.
        floor = 0.5 * float(np.median(values))
        moved = []
        for k, line in enumerate(lines):
            gaps = [middles[k] - middles[k - 1]] if k > 0 else []
            gaps += [middles[k + 1] - middles[k]] if k + 1 < count else []
            reach = SETTLE_REACH * min(gaps) if gaps else 0.0
            here = values[k]
            best, best_value = 0.0, here
            shifts = np.arange(-reach, reach + 1e-6, 0.5 / scale)
            found = along(line, evidence_map, axis, shifts)
            if found.max() > here:
                best, best_value = float(shifts[found.argmax()]), float(found.max())
            if best_value >= SETTLE_GAIN * here and best_value >= floor:
                line = line.copy()
                line[:, axis] += best
            moved.append(line)
        return moved

    rows = settle([nodes[k] for k in range(nodes.shape[0])], 1, sharp_h)
    nodes = np.stack(rows)
    columns = settle([nodes[:, e] for e in range(nodes.shape[1])], 0, sharp_v)
    return np.stack(columns, axis=1)


def peaks(profile, count, spacing):
    """The `count` highest local maxima of `profile`, at least `spacing` apart, in order."""
    order = np.argsort(-profile)
    chosen = []
    for k in order:
        if all(abs(k - c) >= spacing for c in chosen):
            chosen.append(int(k))
        if len(chosen) >= count:
            break
    return sorted(chosen)


def grid_from_corners(image, corners, rows, columns, evidence=None, edges=None, edge_points=None,
                      keep_outline=False):
    """A grid of `rows` rows and `columns` columns inside four clicked corners.

    `corners`: the table's rows area on the page (pixels), top-left,
    top-right, bottom-right, bottom-left: the top of the first row and the
    bottom of the last, the left of the first column and the right of the last.
    The corners are taken as they are: the column edges between them are
    found on the page (where the evidence peaks, between the corners
    straightened), the rows start evenly spaced, and then the whole grid is
    bent onto the page as fit_grid does.

    `edges`: the column edges as shares (0..1) of the table's width, when the
    layout already has its columns (some printed columns left out, others
    merged): those are bent onto the page instead of the strongest lines found.
    `edge_points`: extra points clicked on the outline where the page curls
    (page pixels, see outline_map): the table is straightened along them.

    Returns fit_grid's answer, with "xs" and "ys": the column edges and row
    lines it started from, as shares (0..1) of the straightened table's width
    and height.
    """
    h_map, v_map, scale = evidence if evidence is not None else line_evidence(image)
    corners = np.asarray(corners, float)
    outline = outline_map(corners * scale, None if edge_points is None else np.asarray(edge_points, float) * scale)

    # The table straightened: 1,000 across, rows * 40 down.
    across, down = 1000, max(200, rows * 40)
    u, v = np.meshgrid((np.arange(across) + 0.5) / across, (np.arange(down) + 0.5) / down)
    px, py = outline(u.ravel(), v.ravel())

    def straightened(evidence_map):
        return _bilinear(*_padded(evidence_map), px, py)[0].reshape(down, across)

    level_v = straightened(v_map)
    # Column edges: the strongest vertical lines inside, at least a narrow
    # column apart (a third of an even column, at most 2% of the table).
    profile = level_v[int(0.03 * down):int(0.97 * down)].mean(0)
    margin = int(0.01 * across)
    inside = profile.copy()
    inside[:margin] = 0
    inside[-margin:] = 0
    spacing = max(8, int(min(0.02, 0.33 / max(1, columns)) * across))
    if edges is None:
        edges = [0.0] + [k / across for k in peaks(inside, columns - 1, spacing)] + [1.0]
    else:
        edges = sorted(min(1.0, max(0.0, float(x))) for x in edges)
    # Row lines: evenly spaced, as registers are ruled. Picked one by one between
    # straightened corners they wander on a curled page (the corners cannot
    # undo a curl); the bending below puts each on its own rule.
    lines = [k / rows for k in range(rows + 1)]

    # Laid out as a level table the size of the clicked one, then fitted from the corners.
    top_width = float(np.hypot(*(corners[1] - corners[0])))
    side_height = float(np.hypot(*(corners[3] - corners[0])))
    xs = [x * top_width for x in edges]
    ys = [y * side_height for y in lines]
    fitted = fit_grid(image, xs, ys, corners=corners, evidence=(h_map, v_map, scale), edge_points=edge_points,
                      keep_outline=keep_outline)
    fitted["xs"] = edges
    fitted["ys"] = lines
    return fitted
