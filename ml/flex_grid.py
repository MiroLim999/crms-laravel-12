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

Everything runs locally on the CPU in a few seconds (numpy, scipy, torch).

fit_grid returns where every row line meets every column edge (the nodes),
and how strongly each line was seen. line_markers.snap_page turns those into
the Align step's markers: columns, row lines, each line's own tilt and its
bends at the column edges.
"""

import math
import time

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

    maps = []
    for kernels in (kernels_h, kernels_v):
        kh, kw = kernels.shape[1:]
        best = None
        for kernel in kernels:
            response = fft.irfft2(spectrum * fft.rfft2(kernel, shape, workers=-1), shape, workers=-1)
            response = response[kh // 2:kh // 2 + height, kw // 2:kw // 2 + width]
            best = response if best is None else np.maximum(best, response)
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


def _placements(h_map, v_map, xs, ys, tilt):
    """The best few ways to lay the grid on the page: (score, mapper) pairs.

    A mapper takes layout pixels (map scale) to page pixels (map scale): the
    layout turned `angle` degrees clockwise about the page's centre,
    stretched about its own middle and moved.
    """
    from PIL import Image
    from scipy import ndimage

    height, width = h_map.shape
    cx, cy = width / 2, height / 2
    blurred_h = ndimage.gaussian_filter(h_map, (3, 0))
    blurred_v = ndimage.gaussian_filter(v_map, (0, 3))
    shifts = np.arange(-SEARCH_SHIFT * width, SEARCH_SHIFT * width + 1e-6, 2.0 * width / WORK_WIDTH)
    scales = np.arange(1 - SEARCH_SCALE, 1 + SEARCH_SCALE + 1e-6, SEARCH_SCALE_STEP)
    pitch = float(np.median(np.diff(ys)))
    outside = np.array([ys[0] - pitch, ys[-1] + pitch])
    x_middle, y_middle = float(np.mean(xs)), float(np.mean(ys))
    found = []
    for turn in np.arange(-SEARCH_TILT, SEARCH_TILT + 1e-6, SEARCH_TILT_STEP):
        angle = tilt + turn
        # Turning the page back by `angle` levels a table turned `angle` clockwise.
        level_h = np.asarray(Image.fromarray(blurred_h).rotate(angle, resample=Image.BILINEAR))
        level_v = np.asarray(Image.fromarray(blurred_v).rotate(angle, resample=Image.BILINEAR))
        rows = _profile_scores(level_h[:, int(0.1 * width):int(0.9 * width)].mean(1), ys, scales, shifts,
                               outside=outside)
        columns = _profile_scores(level_v[int(0.2 * height):int(0.9 * height)].mean(0), xs, scales, shifts)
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


def fit_grid(image, xs, ys, tilt=0.0, corners=None, evidence=None):
    """Bend a ledger grid onto a page.

    `xs`: the layout's column edges, `ys`: its row lines, both in page pixels
    of this page as the layout would put them (sorted; at least 2 of each).
    `tilt`: the layout's tilt in degrees clockwise. `corners`: four page
    points where the first row line's left and right ends and the last row
    line's right and left ends are (top-left, top-right, bottom-right,
    bottom-left), when a person clicked them: then no search is made, and the
    grid is bent from there.

    Returns {"nodes": array (len(ys), len(xs), 2) in page pixels, "score",
    "rows": each row line's evidence 0..1, "columns": each column edge's,
    "map": a function taking layout points (page pixels) to the page,
    "placement", "seconds"}.
    """
    import torch
    import torch.nn.functional as F
    from scipy import ndimage

    started = time.time()
    h_map, v_map, scale = evidence if evidence is not None else line_evidence(image)
    height, width = h_map.shape
    xs = np.asarray(sorted(float(x) for x in xs)) * scale
    ys = np.asarray(sorted(float(y) for y in ys)) * scale
    if len(xs) < 2 or len(ys) < 2:
        raise ValueError("A grid needs at least two column edges and two row lines.")
    rows, cols = len(ys), len(xs)

    if corners is not None:
        corners = np.asarray(corners, float) * scale
        source = [(xs[0], ys[0]), (xs[-1], ys[0]), (xs[-1], ys[-1]), (xs[0], ys[-1])]
        h = _homography(source, corners)

        def clicked(x, y):
            return _apply_homography(h, x, y)
        placements = [(0.0, clicked, {"corners": True})]
    else:
        placements = _placements(h_map, v_map, xs, ys, tilt)

    # Points along every row line and down every column edge, in layout pixels,
    # and where they lie in the layout's frame (-1..1) for the displacement field.
    across = np.linspace(xs[0], xs[-1], SAMPLES)
    down = np.linspace(ys[0], ys[-1], SAMPLES)
    row_points = np.stack(np.meshgrid(across, ys), -1).reshape(-1, 2)
    column_points = np.stack(np.meshgrid(down, xs), -1).reshape(-1, 2)[:, ::-1]
    nodes = np.stack(np.meshgrid(xs, ys), -1).reshape(-1, 2)

    def frame(points):
        return torch.tensor(np.stack([(points[:, 0] - xs[0]) / (xs[-1] - xs[0]) * 2 - 1,
                                      (points[:, 1] - ys[0]) / (ys[-1] - ys[0]) * 2 - 1], -1), dtype=torch.float32)

    row_frame, column_frame, node_frame = frame(row_points), frame(column_points), frame(nodes)
    # A row's height above the first row line and below the last (see OUTSIDE_WEIGHT).
    pitch = float(np.median(np.diff(ys)))
    beyond_points = np.stack(np.meshgrid(across, [ys[0] - pitch, ys[-1] + pitch]), -1).reshape(-1, 2)
    beyond_frame = frame(beyond_points)


    def sample(evidence_map, x, y):
        grid = torch.stack([x / (width - 1) * 2 - 1, y / (height - 1) * 2 - 1], -1)[None, None]
        return F.grid_sample(evidence_map, grid, align_corners=True, padding_mode="zeros")[0, 0, 0]

    def displacement(control, at):
        return F.grid_sample(control, at[None, None], mode="bicubic", align_corners=True,
                             padding_mode="border")[0, :, 0].T

    maps = [(torch.from_numpy((ndimage.gaussian_filter(h_map, (blur, 0)) * blur ** 0.5).astype(np.float32))[None, None],
             torch.from_numpy((ndimage.gaussian_filter(v_map, (0, blur)) * blur ** 0.5).astype(np.float32))[None, None])
            for blur, _ in LEVELS]

    best = None
    for _, to_page, placement in placements:
        base_rows = torch.tensor(np.stack(to_page(row_points[:, 0], row_points[:, 1]), -1), dtype=torch.float32)
        base_columns = torch.tensor(np.stack(to_page(column_points[:, 0], column_points[:, 1]), -1), dtype=torch.float32)
        base_beyond = torch.tensor(np.stack(to_page(beyond_points[:, 0], beyond_points[:, 1]), -1), dtype=torch.float32)

        control = None
        for (blur, size), (row_map, column_map) in zip(LEVELS, maps):
            if control is None:
                control = torch.zeros(1, 2, *size)
            else:
                control = F.interpolate(control.detach(), size=size, mode="bicubic", align_corners=True)
            control = control.clone().requires_grad_(True)
            optimiser = torch.optim.Adam([control], lr=0.35 * blur ** 0.5 + 0.1)
            for _ in range(ITERATIONS):
                moved_rows = base_rows + displacement(control, row_frame)
                moved_columns = base_columns + displacement(control, column_frame)
                seen = sample(row_map, moved_rows[:, 0], moved_rows[:, 1]).mean() \
                    + sample(column_map, moved_columns[:, 0], moved_columns[:, 1]).mean()
                bending = ((control[:, :, 2:] - 2 * control[:, :, 1:-1] + control[:, :, :-2]) ** 2).mean() \
                    + ((control[:, :, :, 2:] - 2 * control[:, :, :, 1:-1] + control[:, :, :, :-2]) ** 2).mean()
                loss = -seen + SMOOTHNESS * bending
                optimiser.zero_grad()
                loss.backward()
                optimiser.step()
        with torch.no_grad():
            row_map, column_map = maps[2]
            moved_rows = base_rows + displacement(control, row_frame)
            moved_columns = base_columns + displacement(control, column_frame)
            row_seen = sample(row_map, moved_rows[:, 0], moved_rows[:, 1]).reshape(rows, SAMPLES).mean(1)
            column_seen = sample(column_map, moved_columns[:, 0], moved_columns[:, 1]).reshape(cols, SAMPLES).mean(1)
            moved_beyond = base_beyond + displacement(control, beyond_frame)
            beyond_seen = sample(row_map, moved_beyond[:, 0], moved_beyond[:, 1]).reshape(2, SAMPLES).mean(1)
            base_nodes = np.stack(to_page(nodes[:, 0], nodes[:, 1]), -1)
            placed = base_nodes + displacement(control, node_frame).numpy()
            score = float(row_seen.mean() + column_seen.mean()) + FRAME_WEIGHT * float(row_seen[0] + row_seen[-1])                 - OUTSIDE_WEIGHT * float(beyond_seen.sum())
            # How far the first row line moved, at the table's middle (see PRIOR_WEIGHT).
            middle = len(xs) // 2
            if corners is None:
                moved = abs(float(placed.reshape(rows, cols, 2)[0, middle, 1]) - ys[0])
                score -= PRIOR_WEIGHT * max(0.0, moved / pitch - 0.25)
        if best is None or score > best["score"]:
            best = {
                "score": float(score),
                "nodes": placed.reshape(rows, cols, 2) / scale,
                # Evidence is scaled ~sqrt(blur): back to 0..1-ish per line.
                "rows": (row_seen.numpy() / 2.2 ** 0.5).tolist(),
                "columns": (column_seen.numpy() / 2.2 ** 0.5).tolist(),
                "placement": placement,
                "_control": control.detach(),
                "_to_page": to_page,
            }

    control, to_page = best.pop("_control"), best.pop("_to_page")

    def to_page_pixels(x, y):
        """Layout points (page pixels) where the bent grid puts them (page pixels)."""
        x = np.atleast_1d(np.asarray(x, float)) * scale
        y = np.atleast_1d(np.asarray(y, float)) * scale
        points = np.stack([x, y], -1)
        with torch.no_grad():
            moved = np.stack(to_page(x, y), -1) + displacement(control, frame(points)).numpy()
        return moved[:, 0] / scale, moved[:, 1] / scale

    best["map"] = to_page_pixels
    best["nodes"] = settle_lines(best["nodes"], h_map, v_map, scale)
    if REFINE:
        best["nodes"] = refine_rows(best["nodes"], h_map, scale)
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
    sharp = ndimage.gaussian_filter(h_map, (1.2, 0))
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
    sharp_h = ndimage.gaussian_filter(h_map, (1.2, 0))
    sharp_v = ndimage.gaussian_filter(v_map, (0, 1.2))

    def along(points, evidence_map, steps=16):
        points = np.asarray(points, float) * scale
        t = np.linspace(0, 1, steps)[:, None]
        path = np.concatenate([(1 - t) * a + t * b for a, b in zip(points[:-1], points[1:])])
        return float(ndimage.map_coordinates(evidence_map, [path[:, 1], path[:, 0]], order=1, mode="constant").mean())

    def settle(lines, axis, evidence_map):
        count = len(lines)
        middles = [float(np.median(line[:, axis])) for line in lines]
        values = [along(line, evidence_map) for line in lines]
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
            for shift in np.arange(-reach, reach + 1e-6, 0.5 / scale):
                candidate = line.copy()
                candidate[:, axis] += shift
                value = along(candidate, evidence_map)
                if value > best_value:
                    best, best_value = float(shift), value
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


def grid_from_corners(image, corners, rows, columns, evidence=None, edges=None):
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

    Returns fit_grid's answer, with "xs" and "ys": the column edges and row
    lines it started from, as shares (0..1) of the straightened table's width
    and height.
    """
    import torch
    import torch.nn.functional as F

    h_map, v_map, scale = evidence if evidence is not None else line_evidence(image)
    corners = np.asarray(corners, float)
    h = _homography([(0, 0), (1, 0), (1, 1), (0, 1)], corners * scale)

    # The table straightened: 1,000 across, rows * 40 down.
    across, down = 1000, max(200, rows * 40)
    u, v = np.meshgrid((np.arange(across) + 0.5) / across, (np.arange(down) + 0.5) / down)
    px, py = _apply_homography(h, u.ravel(), v.ravel())
    height, width = h_map.shape
    grid = torch.tensor(np.stack([px / (width - 1) * 2 - 1, py / (height - 1) * 2 - 1], -1),
                        dtype=torch.float32).reshape(1, down, across, 2)

    def straightened(evidence_map):
        return F.grid_sample(torch.from_numpy(evidence_map)[None, None], grid, align_corners=True)[0, 0].numpy()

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
    fitted = fit_grid(image, xs, ys, corners=corners, evidence=(h_map, v_map, scale))
    fitted["xs"] = edges
    fitted["ys"] = lines
    return fitted
