r"""
line_markers.py
Outline every handwritten line on an aligned register page, and crop along the
outline.

Fixed field rectangles fail on real register books: handwriting drifts across
the printed ruled lines, and tall capitals and letter tails reach into the rows
above and below. A rectangle therefore cuts letters off and picks up a
neighbour's strokes. This module replaces the rectangle with a polygon traced
from the ink that belongs to each line.

How a page is processed (process_page):

  1. Binarise the page and find the printed rules. The template's ruled_ys and
     column edges are snapped to the rules actually printed on this page, so a
     page that sits a little higher, lower, or skewed still gets exact rows.
  2. Ask the line detector (kraken_lines, the only place Kraken is called) for
     baselines. Kraken often merges neighbouring cells into one line, so lines
     are split at the column rules, in the whitespace gap nearest the rule.
  3. Assign each line to a row. Rows are matched per column in reading order
     against where this page's writing usually sits in a row, so a line that
     drifts across a rule still lands in its own row.
  4. Give every ink stroke to exactly one line. A stroke that enters a line's
     x-height band belongs to that line, even when its capital or tail reaches
     into the next row; strokes of other lines are cut out of the outline.
  5. Cells with ink but no detected line (single letters, entry numbers) get a
     line built from that ink.
  6. Crop each line along its polygon (crop_line) and write overlay.png.

Lines are flagged for review rather than guessed:
  no_row       the line sits between rows and cannot be placed with confidence
  shared_cell  two or more stacked lines ended up in one column/row cell

Legacy rectangle fields are carried through as four-point polygons and cropped
by the same crop_line, so older templates keep working unchanged.

Runs in its own environment (ml/.venv-kraken, see setup_kraken.ps1) because
Kraken needs a newer torch than the TrOCR service. Everything is local: the
default Kraken model ships inside the kraken wheel.

CLI (Laravel calls these):
  python ml/line_markers.py detect --page page.png --geometry geometry.json --out DIR
  python ml/line_markers.py process --page page.png --geometry geometry.json --out DIR
  python ml/line_markers.py crop --page page.png --polygon polygon.json --out crop.png [--lines DIR/lines.json]
  python ml/line_markers.py grid --page sample.png
  python ml/line_markers.py snap --page page.png --geometry geometry.json [--lines-only]
  python ml/line_markers.py corners --page sample.png --corners corners.json --rows 20 --columns 11
  python ml/line_markers.py corners --page sample.png --corners corners.json --columns 11 --edge-points dots.json
"""

import argparse
import hashlib
import json
import math
import os
import sys
import time

import numpy as np
from PIL import Image, ImageDraw

FLAG_NO_ROW = "no_row"
FLAG_SHARED_CELL = "shared_cell"

# Things about the grid as a whole that the user should look at (result["notes"]).
NOTE_ROWS_UNEVEN = "rows_uneven"
NOTE_LINES_BELOW = "lines_below_grid"
NOTE_LINES_ABOVE = "lines_above_grid"
NOTE_GRID_MOVED = "grid_moved"
NOTE_ROWS_DO_NOT_FIT = "rows_do_not_fit"
NOTE_ROWS_EMPTY = "rows_empty"

SOURCE_DETECTED = "kraken"
SOURCE_INK = "ink"
SOURCE_TEMPLATE = "template"
# A written line found inside a rectangle field by Detect.
SOURCE_FIELD = "field"

# Assigning a second line to an already occupied row costs as much as moving a
# line about 0.6 of a row height away from where writing usually sits.
SHARE_PENALTY = 0.35

# A line further than this (in row heights) from its row's usual writing
# position is flagged no_row instead of being placed. Halfway between two rows
# is 0.5; on the sample registers 99% of lines sit within 0.1, so 0.35 leaves
# room for real drift while still catching lines that straddle two rows.
NO_ROW_DISTANCE = 0.35

# How far the row fit may move the table's first row line from where the user put
# it, in row heights. Evenly ruled rows repeat, so a grid slid one row up or
# down matches the printed rules exactly as well as the right one; rule
# matching cannot tell them apart. The user's placement is the only evidence, so
# it is trusted to within half a row. (Detect, which fits the template to the
# page itself, uses the smaller FITTED_ROW_REACH on top of that fit.)
ROW_REACH = 0.5
FITTED_ROW_REACH = 0.3

# How much the row spacing may differ from the template's, either way. A page
# scanned at another scale, or a template drawn on a slightly different sample,
# is a few percent off; 10% covers that without inventing a row.
ROW_STRETCH = 0.10

# A ledger template over a page that is not that ledger (22 template rows over a
# list of diseases): the writing does not sit in the rows. On every real ledger
# page it does - the baselines keep the same height within their rows (circular
# concentration 0.81 to 0.99) and follow one another a row apart (1.0 to 1.1
# rows). Free text under the template scores 0.07 to 0.26, 2.2 to 2.7 rows apart.
# Below these, the columns are read as free text, line by line, like a field.
ROWS_MIN_LINES = 6
ROWS_SCATTER = 0.5
ROWS_SPARSE = 1.5

# A band above the grid at most this many rows tall could be a row of entries.
# Headers on the real pages measure 1.25 to 1.45 rows, so those stay quiet.
ROW_SIZED_BAND = 1.12

# A row band whose height, against the template's, differs from the typical
# band by more than this share was distorted by the fit (a header taken for a
# row, a rule missing from the page). Reported to the user, not corrected.
UNEVEN_BAND = 0.20

# A printed column is at least this many rows wide (the narrowest on the real
# ledgers, Entry No. and Sex, are 1.5 rows). A printed rule closer than that
# past a kept column's outer edge is a frame line or the page's border, not a
# column the user removed (see _removed_columns).
MIN_COLUMN_WIDTH = 0.75

# A vertical rule this close to the image's left or right edge is the border
# of the scan, not part of the printed table (0.5% is 7 px on a 1448-px page;
# the real ledgers' outer frame lies 20 px in).
SCAN_BORDER = 0.005

# Masked crops are filled with the paper's own tone around the line, with a
# margin. Measured with the project's fine-tuned TrOCR on two real register
# pages (440 cells): white fill with a 4 px margin read at 3.1% CER, local paper
# tone with an 8 px margin at 2.0%. TrOCR reads a line on paper, not a line
# pasted onto a white card.
CROP_PADDING = 8
CROP_FILL = "paper"

# Kraken traces an outline around each line it finds, one line after another on
# one CPU core: about 6.6 s of a 215-line register page. The outlines do not
# depend on one another, so they are traced in this many helper processes
# (LINE_MARKERS_WORKERS in Laravel's .env; 1 keeps Kraken's own single core).
# Measured on page 133, i5-14500HX: 1 -> 6.6 s, 2 -> 4.1 s, 4 -> 2.3 s,
# 6 -> 2.1 s, identical outlines each time. Threads do not help (5.3-6.2 s):
# the work is mostly Python and holds the interpreter lock.
OUTLINE_WORKERS = 4

# Smaller pages (a cropped field, a few lines) are traced on one core: starting
# the helpers would cost more than they save. Register pages are 1.4-1.6 MP.
PARALLEL_MIN_PIXELS = 500_000

# The traced-outline step is a copy of this Kraken release's blla.vec_lines
# (see _vec_lines_in_parallel); any other release keeps Kraken's own.
PARALLEL_KRAKEN = "7.1."

# Kraken finds baselines with scikit-image's sato filter, run at five blur
# sizes one after another on one core: 5.8 s of a register page. The sizes do
# not depend on one another, so they run side by side (see _parallel_sato):
# 3.0 s, bit-identical. It copies this scikit-image release's sato; any other
# release keeps its own.
PARALLEL_SKIMAGE = "0.25."


# ============================================================ line detector

def detector_device(requested=None):
    """The device Kraken runs on: "cuda" when a GPU can be used, else "cpu".

    LINE_MARKERS_DEVICE chooses: "auto" (the default) uses the GPU when this
    environment's PyTorch was built with CUDA and a card is present, "cuda"
    asks for it, "cpu" never uses it. The setting lives in Laravel's .env.
    """
    requested = (requested or os.environ.get("LINE_MARKERS_DEVICE") or "auto").strip().lower()
    if requested == "cpu":
        return "cpu"
    try:
        import torch

        if torch.cuda.is_available():
            return "cuda"
    except ImportError:  # pragma: no cover - depends on the environment
        pass
    return "cpu"


def kraken_lines(image, device=None):
    """Baselines and boundary polygons for every text line Kraken finds.

    This is the single place Kraken is called. Swapping the detector means
    replacing this function with another that returns the same shape:

        [{"baseline": [[x, y], ...], "boundary": [[x, y], ...]}, ...]

    in page pixels. Imported lazily so the rest of this module (and the
    rectangle path used by older templates) works without Kraken installed.

    Runs on the GPU when there is one (see detector_device). If the GPU
    fails - out of memory while TrOCR holds it, a driver hiccup - the page is
    segmented again on the CPU rather than failing the scan.

    The outlines are traced on several CPU cores (see outline_workers).
    """
    import warnings

    warnings.filterwarnings("ignore")
    # Started before Kraken is even imported: each helper is a fresh Python
    # that imports Kraken itself (2.5-3.5 s), and that overlaps with this
    # process's own import and the network, so the page does not wait for it.
    workers = outline_workers()
    pool = _outline_pool(workers) if workers > 1 and _can_trace_in_parallel(image) else None
    try:
        try:
            from kraken import blla
        except ImportError as error:  # pragma: no cover - depends on the environment
            raise RuntimeError(
                "Kraken is not installed in this Python environment. "
                "Run ml\\setup_kraken.ps1, or point LINE_MARKERS_PYTHON at ml\\.venv-kraken."
            ) from error

        from kraken.lib import segmentation as kraken_segmentation

        # segment() offers no way to pass its outline step, so its module
        # global is swapped for the call and always put back. The same for the
        # sato filter its baseline step uses (see _parallel_sato).
        kraken_vec_lines = blla.vec_lines
        kraken_filters = kraken_segmentation.filters
        if pool is not None:
            blla.vec_lines = _vec_lines_in_parallel(pool, workers)
        sato = _parallel_sato()
        if sato is not None:
            kraken_segmentation.filters = _FiltersWithSato(kraken_filters, sato)
        try:
            device = detector_device(device)
            # None loads Kraken's default model, as segment() does on its own;
            # a long-running helper passes the one it loaded once (keep_loaded).
            model = {"model": _kept["model"]} if _kept.get("model") is not None else {}
            try:
                segmentation = blla.segment(image.convert("RGB"), device=device, **model)
            except RuntimeError as error:
                if device == "cpu":
                    raise
                print(f"[line_markers] GPU line detection failed ({error}); using the CPU.", file=sys.stderr)
                device = "cpu (GPU failed)"
                segmentation = blla.segment(image.convert("RGB"), device="cpu", **model)
        finally:
            blla.vec_lines = kraken_vec_lines
            kraken_segmentation.filters = kraken_filters
    finally:
        if pool is not None and pool is not _kept.get("pool"):
            pool.shutdown(wait=False, cancel_futures=True)
    # Recorded in lines.json, so a page shows where its lines were found.
    kraken_lines.used_device = device
    lines = []
    for line in segmentation.lines:
        baseline = [[float(x), float(y)] for x, y in (line.baseline or [])]
        boundary = [[float(x), float(y)] for x, y in (line.boundary or [])]
        if len(baseline) >= 2 and len(boundary) >= 3:
            lines.append({"baseline": baseline, "boundary": boundary})
    return lines


def outline_workers(requested=None):
    """How many helper processes trace Kraken's outlines; 1 means none.

    LINE_MARKERS_WORKERS chooses (OUTLINE_WORKERS when unset or unreadable),
    capped at this machine's processor count."""
    raw = requested if requested is not None else os.environ.get("LINE_MARKERS_WORKERS", "")
    try:
        workers = int(str(raw).strip()) if str(raw).strip() else OUTLINE_WORKERS
    except ValueError:
        workers = OUTLINE_WORKERS
    return max(1, min(workers, os.cpu_count() or 1))


def _can_trace_in_parallel(image):
    """A page big enough to be worth the helpers, with the Kraken they were written for."""
    if image.width * image.height < PARALLEL_MIN_PIXELS:
        return False
    try:
        from importlib.metadata import version

        return version("kraken").startswith(PARALLEL_KRAKEN)
    except Exception:  # not installed: kraken_lines reports that itself
        return False


# What a long-running helper (ml/line_markers_service.py) keeps loaded between
# pages: Kraken's model ("model") and the outline helpers ("pool", "workers").
# Empty when this file runs as a script, once per page.
_kept = {}


def keep_loaded():
    """Load Kraken's model and start the outline helpers once, for every page after.

    A page run as a script loads both again each time (about 8 s of a register
    page's 20 s on the laptop this was measured on). The lines and crops are the
    same either way: the same model file, the same helpers' code."""
    from importlib import resources

    from kraken.lib import vgsl

    _kept["model"] = vgsl.TorchVGSLModel.load_model(resources.files("kraken").joinpath("blla.mlmodel"))
    workers = outline_workers()
    if workers > 1:
        _kept["workers"] = workers
        _kept["pool"] = _start_outline_pool(workers)


def _outline_pool(workers):
    """The kept outline helpers when there are such (started again if one broke), else new ones."""
    pool = _kept.get("pool")
    if pool is None or _kept.get("workers") != workers:
        return _start_outline_pool(workers)
    if getattr(pool, "_broken", False):  # a helper died: the next page gets fresh ones
        pool.shutdown(wait=False, cancel_futures=True)
        pool = _kept["pool"] = _start_outline_pool(workers)
    return pool


def _start_outline_pool(workers):
    """Helper processes for tracing outlines, all of them starting now."""
    from concurrent.futures import ProcessPoolExecutor

    pool = ProcessPoolExecutor(max_workers=workers, initializer=_end_with_parent)
    # Helpers are started as work arrives; one import each starts them all
    # at once, and leaves Kraken loaded in each for the real work.
    for _ in range(workers):
        pool.submit(_import_kraken_outlines)
    return pool


def _run_at_full_speed():
    """Ask Windows never to run this process in efficiency mode.

    A laptop with performance and efficiency cores (the i5-14500HX this was
    measured on) lets Windows treat the line detector - started by the queue
    worker in a background terminal - as background work, and run it in
    efficiency mode (EcoQoS) on the slower cores. A register page then took
    42-49 s instead of 19-20 s, with the very same lines; 56 of 84 real scans
    had been slow. This opts the process out (Windows' HighQoS). Called by the
    script and by each outline helper, as Windows sets it per process.

    Windows only; anywhere else, or if Windows refuses, nothing changes."""
    if sys.platform != "win32":
        return
    try:
        import ctypes

        class _Throttling(ctypes.Structure):  # PROCESS_POWER_THROTTLING_STATE
            _fields_ = [("Version", ctypes.c_ulong), ("ControlMask", ctypes.c_ulong), ("StateMask", ctypes.c_ulong)]

        kernel32 = ctypes.WinDLL("kernel32")
        kernel32.GetCurrentProcess.restype = ctypes.c_void_p
        kernel32.SetProcessInformation.argtypes = [ctypes.c_void_p, ctypes.c_int, ctypes.c_void_p, ctypes.c_ulong]
        # Version 1; EXECUTION_SPEED under our control (0x1) and switched off (0x0).
        state = _Throttling(1, 0x1, 0x0)
        kernel32.SetProcessInformation(kernel32.GetCurrentProcess(), 4,  # 4 = ProcessPowerThrottling
                                       ctypes.byref(state), ctypes.sizeof(state))
    except Exception:  # an older Windows, or no ctypes: the page still scans
        pass


def _end_with_parent():
    """Set up an outline helper: full speed, and end with the process that started it.

    Each helper asks for full speed itself (see _run_at_full_speed): Windows
    keeps that per process, and the helpers trace the outlines.

    A cancelled or timed-out page stops this script with SIGTERM. On Windows
    that ends the whole process tree (taskkill /T); on Linux, as in Docker, only
    the main process ends, and the idle helpers would wait for work forever,
    holding about 1.2 GB between them. Linux's parent-death signal ends them.

    Elsewhere (Windows) the tree is ended together when the window or task
    closes, but a process ended on its own (Task Manager, Stop-Process) leaves
    its helpers behind: the line finder service's stayed, about 370 MB each.
    A watcher thread ends a helper as soon as its parent is gone."""
    _run_at_full_speed()
    if not sys.platform.startswith("linux"):
        _watch_parent()
        return
    import ctypes
    import signal

    parent = os.getppid()
    try:
        ctypes.CDLL(None, use_errno=True).prctl(1, signal.SIGKILL)  # 1 = PR_SET_PDEATHSIG
    except (OSError, AttributeError):  # no prctl: nothing to set up
        return
    if os.getppid() != parent:  # the parent ended before prctl took hold
        os._exit(0)


def _watch_parent():
    """End this helper when the process that started it ends (not Linux; see _end_with_parent)."""
    import threading

    parent = os.getppid()

    def wait_on_windows():
        import ctypes

        kernel32 = ctypes.WinDLL("kernel32")
        kernel32.OpenProcess.restype = ctypes.c_void_p
        kernel32.WaitForSingleObject.argtypes = [ctypes.c_void_p, ctypes.c_ulong]
        # SYNCHRONIZE: a handle to wait on. Held from now, so a new process given
        # the same number later cannot be mistaken for the parent.
        handle = kernel32.OpenProcess(0x00100000, False, parent)
        if not handle:  # already gone
            os._exit(0)
        kernel32.WaitForSingleObject(handle, 0xFFFFFFFF)  # INFINITE: returns when it ends
        os._exit(0)

    def poll():
        while True:
            time.sleep(2)
            if os.getppid() != parent:
                os._exit(0)

    threading.Thread(target=wait_on_windows if sys.platform == "win32" else poll,
                     name="end-with-parent", daemon=True).start()


def _import_kraken_outlines():
    import kraken.lib.segmentation  # noqa: F401


def _outline_chunk(tasks, im_feats, topline, raise_on_error):
    """Kraken's outline for each (baseline, boundaries) task, in order; None where it found none."""
    from kraken.lib.segmentation import calculate_polygonal_environment

    return [
        calculate_polygonal_environment(baselines=[baseline], im_feats=im_feats, suppl_obj=others,
                                        topline=topline, raise_on_error=raise_on_error)[0]
        for baseline, others in tasks
    ]


def _trace_outlines(pool, workers, tasks, im_feats, topline, raise_on_error):
    """_outline_chunk over all tasks, spread over the pool, in task order.

    A few chunks per helper keeps them all busy to the end; the feature map
    (about 35 MB on a register page) is sent once per chunk, not per line. If
    the pool itself fails, the page is traced here on one core instead."""
    size = max(1, math.ceil(len(tasks) / (workers * 3)))
    chunks = [tasks[start:start + size] for start in range(0, len(tasks), size)]
    try:
        futures = [pool.submit(_outline_chunk, chunk, im_feats, topline, raise_on_error) for chunk in chunks]
        return [polygon for future in futures for polygon in future.result()]
    except Exception as error:
        print(f"[line_markers] Tracing outlines in parallel failed ({error}); using one core.", file=sys.stderr)
        return _outline_chunk(tasks, im_feats, topline, raise_on_error)


def _vec_lines_in_parallel(pool, workers):
    """Kraken 7.1's blla.vec_lines with the per-line outlines traced in `pool`.

    A copy of kraken/blla.py's vec_lines (7.1.1) except for its loop over the
    lines, so the baselines and outlines are Kraken's own: identical on page
    133 with 2, 4 and 6 helpers. PARALLEL_KRAKEN keeps it to that release."""
    import shapely.geometry as geom
    from kraken.lib.segmentation import is_in_region, scale_polygonal_lines, vectorize_lines
    from scipy.ndimage import gaussian_filter
    from skimage.filters import sobel

    def vec_lines(heatmap, cls_map, scale, text_direction="horizontal-lr", regions=None, scal_im=None,
                  suppl_obj=None, topline=False, raise_on_error=False, **kwargs):
        st_sep = cls_map["aux"]["_start_separator"]
        end_sep = cls_map["aux"]["_end_separator"]
        baselines = []
        for bl_type, idx in cls_map["baselines"].items():
            baselines.extend([(bl_type, x) for x in vectorize_lines(heatmap[(st_sep, end_sep, idx), :, :],
                                                                    text_direction=text_direction[:-3])])
        im_feats = gaussian_filter(sobel(scal_im), 0.5)

        # Each line is bounded by every other baseline and by the regions it
        # lies in, exactly as Kraken's loop builds them.
        reg_pols = [geom.Polygon(x) for x in regions]
        tasks = []
        for bl_idx, (_, baseline) in enumerate(baselines):
            bl_ls = geom.LineString(baseline)
            others = [x[1] for x in baselines[:bl_idx] + baselines[bl_idx + 1:]]
            others += [regions[i] for i, reg_pol in enumerate(reg_pols) if is_in_region(bl_ls, reg_pol)]
            tasks.append((baseline, others))
        polygons = _trace_outlines(pool, workers, tasks, im_feats, topline, raise_on_error)

        lines = [(bl_type, bl, pol) for (bl_type, bl), pol in zip(baselines, polygons) if pol is not None]
        sc = scale_polygonal_lines([x[1:] for x in lines], scale)
        return [{"tags": {"type": [{"type": bl_type}]}, "baseline": bl, "boundary": pl}
                for (bl_type, _, _), (bl, pl) in zip(lines, sc)]

    return vec_lines


def _parallel_sato():
    """scikit-image 0.25's filters.sato with its blur sizes computed side by side.

    sato filters the image at each blur size (sigma) on its own and keeps the
    largest value per pixel. Here each size runs in its own thread - numpy and
    scipy let go of Python's interpreter lock while they compute, so threads
    really run at once - and the results are combined in sato's own order, so
    the output is the same to the last bit (checked on two register pages).
    None when this scikit-image is not the release it copies."""
    try:
        from importlib.metadata import version

        if not version("scikit-image").startswith(PARALLEL_SKIMAGE):
            return None
        from skimage._shared.utils import _supported_float_type
        from skimage.feature import hessian_matrix, hessian_matrix_eigvals
        from skimage.filters import sato as skimage_sato
    except Exception:  # another release, or not installed: Kraken uses its own
        return None
    from concurrent.futures import ThreadPoolExecutor

    def one_size(image, sigma, mode, cval):
        eigvals = hessian_matrix_eigvals(
            hessian_matrix(image, sigma, mode=mode, cval=cval, use_gaussian_derivatives=True)
        )
        eigvals = eigvals[:-1]
        return sigma**2 * np.prod(np.maximum(eigvals, 0), 0) ** (1 / len(eigvals))

    def sato(image, sigmas=range(1, 10, 2), black_ridges=True, mode="reflect", cval=0):
        if np.ndim(image) != 2:  # Kraken passes a 2-D heat map; anything else as before
            return skimage_sato(image, sigmas=sigmas, black_ridges=black_ridges, mode=mode, cval=cval)
        image = image.astype(_supported_float_type(image.dtype), copy=False)
        if not black_ridges:
            image = -image
        sigmas = list(sigmas)
        filtered_max = np.zeros_like(image)
        if not sigmas:
            return filtered_max
        with ThreadPoolExecutor(max_workers=len(sigmas)) as threads:
            per_size = list(threads.map(lambda sigma: one_size(image, sigma, mode, cval), sigmas))
        for vals in per_size:  # sato's order: the result is the same to the last bit
            filtered_max = np.maximum(filtered_max, vals)
        return filtered_max

    return sato


class _FiltersWithSato:
    """skimage.filters as Kraken's segmentation module sees it, with sato swapped."""

    def __init__(self, filters, sato):
        self._filters = filters
        self.sato = sato

    def __getattr__(self, name):
        return getattr(self._filters, name)


def _image_key(page_path):
    """A short fingerprint of the page file, to tell one page from another."""
    digest = hashlib.sha1()
    with open(page_path, "rb") as handle:
        for block in iter(lambda: handle.read(1 << 20), b""):
            digest.update(block)
    return digest.hexdigest()


def detected_lines(image, page_path, detector=kraken_lines, cache_path=None):
    """The detector's lines for this page, reusing an earlier run when it can.

    Finding the lines is almost all of a page's work (about 17 s on a small
    crop, 25 s on a register page), and it depends only on the pixels: moving
    a column marker or redrawing a field does not move the handwriting. So the
    result is kept beside the page, under a fingerprint of the page file, and
    a second run with different markers reuses it - well under a second.

    A page that was straightened, or replaced, has a different fingerprint and
    is detected again.
    """
    key = _image_key(page_path) if cache_path else None
    if key:
        try:
            with open(cache_path, encoding="utf-8") as handle:
                cached = json.load(handle)
            if cached.get("key") == key and isinstance(cached.get("lines"), list):
                detected_lines.used_device = cached.get("device")
                return cached["lines"], True
        except (OSError, ValueError):
            pass  # No cache yet, or an unreadable one: detect again.

    lines = detector(image)
    detected_lines.used_device = getattr(detector, "used_device", None)
    if key:
        try:
            os.makedirs(os.path.dirname(cache_path) or ".", exist_ok=True)
            with open(cache_path, "w", encoding="utf-8") as handle:
                json.dump({"key": key, "device": detected_lines.used_device, "lines": lines}, handle)
        except OSError:
            pass  # A page that cannot cache still scans, only slower.
    return lines, False


# ============================================================ cropping

def crop_line(image, polygon, out_path=None, fill=CROP_FILL, padding=CROP_PADDING):
    """Crop `image` to `polygon`, blanking everything outside it.

    The one crop function for every path: detected lines, legacy rectangles
    (four-point polygons), manual corrections, and therefore the training
    export, which copies these exact files. Returns the crop and its bounding
    box [x, y, w, h] in page pixels.

    `fill` is an RGB tuple, or "paper" for the local paper tone (the 75th
    percentile of the region around the line, which is mostly paper).
    """
    if isinstance(image, str):
        image = Image.open(image)
    image = image.convert("RGB")

    points = [(float(x), float(y)) for x, y in polygon]
    if len(points) < 3:
        raise ValueError("A line outline needs at least three points.")

    width, height = image.size
    x0 = max(0, int(math.floor(min(p[0] for p in points))))
    y0 = max(0, int(math.floor(min(p[1] for p in points))))
    x1 = min(width, int(math.ceil(max(p[0] for p in points))) + 1)
    y1 = min(height, int(math.ceil(max(p[1] for p in points))) + 1)
    if x1 - x0 < 2 or y1 - y0 < 2:
        raise ValueError("That outline is too small, or lies outside the page.")

    region = image.crop((x0, y0, x1, y1))
    if fill == "paper":
        pixels = np.asarray(region).reshape(-1, 3)
        fill = tuple(int(v) for v in np.percentile(pixels, 75, axis=0))
    mask = Image.new("L", region.size, 0)
    ImageDraw.Draw(mask).polygon([(x - x0, y - y0) for x, y in points], fill=255, outline=255)

    out = Image.new("RGB", (region.width + 2 * padding, region.height + 2 * padding), fill)
    out.paste(region, (padding, padding), mask)

    if out_path:
        os.makedirs(os.path.dirname(os.path.abspath(out_path)), exist_ok=True)
        out.save(out_path, "PNG")

    return out, [x0, y0, x1 - x0, y1 - y0]


# ============================================================ geometry input

def _rect_polygon(x, y, w, h):
    return [[x, y], [x + w, y], [x + w, y + h], [x, y + h]]


def _turned_rect_polygon(x, y, w, h, degrees):
    """A rectangle turned clockwise (as seen on screen) about its centre.

    Corners in the order top left, top right, bottom right, bottom left of the
    rectangle itself, so the first edge runs along its top.
    """
    if not degrees:
        return _rect_polygon(x, y, w, h)
    cx, cy = x + w / 2, y + h / 2
    cos, sin = math.cos(math.radians(degrees)), math.sin(math.radians(degrees))
    return [
        [cx + dx * cos - dy * sin, cy + dx * sin + dy * cos]
        for dx, dy in ((-w / 2, -h / 2), (w / 2, -h / 2), (w / 2, h / 2), (-w / 2, h / 2))
    ]


def _polygon_turn(polygon):
    """(centre, width, height, degrees) of a turned four-corner rectangle."""
    (x0, y0), (x1, y1), _, (x3, y3) = [(float(x), float(y)) for x, y in polygon[:4]]
    centre = (sum(float(p[0]) for p in polygon[:4]) / 4, sum(float(p[1]) for p in polygon[:4]) / 4)
    return centre, math.hypot(x1 - x0, y1 - y0), math.hypot(x3 - x0, y3 - y0), math.degrees(math.atan2(y1 - y0, x1 - x0))


def crop_turned_box(image, polygon, out_path=None, fill=CROP_FILL, padding=CROP_PADDING):
    """Crop a turned rectangle so that it reads level.

    A tilted field marker holds tilted writing. Masking its outline, as
    crop_line does, would hand TrOCR the writing still on a slant; this turns
    the rectangle upright instead. Returns the crop and the bounding box
    [x, y, w, h] of the turned rectangle in page pixels, like crop_line.
    """
    if isinstance(image, str):
        image = Image.open(image)
    image = image.convert("RGB")
    (cx, cy), w, h, degrees = _polygon_turn(polygon)
    if w < 2 or h < 2:
        raise ValueError("That outline is too small, or lies outside the page.")

    xs = [float(p[0]) for p in polygon]
    ys = [float(p[1]) for p in polygon]
    width, height = image.size
    x0, y0 = max(0, int(math.floor(min(xs)))), max(0, int(math.floor(min(ys))))
    x1, y1 = min(width, int(math.ceil(max(xs))) + 1), min(height, int(math.ceil(max(ys))) + 1)
    if x1 - x0 < 2 or y1 - y0 < 2:
        raise ValueError("That outline is too small, or lies outside the page.")
    if fill == "paper":
        pixels = np.asarray(image.crop((x0, y0, x1, y1))).reshape(-1, 3)
        fill = tuple(int(v) for v in np.percentile(pixels, 75, axis=0))

    out_w, out_h = int(round(w)) + 2 * padding, int(round(h)) + 2 * padding
    cos, sin = math.cos(math.radians(degrees)), math.sin(math.radians(degrees))
    # Output pixel (u, v) comes from the page point centre + turn(u - W/2, v - H/2).
    coefficients = (
        cos, -sin, cx - cos * out_w / 2 + sin * out_h / 2,
        sin, cos, cy - sin * out_w / 2 - cos * out_h / 2,
    )
    out = image.transform((out_w, out_h), Image.AFFINE, coefficients, resample=Image.BICUBIC, fillcolor=fill)

    if out_path:
        os.makedirs(os.path.dirname(os.path.abspath(out_path)), exist_ok=True)
        out.save(out_path, "PNG")

    return out, [x0, y0, x1 - x0, y1 - y0]


def _page_geometry(geometry, width, height):
    """Convert the template geometry (page fractions) into page pixels."""
    columns = []
    edges = geometry.get("column_edges")
    if not isinstance(edges, list) or len(edges) != len(geometry.get("columns") or []):
        edges = None
    for index, column in enumerate(geometry.get("columns") or []):
        x, y, w, h = [float(v) for v in column["box"]]
        columns.append({
            "index": index,
            "name": str(column.get("name") or f"Column {index + 1}"),
            "left": x * width,
            "right": (x + w) * width,
            "top": y * height,
            "bottom": (y + h) * height,
            # Edges a square moved sideways in Align: the points each runs through (page pixels).
            **({"drawn_edges": _drawn_edges(edges[index], width, height)} if edges else {}),
        })

    ruled = sorted(float(v) * height for v in (geometry.get("ruled_ys") or []))

    fields = []
    for index, field in enumerate(geometry.get("fields") or []):
        angle = float(field.get("angle") or 0.0)
        if field.get("polygon"):
            polygon = [[float(px) * width, float(py) * height] for px, py in field["polygon"]]
        else:
            x, y, w, h = [float(v) for v in field["box"]]
            polygon = _turned_rect_polygon(x * width, y * height, w * width, h * height, angle)
        fields.append({
            "index": index,
            "name": str(field.get("name") or f"Field {index + 1}"),
            "polygon": polygon,
            # A turned rectangle is cropped level (crop_turned_box).
            "turned": abs(angle) >= 0.05 and len(polygon) == 4,
            "person_group": field.get("person_group"),
            "person_field_order": field.get("person_field_order"),
        })

    return columns, ruled, fields


def _drawn_edges(pair, width, height):
    """One column's [left, right] drawn edges (geometry["column_edges"]) in page pixels:
    each (xs, ys) top to bottom, or None when the edge was not moved."""
    sides = (list(pair) + [None, None])[:2] if isinstance(pair, (list, tuple)) else [None, None]
    out = []
    for path in sides:
        try:
            points = np.asarray(path, float).reshape(-1, 2) if path else None
        except (TypeError, ValueError):
            points = None
        out.append(None if points is None or len(points) < 2 else (points[:, 0] * width, points[:, 1] * height))
    return out


def _page_paths(geometry, width, height):
    """The bent row lines (geometry["ruled_paths"]) in page pixels, as (xs, ys)
    pairs top to bottom, or None when the row lines are straight."""
    paths = geometry.get("ruled_paths")
    ruled = geometry.get("ruled_ys") or []
    if not paths or len(paths) != len(ruled):
        return None
    out = []
    for path in paths:
        points = np.asarray(path, float).reshape(-1, 2)
        if len(points) < 2:
            return None
        out.append((points[:, 0] * width, points[:, 1] * height))
    # Top to bottom, as ruled_ys (sorted the same way: by height at the page's middle).
    middles = [float(np.interp(width / 2, xs, ys)) for xs, ys in out]
    return [out[k] for k in np.argsort(middles, kind="stable")]


def _rows_in_column(column, ruled):
    """The rows (0-based) a ledger column marker reaches, or None for all of them.

    The user can shorten a column in Align to read only some of its rows: a
    stretch too faded or torn to read, or rows another hand filled in later.
    A row counts when its middle lies inside the marker, give or take a
    quarter row, so a marker stopping a little short of a row line still
    reaches that row. Measured on the grid as sent, before the rows are
    snapped to the page, so a snap of half a row moves no row in or out.
    """
    if len(ruled) < 2:
        return None
    reach = 0.25 * float(np.median(np.diff(ruled)))
    rows = {r for r in range(len(ruled) - 1)
            if column["top"] - reach <= (ruled[r] + ruled[r + 1]) / 2 <= column["bottom"] + reach}
    return None if len(rows) == len(ruled) - 1 else rows


def _rows_at(ruled, paths, x):
    """The row lines' heights at x: along the bent or turned lines when drawn
    (paths: (xs, ys) pairs), else as ruled (their height at the page's middle)."""
    if not paths or len(paths) != len(ruled):
        return ruled
    return [float(np.interp(x, xs, ys)) for xs, ys in paths]


def _keep_shortened_columns(before, after):
    """`after` (a fitted grid) with the columns the user shortened in Align still shortened.

    The fit and the rows taken from the page give every column the table's full
    height. A column the user cut to some rows keeps those same rows, at wherever
    the fitted row lines now put them.
    """
    old, new = before.get("columns") or [], after.get("columns") or []
    old_ruled = [float(y) for y in before.get("ruled_ys") or []]
    new_ruled = [float(y) for y in after.get("ruled_ys") or []]
    if len(old) != len(new) or len(old_ruled) < 2 or len(new_ruled) < 2:
        return after

    columns = []
    for was, now in zip(old, new):
        y, h = float(was["box"][1]), float(was["box"][3])
        rows = _rows_in_column({"top": y, "bottom": y + h}, old_ruled)
        reached = sorted(r for r in rows or () if r < len(new_ruled) - 1)
        if rows is not None and reached:
            top, bottom = new_ruled[reached[0]], new_ruled[reached[-1] + 1]
            now = {**now, "box": [now["box"][0], round(top, 5), now["box"][2], round(bottom - top, 5)]}
        columns.append(now)
    return {**after, "columns": columns}


# ============================================================ ink and rules

def _ink_mask(gray):
    """Dark-on-light ink, robust to stained and mottled paper."""
    from scipy import ndimage
    from skimage.filters import threshold_sauvola

    window = max(15, (min(gray.shape) // 40) | 1)
    local = threshold_sauvola(gray, window_size=window, k=0.25)
    # Sauvola alone turns flat paper grain into speckle; also require real
    # contrast against the paper tone.
    paper = float(np.percentile(gray, 90))
    ink = (gray < local) & (gray < paper - 35)

    labels, count = ndimage.label(ink)
    if count:
        sizes = np.bincount(labels.ravel())
        small = sizes < 6
        small[0] = False
        ink[small[labels]] = False
    return ink


def _fit(u, v):
    """Least-squares v = a + b*u with one outlier-trimming pass."""
    b, a = np.polyfit(u, v, 1)
    residual = v - (a + b * u)
    keep = np.abs(residual) <= max(1.5, 2.5 * float(np.std(residual)))
    if 10 <= keep.sum() < len(u):
        b, a = np.polyfit(u[keep], v[keep], 1)
    return float(a), float(b)


def _sliding(values, size, axis, combine):
    """`combine` (np.maximum, np.minimum or np.add) over a window of `size` along
    `axis`, the picture mirrored past its edges: scipy's 1-D filters of that size
    (size // 2 before each pixel), on small integers and a few times faster.
    A window is put together from windows half as long, doubled as often as needed."""
    before = size // 2
    pad = [(0, 0)] * values.ndim
    pad[axis] = (before, size - 1 - before)
    wide = np.pad(values, pad, mode="symmetric")

    def part(array, start, count):
        return array[start:start + count] if axis == 0 else array[:, start:start + count]

    length = values.shape[axis]
    if combine is np.add:
        # Windows that do not overlap: the powers of two that make up `size`.
        total, at, window, width = None, 0, wide, 1
        while True:
            if size & width:
                piece = part(window, at, length)
                total = piece.copy() if total is None else combine(total, piece, out=total)
                at += width
            if width * 2 > size:
                return total
            count = window.shape[axis] - width
            window = combine(part(window, 0, count), part(window, width, count))
            width *= 2
    # Largest or smallest: windows may overlap, so two of the longest doubling do.
    window, width = wide, 1
    while width * 2 <= size:
        count = window.shape[axis] - width
        window = combine(part(window, 0, count), part(window, width, count))
        width *= 2
    return combine(part(window, 0, length), part(window, size - width, length))


def _thin_dark(gray, axis):
    """Pixels darker than what a 9-px closing across the rules' direction leaves (see _rule_evidence)."""
    across = 0 if axis == "h" else 1
    background = _sliding(_sliding(gray, 9, across, np.maximum), 9, across, np.minimum)
    # A closing is never darker than the page, so this cannot wrap round.
    return (background - gray) > 15


def _grown(mask):
    """binary_dilation of a mask by a 3x3 square."""
    rows = mask.copy()
    rows[1:] |= mask[:-1]
    rows[:-1] |= mask[1:]
    out = rows.copy()
    out[:, 1:] |= rows[:, :-1]
    out[:, :-1] |= rows[:, 1:]
    return out


def _rule_evidence(gray, axis, length, bridge=None, dark=None):
    """Pixels that lie on long, thin, straight dark lines along one axis.

    Printed rules in old registers are often faint and one pixel wide, far
    lighter than the ink, so they are found from thin-line contrast rather
    than from the ink mask: a closing across the rule's direction erases a
    thin line, and the difference is the line. A pixel counts when most of a
    `length`-long window along the axis is also line.

    Where a rule crosses a rule of the other direction the thin-line contrast
    vanishes for a pixel or two, which would cut a rule inside a narrow
    column into pieces too short to count as print. `bridge` (the other
    direction's rule pixels) fills exactly those crossings. `dark`: _thin_dark
    of this page and axis, when the caller has it already.
    """
    if dark is None:
        dark = _thin_dark(gray, axis)
    if bridge is not None:
        dark = dark | bridge
    # How many of the window's pixels must be line: the least whose share is 0.55 (in float32, as measured).
    shares = (np.arange(length + 1) / length).astype(np.float32)
    need = int(np.argmax(shares >= np.float32(0.55)))
    run = _sliding(dark.astype(np.uint8 if length < 256 else np.uint16), length, 1 if axis == "h" else 0, np.add)
    return dark & (run >= need)


def _rule_pixels(gray, length=60):
    """Horizontal and vertical rule evidence, each bridged across the other."""
    upright = _thin_dark(gray, "v")
    vertical = _rule_evidence(gray, "v", length, dark=upright)
    horizontal = _rule_evidence(gray, "h", length, _grown(vertical))
    vertical = _rule_evidence(gray, "v", length, _grown(horizontal), dark=upright)
    return horizontal, vertical


def _merged_fragments(evidence, axis, max_thickness=None):
    """The rule evidence's long fragments, collinear ones merged: what _find_rules
    (which see) picks the rules from. The straight look at a page and the bending
    one start from the same, so they are found once for both."""
    from scipy import ndimage

    labels, _ = ndimage.label(evidence, structure=np.ones((3, 3), bool))
    extent = evidence.shape[1] if axis == "h" else evidence.shape[0]
    fragments = []
    for index, window in enumerate(ndimage.find_objects(labels), start=1):
        if window is None:
            continue
        # The window fits its fragment exactly: too short is seen without looking inside.
        along = window[1] if axis == "h" else window[0]
        if along.stop - along.start < 80:
            continue
        mask = labels[window] == index
        ys, xs = np.nonzero(mask)
        ys = ys + window[0].start
        xs = xs + window[1].start
        u, v = (xs, ys) if axis == "h" else (ys, xs)
        span = u.max() - u.min() + 1
        across = np.bincount(u - u.min())
        thickness = float(np.median(across[across > 0]))
        if max_thickness is not None and span < 0.5 * extent and thickness > max_thickness:
            continue
        a, b = _fit(u.astype(float), v.astype(float))
        fragments.append({"a": a, "b": b, "lo": int(u.min()), "hi": int(u.max()), "u": u, "v": v,
                          "window": window, "mask": mask, "thickness": thickness})

    # A rule broken by a crossing stroke, faded ink or a fold comes back as
    # several collinear fragments. Merge them and refit on all their pixels.
    fragments.sort(key=lambda f: f["a"] + f["b"] * (f["lo"] + f["hi"]) / 2)
    merged = []
    for fragment in fragments:
        if merged:
            last = merged[-1]
            probe = (max(last["lo"], fragment["lo"]) + min(last["hi"], fragment["hi"])) / 2
            if fragment["lo"] > last["hi"] or last["lo"] > fragment["hi"]:
                # Apart: compare them where the shorter one is. Out in the gap
                # a short, tilted stroke of writing, carried a few hundred
                # pixels along its own slope, can land on a rule it is nowhere
                # near: a "Legitimate" joined the row rule 400 px to its left
                # and was erased with it.
                shorter = min(last, fragment, key=lambda f: f["hi"] - f["lo"])
                probe = (shorter["lo"] + shorter["hi"]) / 2
            if abs((last["a"] + last["b"] * probe) - (fragment["a"] + fragment["b"] * probe)) <= 4:
                last["u"] = np.concatenate([last["u"], fragment["u"]])
                last["v"] = np.concatenate([last["v"], fragment["v"]])
                last["a"], last["b"] = _fit(last["u"].astype(float), last["v"].astype(float))
                last["lo"] = min(last["lo"], fragment["lo"])
                last["hi"] = max(last["hi"], fragment["hi"])
                last["members"].append(fragment)
                continue
        merged.append(dict(fragment, members=[fragment]))
    return merged


def _find_rules(evidence, axis, min_span, max_thickness=None, writing=None, near=0.0, bends=False, merged=None):
    """Straight printed rules along one axis.

    Returns (rules, pixels). Rules are {"a", "b", "lo", "hi", "covered",
    "thickness"} where the rule is v = a + b*u, u being x for horizontal rules
    and y for vertical ones, [lo, hi] the extent along u, "covered" how many
    pixels of that extent the rule was actually found on and "thickness" its
    mean thickness there. `pixels` marks every rule fragment long
    enough to be print rather than handwriting, including fragments too short
    or too bent to join a fitted rule; those still have to be erased.

    A printed rule is a hairline. On a small or low-resolution image, though,
    a row of lowercase letters is no taller than the thin-line test allows,
    and a written word passes for a rule. `max_thickness` rejects fragments
    thicker than that, unless they run across half the page, which only print
    does (page borders are thicker than the rules inside the table).

    Thickness alone does not settle it: the low joins of a cursive word
    ("itimate" in "Legitimate", 82 px long and 4 px thick on a real page) look
    like a stretch of printed rule, and erasing them cut the word to "Leg t".
    Such a stretch stands alone, inside a line of writing, away from every
    rule. So when `writing` (a mask of the detected lines of writing) is
    given, a fragment that joins no rule and lies mostly inside the writing
    is kept as ink, unless it runs within `near` pixels of a rule and is no
    thicker than that rule: a piece of a bent or broken rule stays with its
    rule and is erased. Writing resting on a rule is thicker than the print
    (on every stored page, 4 px joins 7 px above 2 px rules, "Legitimate",
    "Salustiana"), and erasing it cut "Legitimate" to "Ley t to".

    With `bends`, pieces that do not lie on one straight line are joined too,
    end to end, when one starts close to where the other ends (see
    _link_bent_rules): an old page's rule that waves, steps up or down part
    way across, or a column rule that leans and bends, comes back as one rule
    with its "path" (where it really runs) instead of as several short ones.
    """
    pixels = np.zeros(evidence.shape, bool)
    if merged is None:
        merged = _merged_fragments(evidence, axis, max_thickness)
    if bends:
        merged = _link_bent_rules([dict(rule) for rule in merged])

    rules = []
    thicknesses = []
    loose = []
    for rule in merged:
        covered = len(np.unique(rule["u"]))
        if covered >= min_span:
            rules.append({"a": rule["a"], "b": rule["b"], "lo": rule["lo"], "hi": rule["hi"],
                          "covered": int(covered), "thickness": len(rule["u"]) / covered})
            if bends:
                rules[-1]["path"] = _rule_path(rule["u"], rule["v"])
            thicknesses.append(float(np.median([member["thickness"] for member in rule["members"]])))
            for member in rule["members"]:
                pixels[member["window"]] |= member["mask"]
        else:
            loose.extend(rule["members"])

    for fragment in loose:
        if writing is not None:
            inside = float(np.mean(writing[fragment["window"]][fragment["mask"]]))
            u_mid = (fragment["lo"] + fragment["hi"]) / 2
            v_mid = fragment["a"] + fragment["b"] * u_mid
            by_a_rule = any(abs(rule["a"] + rule["b"] * u_mid - v_mid) <= near
                            and rule["lo"] - near <= u_mid <= rule["hi"] + near
                            and fragment["thickness"] <= thickness + 1
                            for rule, thickness in zip(rules, thicknesses))
            if inside >= 0.5 and not by_a_rule:
                continue  # the body of a written word, not print
        pixels[fragment["window"]] |= fragment["mask"]
    return rules, pixels


# Bend linking (_link_bent_rules): two pieces of one wavy or stepped rule may
# start this share of the rows' spacing apart (a step), at most BEND_STEP_MAX
# px, and lie this many rows apart end to end at most (a stretch the rule lost).
BEND_STEP = 0.35
BEND_STEP_MIN, BEND_STEP_MAX = 6.0, 30.0
BEND_GAP_ROWS = 1.5
BEND_GAP_MIN = 60.0
# Pieces may overlap this much end to end (a step drawn with a little overlap).
BEND_OVERLAP = 20.0
# How far in from a piece's end its height there is measured (pixels).
BEND_END_REACH = 25.0


def _rule_spacing(rules):
    """The typical distance between neighbouring rules (pixels), from long pieces side by side; None if unclear."""
    long_ones = [r for r in rules if r["hi"] - r["lo"] >= 150]
    distances = []
    for rule in long_ones:
        mid_u = (rule["lo"] + rule["hi"]) / 2
        mine = rule["a"] + rule["b"] * mid_u
        nearest = None
        for other in long_ones:
            if other is rule or not (other["lo"] <= mid_u <= other["hi"]):
                continue
            gap = abs(other["a"] + other["b"] * mid_u - mine)
            if gap > 8 and (nearest is None or gap < nearest):
                nearest = gap
        if nearest is not None:
            distances.append(nearest)
    return float(np.median(distances)) if len(distances) >= 3 else None


def _end_v(rule, side, reach=BEND_END_REACH):
    """A piece's height (v) at its low or high end, from its points within `reach` of it."""
    u, v = rule["u"], rule["v"]
    picked = u >= rule["hi"] - reach if side == "hi" else u <= rule["lo"] + reach
    return float(np.median(v[picked]))


def _middle(values):
    """np.median of a short list, without its overhead."""
    values = np.sort(values)
    half = len(values) // 2
    return float(values[half]) if len(values) % 2 else float((values[half - 1] + values[half]) / 2)


def _link_bent_rules(merged):
    """Rules joined where they bend or step (see _find_rules' `bends`).

    Starting from the longest, a rule takes in every piece that runs on from
    it: one whose end lies no more than a step (BEND_STEP of the rules'
    spacing) above or below the rule's nearest point beyond that end, at most
    BEND_GAP_ROWS rows along; or one lying in a stretch the rule skips (two
    pieces of a wave joined on a straight line pass over its crest), where it
    meets the rule's points on either side. Neighbouring rules are a whole
    row apart, so a piece never joins the rule above or below its own.
    """
    if len(merged) < 2:
        return merged
    spacing = _rule_spacing(merged)
    if spacing is None:
        return merged
    step = min(BEND_STEP_MAX, max(BEND_STEP_MIN, BEND_STEP * spacing))
    reach = max(BEND_GAP_MIN, BEND_GAP_ROWS * spacing)

    def ends(piece):
        """A piece's height at its low and high end, measured once."""
        if "ends" not in piece:
            piece["ends"] = (_end_v(piece, "lo"), _end_v(piece, "hi"))
        return piece["ends"]

    def runs_on(us, vs, piece):
        """Whether `piece` continues the rule whose points (sorted by u) are us, vs."""
        lo, hi = piece["lo"], piece["hi"]
        # The rule's own points under the piece: they must be the same line there.
        # (us runs upwards, so what lies in a stretch is a slice of it.)
        first, past = int(us.searchsorted(lo, "left")), int(us.searchsorted(hi, "right"))
        overlap = past - first
        if overlap >= 5:
            mine = np.interp(us[first:past], piece["path"][0], piece["path"][1])
            if _middle(np.abs(vs[first:past] - mine)) > step:
                return False
        # The rule's nearest end beyond each end of the piece, carried on
        # along its own slope there to where the piece starts.
        near = []
        if first > 0 and us[first - 1] >= lo - reach:
            near.append(abs(_carried(us, vs, first - 1, -1, lo) - ends(piece)[0]))
        if past < len(us) and us[past] <= hi + reach:
            near.append(abs(_carried(us, vs, past, 1, hi) - ends(piece)[1]))
        if not near:
            # Overlapping only: joined when the overlap agrees (checked above).
            return overlap >= 5
        return min(near) <= step

    pieces = sorted(merged, key=lambda r: -(r["hi"] - r["lo"]))
    for piece in pieces:
        piece["path"] = _rule_path(piece["u"], piece["v"])
    used = [False] * len(pieces)
    linked = []
    for start, piece in enumerate(pieces):
        if used[start]:
            continue
        used[start] = True
        group = [piece]
        us, vs = piece["path"]
        while True:
            joined = False
            for k, other in enumerate(pieces):
                if used[k] or other["lo"] > us[-1] + reach or other["hi"] < us[0] - reach:
                    continue
                if runs_on(us, vs, other):
                    used[k] = True
                    group.append(other)
                    u = np.concatenate([g["u"] for g in group])
                    v = np.concatenate([g["v"] for g in group])
                    us, vs = _rule_path(u, v)
                    joined = True
            if not joined:
                break
        if len(group) == 1:
            linked.append(piece)
            continue
        u = np.concatenate([g["u"] for g in group])
        v = np.concatenate([g["v"] for g in group])
        b, a = np.polyfit(u.astype(float), v.astype(float), 1)
        linked.append(dict(piece, u=u, v=v, a=float(a), b=float(b), lo=int(u.min()), hi=int(u.max()),
                           members=[m for g in group for m in g["members"]]))
    return linked


def _carried(us, vs, k, direction, u):
    """A path's height at `u`, carried on from its point k along its slope over
    the last few points behind it (`direction` -1: the points before k)."""
    lo, hi = (max(0, k - 4), k + 1) if direction < 0 else (k, min(len(us), k + 5))
    if hi - lo >= 2 and us[hi - 1] > us[lo]:
        slope = float(np.polyfit(us[lo:hi], vs[lo:hi], 1)[0])
    else:
        slope = 0.0
    slope = max(-0.5, min(0.5, slope))
    return float(vs[k] + slope * (u - us[k]))


def _rule_path(u, v, step=10):
    """Where a rule really runs: its median height (v) every `step` px along it, as (us, vs)."""
    u = np.asarray(u, dtype=float)
    v = np.asarray(v, dtype=float)
    bins = np.floor((u - u.min()) / step).astype(int)
    # Per bin at once: sorted by bin, then height; the middle one of each bin.
    order = np.lexsort((v, bins))
    bins, u, v = bins[order], u[order], v[order]
    starts = np.flatnonzero(np.r_[True, bins[1:] != bins[:-1]])
    counts = np.diff(np.r_[starts, len(bins)])
    vs = v[starts + (counts - 1) // 2]
    us = np.add.reduceat(u, starts) / counts
    return us, vs


def _along_gap(upper, lower, samples=25):
    """How far below `upper` the rule `lower` runs, the median over where both
    run (pixels); None when they share less than 100 px."""
    lo, hi = max(upper["lo"], lower["lo"]), min(upper["hi"], lower["hi"])
    if hi - lo < 100:
        return None
    return float(np.median([_rule_at(lower, u) - _rule_at(upper, u) for u in np.linspace(lo, hi, samples)]))


def _rule_at(rule, u):
    """A rule's height (v) at `u` along it: on its path where it has one, beyond
    its ends carried on at its overall slope; a straight rule's fitted line."""
    path = rule.get("path")
    if path is None or len(path[0]) == 0:
        return rule["a"] + rule["b"] * u
    us, vs = path
    if u < us[0]:
        return float(vs[0] + rule["b"] * (u - us[0]))
    if u > us[-1]:
        return float(vs[-1] + rule["b"] * (u - us[-1]))
    return float(np.interp(u, us, vs))


def _rule_band(h_pixels, v_pixels):
    """Where the printed rules are, widened to cover their faint edges.

    Built from the rule pixels themselves rather than from fitted straight
    lines: old pages curl, so a rule bends a pixel or two across the table and
    a straight fit would miss it at one end and cut into handwriting at the
    other.
    """
    from scipy import ndimage

    h_band = ndimage.binary_dilation(h_pixels, structure=np.ones((5, 7), bool))
    v_band = ndimage.binary_dilation(v_pixels, structure=np.ones((7, 5), bool))
    return h_band, v_band


def _remove_rules(ink, h_band, v_band):
    """Ink without the printed rules, keeping the strokes that meet a rule.

    Components are what decide which line a stroke belongs to. With the rules
    left in, every letter touching a rule would join one page-wide component.
    Erasing the whole band, though, would also erase the tip of a capital that
    ends on a rule and cut a tail that crosses one. So strokes are grown back
    into the band across the rule - up and down through horizontal rules,
    sideways through vertical ones - and never along it.
    """
    from scipy import ndimage

    band = h_band | v_band
    clean = ink & ~band
    across_h = np.ones((5, 1), bool)
    across_v = np.ones((1, 5), bool)
    grown = clean
    for _ in range(2):
        reach = (ndimage.binary_dilation(grown, structure=across_h) & h_band) \
            | (ndimage.binary_dilation(grown, structure=across_v) & v_band)
        grown = clean | (ink & reach)
    return grown


# ============================================================ grid refinement

class Rule:
    """A printed rule: v = a + b*u (y from x for rows, x from y for columns)."""

    __slots__ = ("a", "b", "matched")

    def __init__(self, a, b, matched):
        self.a = float(a)
        self.b = float(b)
        self.matched = matched

    def at(self, u):
        return self.a + self.b * u

    def to_json(self):
        return {"a": round(self.a, 3), "b": round(self.b, 6), "matched": self.matched}


class PathRule(Rule):
    """A row rule that bends: a row line drawn bent or turned on its own in
    Align (a curled page), read along the points it is drawn through and
    carried on at its overall slope past its ends. `a` and `b` are the straight
    line nearest it, for what only needs that."""

    __slots__ = ("us", "vs")

    def __init__(self, us, vs, matched):
        us = np.asarray(us, float)
        vs = np.asarray(vs, float)
        order = np.argsort(us, kind="stable")
        us, vs = us[order], vs[order]
        # Two pieces ending on one column edge at different heights: one point, half way.
        unique, index = np.unique(np.round(us, 3), return_inverse=True)
        self.us = unique
        self.vs = np.array([float(vs[index == k].mean()) for k in range(len(unique))])
        if len(self.us) >= 2:
            b, a = np.polyfit(self.us, self.vs, 1)
        else:
            a, b = float(self.vs[0]), 0.0
        super().__init__(a, b, matched)

    def at(self, u):
        u = np.asarray(u, dtype=float)
        inside = np.interp(u, self.us, self.vs)
        before = self.vs[0] + self.b * (u - self.us[0])
        after = self.vs[-1] + self.b * (u - self.us[-1])
        out = np.where(u < self.us[0], before, np.where(u > self.us[-1], after, inside))
        return float(out) if out.ndim == 0 else out

    def to_json(self):
        return {**super().to_json(),
                "path": [[round(float(u), 1), round(float(v), 1)] for u, v in zip(self.us, self.vs)]}


def _rule_from_json(rule):
    """A Rule (or PathRule, for a bent one) as process_page saved it in lines.json."""
    if rule.get("path"):
        points = np.asarray(rule["path"], float)
        return PathRule(points[:, 0], points[:, 1], rule.get("matched", True))
    return Rule(rule["a"], rule["b"], rule.get("matched", True))


def _global_fit(expected, detected, probe, reach, tolerance, stretch=0.04, pivot="mean"):
    """The shift and stretch that line the expected rules up with the printed ones.

    Found before any rule is snapped on its own, so a template aligned a
    little off, or dragged a little too tall or short, still matches every
    rule to its own printed line rather than to its neighbour.

    `stretch` is how far the spacing may change either way. `pivot` is the
    line the stretch is about: "mean" (the middle), or "first" for rows. Rows
    pivot on the first line because that is where the user put the table's top:
    stretching about the middle couples the scale to a shift, so a template
    5% off in row height can only be matched by sliding a whole row, and a
    limit on how far the top may move (`reach`) would then rule out the right
    fit.
    """
    wanted = np.asarray(expected, float)
    if not detected or len(wanted) == 0:
        return wanted
    printed = np.array([rule["a"] + rule["b"] * probe for rule in detected])
    anchor = float(wanted[0]) if pivot == "first" else float(wanted.mean())
    best, best_score = wanted, -1.0
    for scale in np.arange(1.0 - stretch, 1.0 + stretch + 1e-6, 0.0025):
        scaled = anchor + (wanted - anchor) * scale
        for shift in np.arange(-reach, reach + 0.5, 1.0):
            moved = scaled + shift
            distances = np.abs(printed[None, :] - moved[:, None]).min(axis=1)
            score = float(np.clip(1.0 - distances / tolerance, 0.0, 1.0).sum())
            # Among equally good fits prefer the smallest correction.
            score -= abs(shift) / (20.0 * max(reach, 1.0)) + abs(scale - 1.0)
            if score > best_score:
                best, best_score = moved, score
    return best


def _snap(expected, detected, probe, tolerance, fallback_slope, reach=0.0, stretch=0.04, pivot="mean"):
    """Match expected rule positions to detected rules, one to one and in order.

    Unmatched positions keep their expected place shifted by the offset of
    their matched neighbours, so a faded rule does not throw off its row.
    """
    if reach > 0:
        expected = list(_global_fit(expected, detected, probe, reach, tolerance, stretch, pivot))
    candidates = []
    for i, value in enumerate(expected):
        for j, rule in enumerate(detected):
            distance = abs(rule["a"] + rule["b"] * probe - value)
            if distance <= tolerance:
                candidates.append((distance, i, j))
    candidates.sort()

    matched = {}
    used = set()
    for distance, i, j in candidates:
        if i in matched or j in used:
            continue
        matched[i] = j
        used.add(j)

    # Keep order: drop any match that would put rules out of sequence.
    order = sorted(matched)
    for k in range(1, len(order)):
        prev, cur = order[k - 1], order[k]
        if prev in matched and cur in matched:
            prev_value = detected[matched[prev]]["a"] + detected[matched[prev]]["b"] * probe
            cur_value = detected[matched[cur]]["a"] + detected[matched[cur]]["b"] * probe
            if cur_value <= prev_value:
                del matched[cur]

    slopes = [detected[j]["b"] for j in matched.values()]
    slope = float(np.median(slopes)) if slopes else fallback_slope
    known = sorted(matched)
    offsets = [detected[matched[i]]["a"] + detected[matched[i]]["b"] * probe - expected[i] for i in known]

    rules = []
    for i, value in enumerate(expected):
        if i in matched:
            rule = detected[matched[i]]
            rules.append(Rule(rule["a"], rule["b"], True))
            continue
        offset = float(np.interp(i, known, offsets)) if known else 0.0
        at_probe = value + offset
        rules.append(Rule(at_probe - slope * probe, slope, False))
    return rules


def _snap_columns(columns, v_rules, probe, row_height):
    """Snap column edges to the printed vertical rules.

    Neighbouring columns usually share one rule, so edges closer together
    than a few pixels are snapped as a single boundary.
    """
    edges = []  # (position, [(column, side), ...])
    for column in sorted(columns, key=lambda c: c["left"]):
        for side in ("left", "right"):
            position = column[side]
            if edges and abs(edges[-1][0] - position) <= max(4.0, 0.15 * row_height):
                edges[-1][1].append((column, side))
                edges[-1] = ((edges[-1][0] + position) / 2, edges[-1][1])
            else:
                edges.append((position, [(column, side)]))

    widths = [c["right"] - c["left"] for c in columns]
    tolerance = min(0.3 * min(widths), 0.6 * row_height) if widths else 0.6 * row_height
    snapped = _snap([e[0] for e in edges], v_rules, probe, tolerance, 0.0, reach=0.5 * row_height)
    for rule, (_, owners) in zip(snapped, edges):
        for column, side in owners:
            column[f"{side}_rule"] = rule


def _use_drawn_edges(columns):
    """Column edges a square moved sideways in Align are read as drawn, not snapped to a printed rule.

    A rule that leans or curls (a curled page) is followed row by row: the edge is a
    PathRule through the points the user placed (x as a function of y). Edges that were
    not moved keep the printed rule they were snapped to. Neighbouring columns that
    share an edge were given the same points, so they stay joined.
    """
    for column in columns:
        for side, path in zip(("left", "right"), column.get("drawn_edges") or (None, None)):
            if path is None:
                continue
            xs, ys = path
            rule = PathRule(ys, xs, True)
            column[f"{side}_rule"] = rule
            column[f"drawn_{side}"] = rule


# ============================================================ line helpers

class Line:
    """One outlined line. Coordinates are page pixels."""

    def __init__(self, baseline, parts, source, column=None):
        self.baseline = np.asarray(baseline, float)
        self.baseline = self.baseline[np.argsort(self.baseline[:, 0])]
        self.parts = parts  # boundary polygons, list of (N, 2) arrays
        self.source = source
        self.column = column
        self.row = None
        self.flags = []
        self.polygon = None
        self.field = None

    @property
    def x0(self):
        return float(self.baseline[0, 0])

    @property
    def x1(self):
        return float(self.baseline[-1, 0])

    @property
    def cx(self):
        return (self.x0 + self.x1) / 2

    @property
    def width(self):
        return self.x1 - self.x0

    def y_at(self, x):
        return float(np.interp(x, self.baseline[:, 0], self.baseline[:, 1]))

    @property
    def y(self):
        """Median baseline height: the line's position for row assignment."""
        return float(np.median(self.baseline[:, 1]))


# Every crop in the table holds only what lies inside its cell as drawn in Align:
# between the row lines and column edges the user placed (before they are
# snapped to the printed rules, which the writing sits on). A capital or tail
# that crosses a drawn line is cut there, and a neighbour's stroke that reaches
# in is left out. Which row a line is read for is still decided as before (rows
# matched to where this page's writing sits), so a grid placed a little off, or a
# template a few percent off, keeps every line in its own row.
CLIP_TO_DRAWN_GRID = True


def _outline_shape(polygon):
    from shapely.geometry import Polygon

    if polygon is None or len(polygon) < 3:
        return None
    shape = Polygon(polygon)
    if not shape.is_valid:
        shape = shape.buffer(0)
    return None if shape.is_empty else shape


def _clip_to_box(shape, left, top, right, bottom):
    """The outline cut to a rectangle, as a point list, or None when nothing is left."""
    from shapely.geometry import box

    piece = shape.intersection(box(left, top, right, bottom))
    if piece.is_empty:
        return None
    if piece.geom_type != "Polygon":
        polygons = [g for g in getattr(piece, "geoms", []) if g.geom_type == "Polygon"]
        if not polygons:
            return None
        piece = max(polygons, key=lambda g: g.area)
    if piece.area < 1.0:
        return None
    return [[round(float(x), 1), round(float(y), 1)] for x, y in piece.exterior.coords[:-1]]


def _clip_to_cell(shape, left, right, top, bottom, steps=24):
    """The outline cut to a cell between two bent row lines (Rules), as a point list, or None."""
    from shapely.geometry import Polygon

    xs = np.linspace(left, right, steps)
    cell = Polygon(list(zip(xs, np.atleast_1d(top.at(xs)))) + list(zip(xs[::-1], np.atleast_1d(bottom.at(xs[::-1])))))
    if not cell.is_valid:
        cell = cell.buffer(0)
    piece = shape.intersection(cell)
    if piece.is_empty:
        return None
    if piece.geom_type != "Polygon":
        polygons = [g for g in getattr(piece, "geoms", []) if g.geom_type == "Polygon"]
        if not polygons:
            return None
        piece = max(polygons, key=lambda g: g.area)
    if piece.area < 1.0:
        return None
    return [[round(float(x), 1), round(float(y), 1)] for x, y in piece.exterior.coords[:-1]]


def _edge_at(edge, y):
    """x of a column edge at height y: a Rule (x from y), or a plain x."""
    return float(edge.at(y)) if isinstance(edge, Rule) else float(edge)


def _clip_to_drawn_cell(shape, left, right, top, bottom, steps=24):
    """The outline cut to a cell between two row lines and two column edges, any of which may be
    a Rule (bent or slanted) or a plain number, as a point list, or None.

    Row lines give y from x, column edges x from y, so each corner is found by letting the
    row line and the column edge settle on each other, and the cell is walked round: along
    the top row line, down the right edge, back along the bottom row line, up the left edge.
    """
    from shapely.geometry import Polygon

    def row_y(line, x):
        return float(line.at(x)) if isinstance(line, Rule) else float(line)

    def corner(row, edge, start):
        x = start
        for _ in range(4):
            x = _edge_at(edge, row_y(row, x))
        return x

    start = _edge_at(left, row_y(top, _edge_at(left, 0.0)))
    xl_top, xr_top = corner(top, left, start), corner(top, right, start)
    xl_bottom, xr_bottom = corner(bottom, left, xl_top), corner(bottom, right, xr_top)
    if xr_top <= xl_top or xr_bottom <= xl_bottom:
        return None
    top_xs = np.linspace(xl_top, xr_top, steps)
    bottom_xs = np.linspace(xr_bottom, xl_bottom, steps)
    right_ys = np.linspace(row_y(top, xr_top), row_y(bottom, xr_bottom), steps)
    left_ys = np.linspace(row_y(bottom, xl_bottom), row_y(top, xl_top), steps)
    ring = ([(float(x), row_y(top, x)) for x in top_xs]
            + [(_edge_at(right, y), float(y)) for y in right_ys]
            + [(float(x), row_y(bottom, x)) for x in bottom_xs]
            + [(_edge_at(left, y), float(y)) for y in left_ys])
    cell = Polygon(ring)
    if not cell.is_valid:
        cell = cell.buffer(0)
    piece = shape.intersection(cell)
    if piece.is_empty:
        return None
    if piece.geom_type != "Polygon":
        polygons = [g for g in getattr(piece, "geoms", []) if g.geom_type == "Polygon"]
        if not polygons:
            return None
        piece = max(polygons, key=lambda g: g.area)
    if piece.area < 1.0:
        return None
    return [[round(float(x), 1), round(float(y), 1)] for x, y in piece.exterior.coords[:-1]]


def _keep_to_drawn_cells(lines, columns, rows, edges=None):
    """Cut every table line's outline to its cell as drawn.

    `columns` maps a column index to its drawn (left, top, right, bottom) and
    `rows` are the drawn row lines (heights, or Rules for lines drawn bent),
    all in page pixels on the page as read. A
    line's cell is its column and the row it was given. Lines without a row
    (flagged no_row), and lines that nothing of would be left of (a grid placed
    far off the writing), are left as they were: an empty crop reads nothing.

    `edges` maps a column index to its (left, right) edge Rules where a square moved
    that edge sideways in Align (None for one that was not): the cell then runs along them.
    """
    if len(rows) < 2:
        return
    for line in lines:
        if (line.field is not None or line.column not in columns or line.row is None
                or FLAG_NO_ROW in line.flags or not 0 <= line.row < len(rows) - 1):
            continue
        shape = _outline_shape(line.polygon)
        if shape is None:
            continue
        left, _, right, _ = columns[line.column]
        top, bottom = rows[line.row], rows[line.row + 1]
        drawn_left, drawn_right = (edges or {}).get(line.column) or (None, None)
        if drawn_left is not None or drawn_right is not None:
            clipped = _clip_to_drawn_cell(shape, drawn_left if drawn_left is not None else left,
                                          drawn_right if drawn_right is not None else right, top, bottom)
        elif isinstance(top, Rule):
            clipped = _clip_to_cell(shape, left, right, top, bottom)
        else:
            clipped = _clip_to_box(shape, left, top, right, bottom)
        if clipped is not None:
            line.polygon = clipped


def _clip_polygon(points, lo, hi):
    """Clip a polygon to lo <= x <= hi. Returns the largest piece or None."""
    from shapely.geometry import Polygon, box

    shape = Polygon(points)
    if not shape.is_valid:
        shape = shape.buffer(0)
    if shape.is_empty:
        return None
    piece = shape.intersection(box(lo, -1e6, hi, 1e6))
    if piece.is_empty:
        return None
    if piece.geom_type != "Polygon":
        polygons = [g for g in getattr(piece, "geoms", []) if g.geom_type == "Polygon"]
        if not polygons:
            return None
        piece = max(polygons, key=lambda g: g.area)
    return np.asarray(piece.exterior.coords, float)


def _clip_baseline(baseline, lo, hi):
    xs, ys = baseline[:, 0], baseline[:, 1]
    lo = max(lo, xs[0])
    hi = min(hi, xs[-1])
    if hi - lo < 2:
        return None
    inner = baseline[(xs > lo) & (xs < hi)]
    start = [lo, float(np.interp(lo, xs, ys))]
    end = [hi, float(np.interp(hi, xs, ys))]
    return np.vstack([[start], inner, [end]]) if len(inner) else np.array([start, end])


def _column_edges(columns, y):
    return [(c["left_rule"].at(y), c["right_rule"].at(y)) for c in columns]


def _split_at_columns(line, columns, ink, row_height, removed=()):
    """Cut a detected line where it crosses a column rule.

    The cut goes through the emptiest ink column near the rule, so text that
    overflows its column by a letter or two is not sliced through.

    `removed` are the printed columns the user removed (_removed_columns). Their
    rules are cut as well: the detector often runs one line from an Informant
    straight on into the Remarks beside it, and with Informant removed that
    line was either read whole as the Remarks or, mostly Informant, dropped
    with the Remarks in it.
    """
    y = line.y
    edges = _column_edges(columns, y)
    boundaries = [(edges[k][1] + edges[k + 1][0]) / 2 for k in range(len(edges) - 1)]
    boundaries += [rule.at(y) for span in removed for rule in span]
    cuts = sorted(b for b in boundaries if line.x0 + 6 < b < line.x1 - 6)
    if not cuts:
        return [line]

    top = int(max(0, y - 0.8 * row_height))
    bottom = int(min(ink.shape[0], y + 0.2 * row_height))
    window = max(6, int(0.35 * row_height))
    refined = []
    for boundary in cuts:
        lo = int(max(line.x0 + 4, boundary - window))
        hi = int(min(line.x1 - 4, boundary + window))
        if hi <= lo:
            refined.append(boundary)
            continue
        profile = ink[top:bottom, lo:hi + 1].sum(axis=0).astype(float)
        # Prefer the rule itself when several columns are equally empty.
        xs = np.arange(lo, hi + 1)
        profile += np.abs(xs - boundary) / (4.0 * window)
        refined.append(float(xs[int(np.argmin(profile))]))

    bounds = [-1e6] + sorted(refined) + [1e6]
    pieces = []
    for lo, hi in zip(bounds[:-1], bounds[1:]):
        baseline = _clip_baseline(line.baseline, lo, hi)
        if baseline is None or baseline[-1, 0] - baseline[0, 0] < 6:
            continue
        parts = [p for p in (_clip_polygon(part, lo, hi) for part in line.parts) if p is not None]
        if not parts:
            continue
        pieces.append(Line(baseline, parts, line.source))
    return pieces


def _column_for(line, columns):
    """Column whose span holds most of the line, or None."""
    edges = _column_edges(columns, line.y)
    best, best_overlap = None, 0.0
    for index, (left, right) in enumerate(edges):
        overlap = min(line.x1, right) - max(line.x0, left)
        if overlap > best_overlap:
            best, best_overlap = index, overlap
    if best is None or best_overlap < 0.4 * max(1.0, line.width):
        return None
    return best


def _printed_dividers(v_rules, top, bottom, width):
    """The page's printed column rules: vertical rules down most of the table.

    The scan's own border is left out (SCAN_BORDER).
    """
    border = SCAN_BORDER * width
    middle = (top + bottom) / 2
    return [Rule(r["a"], r["b"], True) for r in v_rules
            if min(r["hi"], bottom) - max(r["lo"], top) >= 0.5 * (bottom - top)
            and border <= r["a"] + r["b"] * middle <= width - border]


def _removed_columns(columns, dividers, y, row_height):
    """The printed columns beside or between the kept ones: those the user removed.

    Returns (left, right) Rule pairs. Past a kept column's outer edge the
    printed table goes on when another printed rule stands at least
    MIN_COLUMN_WIDTH rows further out; the span then runs to the last printed
    rule that way. Beyond the table's own frame (the margin) nothing is
    removed, so writing that runs into the margin still belongs to its cell.
    Between two kept columns that do not touch, the space is a removed column
    when printed rules bound it on both sides.
    """
    kept = sorted(columns, key=lambda c: c["left_rule"].at(y))
    if not kept:
        return []
    least = MIN_COLUMN_WIDTH * row_height
    spans = []
    first = kept[0]["left_rule"]
    outside = [d for d in dividers if d.at(y) <= first.at(y) - least]
    if outside:
        spans.append((min(outside, key=lambda d: d.at(y)), first))
    for a, b in zip(kept, kept[1:]):
        right, left = a["right_rule"], b["left_rule"]
        if left.at(y) - right.at(y) >= least and right.matched and left.matched:
            spans.append((right, left))
    last = kept[-1]["right_rule"]
    outside = [d for d in dividers if d.at(y) >= last.at(y) + least]
    if outside:
        spans.append((last, max(outside, key=lambda d: d.at(y))))
    return spans


def _without_removed(ink, spans, top, bottom, fields=()):
    """Ink less every stroke that lies mostly inside a removed column.

    Nothing reads a removed column, so its writing must not end up in a kept
    line's outline: a name's last letter reaching across the rule would
    otherwise be given whole to the Remarks beside it. A rectangle field
    (`fields`, polygons) drawn over such a column still reads it, so its ink
    stays.
    """
    from scipy import ndimage

    if not spans:
        return ink
    canvas = Image.new("1", (ink.shape[1], ink.shape[0]), 0)
    draw = ImageDraw.Draw(canvas)
    for left, right in spans:
        draw.polygon([(left.at(top), top), (right.at(top), top), (right.at(bottom), bottom),
                      (left.at(bottom), bottom)], fill=1)
    for polygon in fields:
        draw.polygon([tuple(point) for point in polygon], fill=0)
    area = np.asarray(canvas, dtype=bool)
    labels, count = ndimage.label(ink, structure=np.ones((3, 3), bool))
    inside = np.bincount(labels[area], minlength=count + 1)
    total = np.bincount(labels.ravel(), minlength=count + 1)
    drop = 2 * inside >= total
    drop[0] = False
    return ink & ~drop[labels]


def _x_overlap(a, b):
    return min(a.x1, b.x1) - max(a.x0, b.x0)


def _merge(a, b):
    baseline = np.vstack([a.baseline, b.baseline])
    merged = Line(baseline, a.parts + b.parts, a.source, a.column)
    merged.row = a.row
    return merged


def _merge_side_by_side(lines, row_height):
    """Join pieces of one written line that the detector returned separately."""
    lines = sorted(lines, key=lambda line: line.x0)
    changed = True
    while changed:
        changed = False
        for i in range(len(lines)):
            for j in range(i + 1, len(lines)):
                a, b = lines[i], lines[j]
                same_height = abs(a.y - b.y) <= 0.3 * row_height
                overlap = _x_overlap(a, b)
                side_by_side = overlap <= 0.25 * min(a.width, b.width)
                duplicate = overlap >= 0.6 * min(a.width, b.width) and abs(a.y - b.y) <= 0.15 * row_height
                if same_height and (side_by_side or duplicate):
                    lines[i] = _merge(a, b)
                    del lines[j]
                    changed = True
                    break
            if changed:
                break
    return lines


# ============================================================ rows

def _row_frame(rules, x):
    """Tops and heights of every row band at x."""
    ys = np.array([rule.at(x) for rule in rules])
    return ys[:-1], np.diff(ys)


def _band_row(y, x, rules):
    """The row whose two grid lines enclose height y at x, or None outside the table.

    The grid the user aligned is the last word: writing that sits away from
    where this page's writing usually sits (on or across a printed rule) still
    goes in the row its middle is drawn in, instead of being left for the
    reviewer to place.
    """
    tops, heights = _row_frame(rules, x)
    if len(tops) == 0:
        return None
    k = int(np.searchsorted(tops + heights, y))
    if 0 <= k < len(tops) and tops[k] <= y <= tops[k] + heights[k]:
        return k
    return None


def _writing_middle(line):
    """Half way down a line's writing (its outline when it has one, else a little above its baseline)."""
    ys = [float(point[1]) for part in (line.parts or []) for point in np.asarray(part).reshape(-1, 2)]
    if ys:
        return (min(ys) + max(ys)) / 2
    return line.y


def _writing_offset(lines, rules):
    """Where in a row this page's writing usually sits, as a fraction of it.

    Measured from the data rather than assumed, because some registers are
    written on the rule and others mid-row. A circular mean keeps baselines
    just above and just below a rule from averaging to mid-row.
    """
    angles = []
    for line in lines:
        tops, heights = _row_frame(rules, line.cx)
        k = int(np.searchsorted(tops + heights, line.y))
        if 0 <= k < len(tops) and heights[k] > 0:
            angles.append(2 * math.pi * (line.y - tops[k]) / heights[k])
    if not angles:
        return 0.75
    mean = math.atan2(np.mean(np.sin(angles)), np.mean(np.cos(angles))) / (2 * math.pi)
    mean %= 1.0
    # Writing sits on or above its row's bottom rule, so a mean just past a
    # rule means the bottom of the row above, not the top of the one below.
    return mean + 1.0 if mean < 0.25 else mean


def _assign_rows(lines, rules, offset):
    """Place each line of one column in a row, keeping reading order.

    Dynamic programming over lines sorted top to bottom: rows never go back
    up, each line prefers the row whose usual writing height it is closest
    to, and a second line in an occupied row pays SHARE_PENALTY. This is what
    keeps a line that drifts across a rule in its own row.
    """
    if not lines:
        return
    lines.sort(key=lambda line: line.y)
    n_rows = len(rules) - 1
    cost = np.zeros((len(lines), n_rows))
    for i, line in enumerate(lines):
        tops, heights = _row_frame(rules, line.cx)
        expected = tops + offset * heights
        cost[i] = ((line.y - expected) / np.maximum(heights, 1.0)) ** 2

    best = np.full((len(lines), n_rows), np.inf)
    back = np.zeros((len(lines), n_rows), dtype=int)
    best[0] = cost[0]
    for i in range(1, len(lines)):
        running_min = np.inf
        running_arg = -1
        for r in range(n_rows):
            # Option 1: previous line in an earlier row.
            option_new = running_min
            # Option 2: previous line in this same row (shared cell).
            option_share = best[i - 1, r] + SHARE_PENALTY
            if option_new <= option_share:
                best[i, r] = cost[i, r] + option_new
                back[i, r] = running_arg
            else:
                best[i, r] = cost[i, r] + option_share
                back[i, r] = r
            if best[i - 1, r] < running_min:
                running_min = best[i - 1, r]
                running_arg = r

    r = int(np.argmin(best[-1]))
    for i in range(len(lines) - 1, -1, -1):
        lines[i].row = r
        lines[i].row_distance = math.sqrt(cost[i, r])
        r = int(back[i, r]) if i > 0 else r

    # Far from where this page's writing usually sits (on or across a rule): the
    # grid decides, the row its writing's middle is drawn in. Only writing
    # outside every row is left without one.
    for line in lines:
        if line.row_distance <= NO_ROW_DISTANCE:
            continue
        band = _band_row(_writing_middle(line), line.cx, rules)
        if band is None:
            line.flags.append(FLAG_NO_ROW)
        else:
            line.row = band


def _nearest_row(y, x, rules, offset, middle=None):
    """Row for a single outline (manual corrections), or None outside the table.

    Away from where writing usually sits, the row whose grid lines enclose
    `middle` (the writing's middle; `y` when not given) is used.
    """
    tops, heights = _row_frame(rules, x)
    expected = tops + offset * heights
    distances = np.abs(y - expected) / np.maximum(heights, 1.0)
    r = int(np.argmin(distances))
    if distances[r] > NO_ROW_DISTANCE:
        return _band_row(y if middle is None else middle, x, rules), float(distances[r])
    return r, float(distances[r])


def _rows_do_not_fit(written, rules, row_height):
    """True when written lines (page x, baseline y) do not sit in the grid's rows.

    In a ledger every line is written at about the same height within its row,
    and one row below the last. Both fail on a page that is not that ledger:
    the baselines fall at any height within a row (low concentration of their
    positions within it), and are several rows apart. Both must fail, and there
    must be enough lines to tell.
    """
    phases = []
    for x, y in written:
        tops, heights = _row_frame(rules, x)
        k = int(np.searchsorted(tops + heights, y))
        if 0 <= k < len(tops) and heights[k] > 0:
            phases.append(2 * math.pi * (y - tops[k]) / heights[k])
    if len(phases) < ROWS_MIN_LINES or row_height <= 0:
        return False
    concentration = float(np.hypot(np.mean(np.sin(phases)), np.mean(np.cos(phases))))

    centres = []
    for y in sorted(y for _, y in written):
        if centres and y - centres[-1][-1] <= 0.3 * row_height:
            centres[-1].append(y)
        else:
            centres.append([y])
    if len(centres) < 3:
        return False
    gap = float(np.median(np.diff([np.mean(group) for group in centres])))
    return concentration < ROWS_SCATTER and gap >= ROWS_SPARSE * row_height


def _grid_notes(rules, expected, h_rules, above, below, columns, row_height, centre_x, table_left, table_right, height,
                written=()):
    """What the user should check about the grid as a whole: [{"code": ..., ...}].

    A wrong grid cannot be told from a right one by looking at any single
    line: every line still lands in some row. These are the tell-tale signs,
    reported so nothing is silent, and never acted on:

      rows_uneven       some row bands that hold writing came out much taller
                        or shorter than the template's (a header taken for a
                        row, a rule the page lacks). `rows` are the 1-based row
                        numbers. Empty rows are left out: a template with more
                        rows than the page squeezes its last rows into the
                        margin, and there is nothing in them to read wrongly.
                        `written` are the heights of the lines found in the grid.
      lines_below_grid  written lines in several columns just below the last
                        row: the page has more rows than the template, and
                        they are not read. `rows` is how many rows they span.
      rows_do_not_fit   the writing on this page does not sit in the template's rows
                        (see _rows_do_not_fit), so `count` column(s) were read as
                        free text. Reported by process_page itself.
      grid_moved        (Detect only) the fit moved the first row line whole rows
                        from where the user put it; `rows` is how many, positive
                        for down. A header as tall as a row is part of the
                        page's evenly ruled run, so this can be the header.
      lines_above_grid  written lines in several columns in a row-sized band
                        directly above the first row. A taller band is a
                        header (more than ROW_SIZED_BAND rows) stays quiet; a
                        band as tall as a row could be either, so the user is asked.
      rows_empty        rows above the last row read that nothing was read
                        in at all; `rows` are the 1-based row numbers. A row
                        left out this way has no reading to flag, so it would
                        vanish from Verify without a word. Reported by
                        process_page itself (see _empty_rows).
    """
    notes = []
    at = [rule.at(centre_x) for rule in rules]
    snapped = np.diff(at)
    wanted = np.diff(np.asarray(expected, float))
    if len(snapped) >= 3 and len(snapped) == len(wanted):
        # Rows the template squeezed onto the page's edge, or past it, are not
        # rows the page has; leave them out of the comparison.
        real = (wanted > 0.3 * float(np.median(wanted))) & (np.asarray(at[:-1]) < height)
        ratio = snapped[real] / wanted[real]
        typical = float(np.median(ratio)) if len(ratio) >= 3 else 0.0
        if typical > 0:
            numbers = np.nonzero(real)[0] + 1
            holds = {k + 1 for k in range(len(snapped))
                     if any(at[k] <= y <= at[k + 1] + 0.1 * row_height for y in written)}
            off = [int(n) for n, value in zip(numbers, ratio)
                   if abs(value / typical - 1.0) > UNEVEN_BAND and int(n) in holds]
            if off:
                notes.append({"code": NOTE_ROWS_UNEVEN, "count": len(off), "rows": off[:6]})

    def in_table(line):
        return table_left <= line.cx <= table_right

    def spread(lines):
        return {_column_at(line.cx, line.y, columns) for line in lines} - {None}

    lower = [line for line in below if in_table(line) and line.y <= rules[-1].at(line.cx) + 4 * row_height]
    if len(spread(lower)) >= 2:
        ys = sorted(line.y for line in lower)
        rows = 1 + sum(1 for a, b in zip(ys, ys[1:]) if b - a > 0.5 * row_height)
        notes.append({"code": NOTE_LINES_BELOW, "count": len(lower), "rows": rows})

    top = at[0]
    printed = [rule["a"] + rule["b"] * centre_x for rule in h_rules]
    edges = [y for y in printed if y < top - 0.3 * row_height]
    if edges and top - max(edges) <= ROW_SIZED_BAND * row_height:
        edge = max(edges)
        band = [line for line in above if in_table(line) and edge < line.y]
        if len(spread(band)) >= 2:
            notes.append({"code": NOTE_LINES_ABOVE, "count": len(band)})
    return notes


# ============================================================ strokes and outlines

def _x_height(lines, ink, row_height):
    """Height of the lowercase body above the baseline, measured from the ink."""
    offsets = np.arange(-int(0.9 * row_height), int(0.3 * row_height) + 1)
    totals = np.zeros(len(offsets))
    count = 0
    height, width = ink.shape
    for line in lines:
        xs = np.arange(int(line.x0), int(line.x1), 2)
        if len(xs) == 0:
            continue
        ys = np.interp(xs, line.baseline[:, 0], line.baseline[:, 1]).astype(int)
        for k, d in enumerate(offsets):
            yy = ys + d
            ok = (yy >= 0) & (yy < height) & (xs >= 0) & (xs < width)
            totals[k] += ink[yy[ok], xs[ok]].sum()
        count += len(xs)
    if count == 0:
        return 0.35 * row_height
    density = totals / count
    above = offsets <= 0
    peak = density[above].max()
    if peak <= 0:
        return 0.35 * row_height
    body = offsets[above & (density >= 0.4 * peak)]
    x_height = float(-body.min()) if len(body) else 0.35 * row_height
    return float(np.clip(x_height, 0.15 * row_height, 0.6 * row_height))


def _core_band(line, x_height):
    """The line's x-height band along its baseline, as a polygon."""
    xs = line.baseline[:, 0]
    ys = line.baseline[:, 1]
    top = [(x, y - x_height) for x, y in zip(xs, ys)]
    bottom = [(x, y + 0.15 * x_height) for x, y in zip(xs[::-1], ys[::-1])]
    return top + bottom


def _raster(shape, polygons_by_id):
    """Label image: pixel value = id of the polygon covering it (0 = none)."""
    canvas = Image.new("I", (shape[1], shape[0]), 0)
    draw = ImageDraw.Draw(canvas)
    for line_id, polygons in polygons_by_id:
        for polygon in polygons:
            if len(polygon) >= 3:
                draw.polygon([tuple(p) for p in polygon], fill=int(line_id))
    return np.asarray(canvas, dtype=np.int32)


def _row_key(line):
    """Which row a line is in, telling a field's line numbers from table rows."""
    return (line.field["index"] if line.field is not None else None, line.row)


def _assign_strokes(lines, clean, x_height, row_height):
    """Give every ink component to one line.

    Returns (owner, labels): owner is a per-pixel line id (1-based, 0 = none).
    A component that enters exactly one line's x-height band belongs wholly
    to that line, however far its capital or tail reaches. A component that
    enters two stacked lines' bands (a tail touching the capital below) is
    split between them pixel by pixel.
    """
    from scipy import ndimage

    labels, count = ndimage.label(clean, structure=np.ones((3, 3), bool))
    cores = _raster(clean.shape, [(i + 1, [_core_band(line, x_height)]) for i, line in enumerate(lines)])
    outlines = _raster(clean.shape, [(i + 1, line.parts) for i, line in enumerate(lines)])

    owner = np.zeros(clean.shape, dtype=np.int32)
    loose = []
    page_height, page_width = clean.shape
    for index, window in enumerate(ndimage.find_objects(labels), start=1):
        if window is None:
            continue
        # Not writing: the page's torn or darkened edge, a fold or a stain joined
        # into one component that spans half the page or more and many rows. A
        # bracket over a few rows, or a long word, is neither. Given to the one
        # line whose band it crosses, it made that line's outline, and its crop,
        # the whole page.
        span_y = window[0].stop - window[0].start
        span_x = window[1].stop - window[1].start
        if (span_y > 0.5 * page_height or span_x > 0.5 * page_width) and span_y > 6 * row_height:
            continue
        pixels = labels[window] == index
        core_ids = cores[window][pixels]
        core_counts = np.bincount(core_ids, minlength=len(lines) + 1)
        core_counts[0] = 0
        members = [k for k in np.nonzero(core_counts)[0] if core_counts[k] >= 3]

        if len(members) >= 2:
            rows = {_row_key(lines[k - 1]) for k in members}
            if len(rows) >= 2:
                owner[window][pixels] = _split_component(pixels, cores[window], members)[pixels]
                continue
            members = [max(members, key=lambda k: core_counts[k])]

        if len(members) == 1:
            owner[window][pixels] = members[0]
            continue

        outline_ids = outlines[window][pixels]
        outline_counts = np.bincount(outline_ids, minlength=len(lines) + 1)
        outline_counts[0] = 0
        if outline_counts.sum() > 0:
            owner[window][pixels] = int(np.argmax(outline_counts))
            continue

        loose.append((index, window))

    # Dots, accents and full stops sit outside every band: attach them to the
    # nearest line in the same column when they are close enough to it.
    leftover = []
    for index, window in loose:
        ys, xs = np.nonzero(labels[window] == index)
        cy = float(ys.mean() + window[0].start)
        cx = float(xs.mean() + window[1].start)
        best, best_distance = None, None
        for k, line in enumerate(lines):
            if not (line.x0 - 0.5 * x_height <= cx <= line.x1 + 0.5 * x_height):
                continue
            distance = abs(cy - (line.y_at(cx) - 0.5 * x_height))
            if best_distance is None or distance < best_distance:
                best, best_distance = k, distance
        if best is None or best_distance > 1.1 * x_height:
            best = _line_under_mark(lines, cx, cy, float(ys.max() + window[0].start), x_height, row_height)
        if best is not None:
            owner[window][labels[window] == index] = best + 1
        else:
            leftover.append((index, window))

    return owner, labels, leftover


def _split_component(pixels, cores, members):
    """Split one ink component between the stacked lines whose bands it enters.

    Each line's share grows outward from the component's pixels inside that
    line's x-height band, one pixel ring at a time along the ink, so every
    pixel goes to the line it is nearer to along the pen's path. Splitting by
    straight-line height instead cuts every touching stroke at the same level
    between the lines, wherever the strokes actually meet. On a page of
    tightly stacked handwriting this left less of one line's ink inside the
    next line's outline; on the ledger samples both splits agree.
    """
    from scipy import ndimage

    grown = np.where(pixels & np.isin(cores, members), cores, 0)
    structure = np.ones((3, 3), bool)
    while True:
        todo = pixels & (grown == 0)
        if not todo.any():
            break
        spread = ndimage.grey_dilation(grown, footprint=structure)
        new = todo & (spread > 0)
        if not new.any():
            break
        grown[new] = spread[new]
    return grown


def _line_under_mark(lines, cx, cy, bottom, x_height, spacing):
    """In a field, the written line a loose mark sits over, or None.

    A dot, an accent or the detached bar of a capital T is written above its
    own letters, often higher than the dot of an i in a ledger cell. It
    belongs to the first line below it, not to whichever line is nearest,
    which can be the line above. Table cells keep the nearest-line rule:
    there, ink too far from any line may be a cell the detector missed.
    """
    best, best_gap = None, None
    for k, line in enumerate(lines):
        if line.field is None or not _inside_any(cx, cy, [line.field["polygon"]]):
            continue
        if not (line.x0 - 0.5 * x_height <= cx <= line.x1 + 0.5 * x_height):
            continue
        gap = line.y_at(cx) - bottom
        if -0.5 * x_height <= gap <= spacing and (best_gap is None or gap < best_gap):
            best, best_gap = k, gap
    return best


def _outline(owner, line_id, window, core, x_height, shape, rules=None):
    """Polygon around a line's own strokes, cut away from everyone else's.

    `rules` marks printed rule pixels. They are kept out of the outline except
    where the line's own strokes cross them: a stub of a column rule left at
    the edge of a masked crop reads as a "1" or an "l" to TrOCR.
    """
    from scipy import ndimage
    from skimage.measure import approximate_polygon, find_contours

    core = np.asarray(core, float)
    margin = int(max(3, round(0.35 * x_height)))
    if window is not None:
        own_x0, own_x1 = window[1].start, window[1].stop - 1
        own_y0, own_y1 = window[0].start, window[0].stop - 1
    else:
        own_x0 = own_y0 = 1e9
        own_x1 = own_y1 = -1
    x0 = int(max(0, min(own_x0, core[:, 0].min()) - margin - 2))
    y0 = int(max(0, min(own_y0, core[:, 1].min()) - margin - 2))
    x1 = int(min(shape[1], max(own_x1, core[:, 0].max()) + margin + 3))
    y1 = int(min(shape[0], max(own_y1, core[:, 1].max()) + margin + 3))

    local_owner = owner[y0:y1, x0:x1]
    own = local_owner == line_id
    foreign = (local_owner != 0) & ~own

    radius = int(max(2, round(0.25 * x_height)))
    disk = _disk(radius)
    mask = ndimage.binary_dilation(own, structure=disk)

    band = Image.new("L", (x1 - x0, y1 - y0), 0)
    ImageDraw.Draw(band).polygon([(x - x0, y - y0) for x, y in core], fill=1)
    mask |= np.asarray(band, bool)

    mask &= ~ndimage.binary_dilation(foreign, structure=_disk(1))
    if rules is not None:
        mask &= ~(rules[y0:y1, x0:x1] & ~ndimage.binary_dilation(own, structure=_disk(1)))

    # One outline per line: keep the pieces that hold the line's strokes and
    # bridge any piece a foreign stroke cut off.
    labels, count = ndimage.label(mask)
    if count > 1:
        # Every piece holding the line's own ink stays - the end of a tail
        # below an erased rule, the dot of an i. Only slivers of empty band
        # that a foreign stroke cut off may go.
        inked = ndimage.sum(own, labels, index=range(1, count + 1))
        sizes = ndimage.sum(np.ones_like(own), labels, index=range(1, count + 1))
        keep = [k + 1 for k in range(count) if inked[k] > 0 or sizes[k] >= 0.03 * max(sizes)]
        centres = {k: ndimage.center_of_mass(labels == k) for k in keep}
        pieces = sorted(keep, key=lambda k: centres[k][1])
        joined = np.isin(labels, pieces)
        for a, b in zip(pieces[:-1], pieces[1:]):
            (ay, ax), (by, bx) = centres[a], centres[b]
            steps = int(max(abs(bx - ax), abs(by - ay))) + 1
            for t in np.linspace(0.0, 1.0, steps + 1):
                yy = int(round(ay + (by - ay) * t))
                xx = int(round(ax + (bx - ax) * t))
                joined[max(0, yy - 1):yy + 2, max(0, xx - 1):xx + 2] = True
        mask = joined
    mask = ndimage.binary_fill_holes(mask)

    padded = np.pad(mask, 1)
    contours = find_contours(padded.astype(float), 0.5)
    if not contours:
        return None
    contour = max(contours, key=len)
    contour = approximate_polygon(contour, tolerance=1.2)
    return [[int(round(c + x0 - 1)), int(round(r + y0 - 1))] for r, c in contour[:-1]]


def _disk(radius):
    yy, xx = np.mgrid[-radius:radius + 1, -radius:radius + 1]
    return (xx * xx + yy * yy) <= radius * radius


def _ink_line(ys, xs):
    """A line built from leftover ink (pixel coordinates) in a cell the detector missed."""
    # Baseline: the typical lowest ink per column, which ignores the odd tail.
    bottoms = {}
    for x, y in zip(xs, ys):
        if y > bottoms.get(x, -1):
            bottoms[x] = y
    base_y = float(np.percentile(list(bottoms.values()), 60))
    x0, x1 = float(xs.min()), float(xs.max())
    if x1 - x0 < 4:
        x0 -= 2
        x1 += 2
    baseline = [[x0, base_y], [x1, base_y]]
    part = np.array(_rect_polygon(x0, float(ys.min()), x1 - x0, float(ys.max() - ys.min())))
    return Line(baseline, [part], SOURCE_INK)


# ============================================================ page processing

def process_page(page_path, geometry, out_dir, detector=kraken_lines, debug=None, row_reach=ROW_REACH,
                 cache_path=None):
    """Outline, flag and crop every line on one aligned page.

    `geometry` is the template aligned to this page, in page fractions:
        {"columns": [{"name": ..., "box": [x, y, w, h]}, ...],
         "ruled_ys": [y, ...],                      # every printed row line
         "fields": [{"name": ..., "box": [x, y, w, h]}, ...]}  # legacy rectangles

    Writes crops/, overlay.png and lines.json into `out_dir` and returns the
    same data as lines.json. Pass a dict as `debug` to receive the stroke
    ownership map (tests use it to check that no outline cuts its own
    strokes or holds anyone else's).

    `cache_path` keeps what the detector found beside the page, so scanning
    the same page again with moved markers does not detect it again.
    """
    started = time.time()
    timings = {}
    os.makedirs(os.path.join(out_dir, "crops"), exist_ok=True)

    image = Image.open(page_path).convert("RGB")
    width, height = image.size
    columns, ruled, fields = _page_geometry(geometry, width, height)
    # Row lines drawn bent or turned on their own in Align (a curled page).
    paths = _page_paths(geometry, width, height) if columns else None
    # The grid as drawn in Align, before any of it is snapped to the printed
    # rules: the cells every crop is kept inside (CLIP_TO_DRAWN_GRID).
    drawn_rows = [PathRule(xs, ys, True) for xs, ys in paths] if paths else list(ruled)
    drawn_columns = {c["index"]: (c["left"], c["top"], c["right"], c["bottom"]) for c in columns}

    lines = []
    ignored = []
    # Handwriting the detector found just outside the grid, top and bottom.
    above, below = [], []
    notes = []
    grid = None
    detector_used = None
    has_table = bool(columns) and len(ruled) >= 2
    # Printed columns the user removed in Align (see _removed_columns), and the
    # writing the detector found in them.
    removed, in_removed = [], []
    # Every rectangle field is split into the written lines inside it, the same
    # on both paths: a box drawn over a list of eight diseases is eight crops,
    # and a box over one name is that one name, outlined tightly. A field the
    # detector finds nothing in stays one four-point polygon (see below).
    split_fields = bool(fields)
    detected_fields = set()

    if has_table or split_fields:
        from scipy import ndimage

        gray = np.asarray(image.convert("L"), dtype=np.uint8)
        ink = _ink_mask(gray)
        timings["ink"] = time.time() - started

        # Detection. It does not depend on the rules, and the size of the
        # writing it finds tells how thick a printed rule can be here.
        raw, reused = detected_lines(image, page_path, detector, cache_path)
        timings["detector"] = time.time() - started
        timings["detector_reused"] = reused
        detector_used = detected_lines.used_device
        heights = [float(np.ptp(np.asarray(entry["boundary"], float)[:, 1])) for entry in raw]
        max_thickness = float(np.median(heights)) / 7 if heights else None
        # Where the detector found writing: a stretch of a written word can pass
        # for a piece of printed rule, and must not be erased (see _find_rules).
        writing_canvas = Image.new("1", (width, height), 0)
        writing_draw = ImageDraw.Draw(writing_canvas)
        for entry in raw:
            writing_draw.polygon([tuple(point) for point in entry["boundary"]], fill=1)
        writing = np.asarray(writing_canvas, dtype=bool)
        near = 0.25 * float(np.median(heights)) if heights else 0.0

        h_evidence, v_evidence = _rule_pixels(gray)
        if has_table:
            row_height = float(np.median(np.diff(ruled)))
            table_left = min(c["left"] for c in columns)
            table_right = max(c["right"] for c in columns)
            table_top = min(ruled[0], min(c["top"] for c in columns))
            table_bottom = max(ruled[-1], max(c["bottom"] for c in columns))
            centre_x = (table_left + table_right) / 2
            centre_y = (table_top + table_bottom) / 2

            v_rules, v_pixels = _find_rules(v_evidence, "v", 0.2 * (table_bottom - table_top), max_thickness, writing, near)
            # A printed row line runs across the whole printed table, not only
            # the columns the user kept. Measured against one kept 108-px Remarks
            # column, "long enough to be print" fell to 22 px, and the joins of
            # every cursive "Legitimate" were erased as print.
            dividers = _printed_dividers(v_rules, table_top, table_bottom, width)
            printed = [d.at(centre_y) for d in dividers]
            table_width = max(table_right - table_left, max(printed) - min(printed) if printed else 0.0)
            h_rules, h_pixels = _find_rules(h_evidence, "h", 0.2 * table_width, max_thickness, writing, near)
            # The first row line may move up to `row_reach` rows from where the
            # markers put it, and the row spacing may stretch by ROW_STRETCH
            # about that line. Never a whole row: see ROW_REACH.
            if paths:
                # Bent row lines were put on the page's rules already (Snap to table
                # bends them onto them) or by hand: they are read as drawn. A printed
                # rule near one at the table's middle marks it printed.
                rules = [PathRule(xs, ys, any(abs(r["a"] + r["b"] * centre_x - float(np.interp(centre_x, xs, ys)))
                                             <= 0.25 * row_height for r in h_rules))
                         for xs, ys in paths]
            else:
                rules = _snap(ruled, h_rules, centre_x, 0.45 * row_height, 0.0,
                              reach=row_reach * row_height, stretch=ROW_STRETCH, pivot="first")
            _snap_columns(columns, v_rules, centre_y, row_height)
            _use_drawn_edges(columns)
            # From here on the page's own rules define the table, not the template
            # boxes, which are only as exact as the alignment step left them.
            table_left = min(c["left_rule"].at(centre_y) for c in columns)
            table_right = max(c["right_rule"].at(centre_y) for c in columns)
            table_top = min(rules[0].at(table_left), rules[0].at(table_right))
            table_bottom = max(rules[-1].at(table_left), rules[-1].at(table_right))

            # A ledger column over writing that does not sit in its rows: read the
            # columns as free text instead - the written lines inside each, top to
            # bottom, exactly as a rectangle field is - and tell the user. Forcing every
            # line into one of the template's rows splits words apart and flags most
            # of the page.
            written = [(float(np.mean([p[0] for p in entry["baseline"]])),
                        float(np.median([p[1] for p in entry["baseline"]]))) for entry in raw]
            written = [(x, y) for x, y in written
                       if table_left <= x <= table_right and rules[0].at(x) <= y <= rules[-1].at(x)]
            if _rows_do_not_fit(written, rules, row_height):
                for column in columns:
                    fields.append({
                        "index": len(fields),
                        "name": column["name"],
                        "polygon": _rect_polygon(column["left"], column["top"],
                                                 column["right"] - column["left"], column["bottom"] - column["top"]),
                        "turned": False,
                        "person_group": None,
                        "person_field_order": None,
                    })
                notes.append({"code": NOTE_ROWS_DO_NOT_FIT, "count": len(columns)})
                columns, ruled, has_table, split_fields = [], [], False, True

        if has_table:
            removed = _removed_columns(columns, dividers, centre_y, row_height)
            for column in columns:
                # Row lines drawn bent are measured where they cross this column.
                column["rows"] = _rows_in_column(
                    column, _rows_at(ruled, paths, (column["left"] + column["right"]) / 2))

        if not has_table:
            # No table: any long printed line (a ruled notebook page, a form's
            # underlines) is still erased before strokes are read.
            h_rules, h_pixels = _find_rules(h_evidence, "h", 0.2 * width, max_thickness, writing, near)
            v_rules, v_pixels = _find_rules(v_evidence, "v", 0.2 * height, max_thickness, writing, near)
            rules = []
            row_height = 0.0

        h_band, v_band = _rule_band(h_pixels, v_pixels)
        clean = _remove_rules(ink, h_band, v_band)
        # Printed rule pixels proper, faint ones included, less the stroke ink
        # that crosses them.
        rule_pixels = ndimage.binary_dilation(h_pixels | v_pixels, structure=np.ones((3, 3), bool)) & ~clean
        near_rule = ndimage.binary_dilation(h_band | v_band, structure=np.ones((5, 5), bool))
        clean = _without_removed(clean, removed, table_top - row_height, table_bottom + row_height,
                                 [f["polygon"] for f in fields]) if removed else clean
        timings["rules"] = time.time() - started

        field_polygons = [f["polygon"] for f in fields]
        pieces = []
        field_pieces = {}
        for entry in raw:
            line = Line(entry["baseline"], [np.asarray(entry["boundary"], float)], SOURCE_DETECTED)
            inside = _field_at(line.cx, line.y, field_polygons)
            if inside is not None:
                if split_fields:
                    field_pieces.setdefault(inside, []).append(line)
                continue
            if not has_table:
                ignored.append(line)
                continue
            # Writing sits on or above its own row's bottom rule, so a baseline
            # above the table's top rule is the printed header row, and one far
            # below the last rule is outside the table.
            top = rules[0].at(line.cx) - 0.1 * row_height
            bottom = rules[-1].at(line.cx) + 0.5 * row_height
            if not (top <= line.y <= bottom):
                ignored.append(line)
                (above if line.y < top else below).append(line)
                continue
            for piece in _split_at_columns(line, columns, clean, row_height, removed):
                piece.column = _column_for(piece, columns)
                if piece.column is None:
                    ignored.append(piece)
                    if any(left.at(piece.y) <= piece.cx <= right.at(piece.y) for left, right in removed):
                        in_removed.append(piece)
                else:
                    pieces.append(piece)

        if has_table:
            notes = _grid_notes(rules, ruled, h_rules, above, below, columns, row_height,
                                centre_x, table_left, table_right, height, [piece.y for piece in pieces])

        offset = _writing_offset(pieces, rules) if has_table else 0.0
        by_column = {}
        for piece in pieces:
            by_column.setdefault(piece.column, []).append(piece)

        for column_index, members in by_column.items():
            members = _merge_rows(members, row_height)
            _assign_rows(members, rules, offset)
            # A column the user shortened in Align is read only in the rows it reaches.
            reached = columns[column_index]["rows"]
            if reached is not None:
                ignored.extend(line for line in members if line.row not in reached)
                members = [line for line in members if line.row in reached]
            cells = {}
            for line in members:
                cells.setdefault(line.row, []).append(line)
            for row, occupants in cells.items():
                occupants = _merge_side_by_side(occupants, row_height)
                for line in occupants:
                    line.column = column_index
                    line.row = row
                lines.extend(occupants)
        table_count = len(lines)

        # Rectangle fields: the written lines inside each one, top to bottom.
        if field_pieces:
            field_lines, spacing = _field_text_lines(field_pieces, fields)
            for line in field_lines:
                detected_fields.add(line.field["index"])
            lines.extend(field_lines)
            if not has_table:
                row_height = spacing

        x_height = _x_height(lines, clean, row_height)
        owner, labels, leftover = _assign_strokes(lines, clean, x_height, row_height)
        timings["strokes"] = time.time() - started

        # Cells the detector missed entirely (table only).
        occupied = {(line.column, line.row) for line in lines[:table_count]}
        # A row where the detector found no writing at all is an empty row; a
        # lone mark there is a stain or a stray stroke, not an entry.
        written_rows = {line.row for line in lines[:table_count] if line.source == SOURCE_DETECTED}
        # Writing in a column the user removed still shows the row holds an entry:
        # with only a narrow Age column kept, a "36" the detector missed would
        # otherwise be taken for a stain.
        for piece in in_removed:
            row, _ = _nearest_row(piece.y, piece.cx, rules, offset)
            if row is not None:
                written_rows.add(row)
        buckets = {}

        def bucket(ys, xs):
            cy, cx = float(ys.mean()), float(xs.mean())
            if not has_table or not (table_top <= cy <= table_bottom):
                return
            column = _column_at(cx, cy, columns)
            if column is None:
                return
            tops, heights = _row_frame(rules, cx)
            row = int(np.searchsorted(tops + heights, cy))
            reached = columns[column]["rows"]
            if reached is not None and row not in reached:
                return
            if 0 <= row < len(heights) and (column, row) not in occupied:
                buckets.setdefault((column, row), []).append((ys, xs))

        for index, window in leftover:
            mask = labels[window] == index
            # Thick corners and smudged stretches of a printed rule survive rule
            # removal as small blobs hugging the rule. They are print, not a line.
            if np.count_nonzero(near_rule[window] & mask) >= 0.5 * np.count_nonzero(mask):
                continue
            ys, xs = np.nonzero(mask)
            bucket(ys + window[0].start, xs + window[1].start)

        # A letter in an empty cell that touches the line above or below it
        # (a stroke meeting the printed rule from both sides) arrives joined to
        # that line. Ink reaching more than half a row past the line's own
        # rule is a whole letter, not a tail: hand it back to its own cell.
        owned = ndimage.find_objects(owner, max_label=len(lines))
        for i, line in enumerate(lines[:table_count]):
            window = owned[i]
            if window is None or FLAG_NO_ROW in line.flags:
                continue
            ys, xs = np.nonzero(owner[window] == i + 1)
            ys = ys + window[0].start
            xs = xs + window[1].start
            r = line.row
            top_rule = rules[r].at(xs)
            bottom_rule = rules[r + 1].at(xs)
            for beyond, neighbour in ((ys > bottom_rule + 3, r + 1), (ys < top_rule - 3, r - 1)):
                if (not beyond.any() or not 0 <= neighbour < len(rules) - 1
                        or (line.column, neighbour) in occupied or neighbour not in written_rows):
                    continue
                piece = np.zeros(owner.shape, bool)
                piece[ys[beyond], xs[beyond]] = True
                piece_labels, _ = ndimage.label(piece, structure=np.ones((3, 3), bool))
                for k, sl in enumerate(ndimage.find_objects(piece_labels), start=1):
                    if sl is None or sl[0].stop - sl[0].start < 0.5 * row_height:
                        continue
                    py, px = np.nonzero(piece_labels[sl] == k)
                    py = py + sl[0].start
                    px = px + sl[1].start
                    owner[py, px] = 0
                    bucket(py, px)

        added = []
        for (column, row), members in buckets.items():
            ys = np.concatenate([m[0] for m in members])
            xs = np.concatenate([m[1] for m in members])
            tallest = float(ys.max() - ys.min() + 1)
            # A "1" or an "l" is tall and thin: few pixels, but plainly writing.
            if (len(ys) < 40 and tallest < 1.5 * x_height) or tallest < 0.6 * x_height or row not in written_rows:
                continue
            line = _ink_line(ys, xs)
            line.column, line.row = column, row
            added.append(line)
            owner[ys, xs] = len(lines) + len(added)
        lines.extend(added)

        owned = ndimage.find_objects(owner, max_label=len(lines))
        kept = []
        for i, line in enumerate(lines):
            window = owned[i]
            area = 0 if window is None else int(np.count_nonzero(owner[window] == i + 1))
            if line.source in (SOURCE_DETECTED, SOURCE_FIELD) and area < 15:
                # The detector saw a line where there is no ink: a stain, a
                # fold, or a printed rule it mistook for writing.
                continue
            if window is not None:
                # Detector baselines often run past the last letter; the
                # outline should end where the writing does.
                margin = 0.5 * x_height
                trimmed = _clip_baseline(line.baseline, window[1].start - margin, window[1].stop - 1 + margin)
                if trimmed is not None:
                    line.baseline = trimmed
            core = _core_band(line, x_height)
            line.polygon = _outline(owner, i + 1, window, core, x_height, owner.shape, rules=rule_pixels)
            if line.polygon is None or len(line.polygon) < 3:
                line.polygon = _rect_polygon(line.x0, line.y - x_height, line.width, 1.3 * x_height)
            line.owner_id = i + 1
            kept.append(line)
        lines = kept
        if debug is not None:
            debug["owner"] = owner

        # A line stacked above or below a well-placed line in the same cell
        # (a two-line entry) is far from where writing usually sits, but it is
        # still nearer this row than any other. It shares the cell; it is not
        # lost between rows.
        table_lines = [line for line in lines if line.field is None]
        settled = {(line.column, line.row) for line in table_lines if FLAG_NO_ROW not in line.flags}
        for line in table_lines:
            if (FLAG_NO_ROW in line.flags and getattr(line, "row_distance", 1.0) <= 0.5
                    and (line.column, line.row) in settled):
                line.flags.remove(FLAG_NO_ROW)

        occupancy = {}
        for line in table_lines:
            if FLAG_NO_ROW not in line.flags:
                occupancy.setdefault((line.column, line.row), []).append(line)
        for occupants in occupancy.values():
            if len(occupants) > 1:
                for line in occupants:
                    line.flags.append(FLAG_SHARED_CELL)
        if has_table:
            empty = _empty_rows(table_lines)
            if empty:
                notes.append({"code": NOTE_ROWS_EMPTY, "count": len(empty), "rows": empty[:6]})
        timings["outlines"] = time.time() - started

    if has_table:
        grid = {
            "rules": [rule.to_json() for rule in rules],
            "columns": [
                {
                    "index": c["index"],
                    "name": c["name"],
                    "left": c["left_rule"].to_json(),
                    "right": c["right_rule"].to_json(),
                    # Only a column the user shortened: the rows (0-based) it reaches.
                    **({"rows": sorted(c["rows"])} if c.get("rows") is not None else {}),
                }
                for c in columns
            ],
            "offset": round(offset, 4),
            "x_height": round(x_height, 2),
            "row_height": round(row_height, 2),
            "table": [round(table_left, 1), round(table_top, 1), round(table_right, 1), round(table_bottom, 1)],
        }

    for field in fields:
        if field["index"] in detected_fields:
            continue
        # A rectangle is one four-point polygon when it was not split into
        # lines (older templates, Scan without Detect, or no writing found).
        line = Line([[0, 0], [1, 0]], [], SOURCE_TEMPLATE)
        line.polygon = [[round(x, 1), round(y, 1)] for x, y in field["polygon"]]
        line.field = field
        lines.append(line)

    # Read inside the gridlines: each table crop keeps to its drawn cell.
    if CLIP_TO_DRAWN_GRID and has_table:
        _keep_to_drawn_cells(lines, drawn_columns, drawn_rows,
                             {c["index"]: (c.get("drawn_left"), c.get("drawn_right")) for c in columns})

    # Order: fields first (each one's lines top to bottom), then the table row
    # by row, then anything flagged without a row.
    def order(line):
        if line.field is not None:
            return (0, line.field["index"], line.row if line.source == SOURCE_FIELD else 0, 0)
        if FLAG_NO_ROW in line.flags:
            return (2, 0, line.y, line.x0)
        return (1, line.row, line.column, line.x0)

    lines.sort(key=order)

    records = []
    columns_by_index = {c["index"]: c for c in columns}
    for number, line in enumerate(lines, start=1):
        crop_name = _crop_name(number, line, columns_by_index)
        crop = crop_turned_box if line.source == SOURCE_TEMPLATE and line.field.get("turned") else crop_line
        _, bbox = crop(image, line.polygon, os.path.join(out_dir, "crops", crop_name))
        record = {
            "id": number,
            "source": line.source,
            "column_index": None,
            "column": None,
            "row": None,
            "polygon": [[round(float(x), 1), round(float(y), 1)] for x, y in line.polygon],
            "baseline": None,
            "bbox": bbox,
            "crop": f"crops/{crop_name}",
            "flags": sorted(set(line.flags)),
        }
        if line.source == SOURCE_TEMPLATE:
            record["column"] = line.field["name"]
            record["field_index"] = line.field["index"]
            record["person_group"] = line.field["person_group"]
            record["person_field_order"] = line.field["person_field_order"]
        elif line.source == SOURCE_FIELD:
            # A written line inside a field: row is its line number in the field.
            record["column"] = line.field["name"]
            record["field_index"] = line.field["index"]
            record["person_group"] = line.field["person_group"]
            record["person_field_order"] = line.field["person_field_order"]
            record["row"] = line.row + 1
            record["baseline"] = [[round(float(x), 1), round(float(y), 1)] for x, y in line.baseline]
            if debug is not None:
                debug.setdefault("owner_ids", {})[number] = line.owner_id
        else:
            record["column_index"] = line.column
            record["column"] = columns_by_index[line.column]["name"]
            record["row"] = None if FLAG_NO_ROW in line.flags else line.row + 1
            record["row_distance"] = round(float(getattr(line, "row_distance", 0.0)), 3)
            record["baseline"] = [[round(float(x), 1), round(float(y), 1)] for x, y in line.baseline]
            if debug is not None:
                debug.setdefault("owner_ids", {})[number] = line.owner_id
        records.append(record)

    result = {
        "version": 1,
        "size": [width, height],
        "lines": records,
        "grid": grid,
        "ignored": len(ignored),
        # What the user should check about the grid: see _grid_notes.
        "notes": notes,
        "timings": {k: round(v, 2) for k, v in timings.items()},
        # "cuda", "cpu", or "cpu (GPU failed)"; None when no detector ran.
        "detector_device": detector_used,
    }
    result["timings"]["total"] = round(time.time() - started, 2)

    draw_overlay(image, result, ignored, os.path.join(out_dir, "overlay.png"))
    with open(os.path.join(out_dir, "lines.json"), "w", encoding="utf-8") as handle:
        json.dump(result, handle)
    return result


def _empty_rows(table_lines):
    """1-based rows above the last row read that hold no reading at all.

    Rows after the last one read are a page's unused rows, and stay quiet.
    """
    read = {line.row for line in table_lines if FLAG_NO_ROW not in line.flags and line.row is not None}
    if not read:
        return []
    return [row + 1 for row in range(max(read)) if row not in read]


def _merge_rows(members, row_height):
    """Pre-merge pieces of one written line before rows are assigned."""
    members = sorted(members, key=lambda line: line.y)
    groups = []
    for line in members:
        if groups and abs(groups[-1][-1].y - line.y) <= 0.3 * row_height:
            groups[-1].append(line)
        else:
            groups.append([line])
    merged = []
    for group in groups:
        merged.extend(_merge_side_by_side(group, row_height))
    return merged


def _column_at(x, y, columns):
    for index, column in enumerate(columns):
        if column["left_rule"].at(y) <= x <= column["right_rule"].at(y):
            return index
    return None


def _inside_any(x, y, polygons):
    return _field_at(x, y, polygons) is not None


def _field_at(x, y, polygons):
    """Index of the first field whose box holds (x, y), or None."""
    for index, polygon in enumerate(polygons):
        xs = [p[0] for p in polygon]
        ys = [p[1] for p in polygon]
        if min(xs) <= x <= max(xs) and min(ys) <= y <= max(ys):
            return index
    return None


def _field_text_lines(field_pieces, fields):
    """Group the detector's pieces inside each field into written lines.

    Kraken returns words, and sometimes parts of words, as separate lines. In
    a field there is no ruling to go by, so pieces whose baselines sit at the
    same height are one written line; lines are then numbered top to bottom.
    Returns the lines and the typical spacing between them.
    """
    heights = [
        float(np.ptp(part[:, 1]))
        for members in field_pieces.values() for piece in members for part in piece.parts
    ]
    line_height = float(np.median(heights)) if heights else 30.0

    result = []
    spacings = []
    for index, members in sorted(field_pieces.items()):
        field = fields[index]
        xs = [p[0] for p in field["polygon"]]
        lo, hi = min(xs), max(xs)
        clipped = []
        for piece in members:
            baseline = _clip_baseline(piece.baseline, lo, hi)
            if baseline is None:
                continue
            parts = [p for p in (_clip_polygon(part, lo, hi) for part in piece.parts) if p is not None]
            if parts:
                clipped.append(Line(baseline, parts, SOURCE_FIELD))

        groups = []
        for piece in sorted(clipped, key=lambda p: p.y):
            if groups and abs(piece.y - float(np.median([p.y for p in groups[-1]]))) <= 0.6 * line_height:
                groups[-1].append(piece)
            else:
                groups.append([piece])

        centres = []
        for row, group in enumerate(groups):
            group.sort(key=lambda p: p.x0)
            line = group[0]
            for other in group[1:]:
                line = _merge(line, other)
            line.source = SOURCE_FIELD
            line.field = field
            line.row = row
            result.append(line)
            centres.append(line.y)
        spacings.extend(np.diff(centres))

    spacing = float(np.median(spacings)) if spacings else 2.0 * line_height
    return result, max(spacing, line_height)


def _crop_name(number, line, columns_by_index):
    if line.source == SOURCE_TEMPLATE:
        return f"{number:03d}-field{line.field['index'] + 1:02d}.png"
    if line.source == SOURCE_FIELD:
        return f"{number:03d}-field{line.field['index'] + 1:02d}-l{line.row + 1:02d}.png"
    row = "x" if FLAG_NO_ROW in line.flags else f"{line.row + 1:02d}"
    return f"{number:03d}-c{line.column + 1:02d}-r{row}.png"


# ============================================================ debug overlay

def draw_overlay(image, result, ignored, out_path):
    """overlay.png: the page with every outline, baseline, rule and flag drawn."""
    canvas = image.convert("RGB").copy()
    draw = ImageDraw.Draw(canvas, "RGBA")
    width, height = canvas.size

    grid = result.get("grid")
    if grid:
        left, top, right, bottom = grid["table"]
        for rule in grid["rules"]:
            colour = (40, 110, 220, 150) if rule["matched"] else (220, 40, 200, 170)
            drawn = _rule_from_json(rule)
            xs = np.linspace(left, right, 32 if rule.get("path") else 2)
            draw.line([(float(x), float(drawn.at(x))) for x in xs], fill=colour, width=1)
        for column in grid["columns"]:
            for edge in (column["left"], column["right"]):
                colour = (40, 110, 220, 110) if edge["matched"] else (220, 40, 200, 150)
                draw.line([(edge["a"] + edge["b"] * top, top), (edge["a"] + edge["b"] * bottom, bottom)],
                          fill=colour, width=1)

    for line in ignored:
        for part in line.parts:
            draw.polygon([tuple(p) for p in part], outline=(150, 150, 150, 140))

    for record in result["lines"]:
        polygon = [tuple(p) for p in record["polygon"]]
        if record["flags"]:
            fill, outline = (230, 30, 30, 45), (220, 20, 20, 255)
        elif record["source"] == SOURCE_TEMPLATE:
            fill, outline = (250, 160, 20, 35), (230, 130, 0, 255)
        elif record["source"] == SOURCE_INK:
            fill, outline = (20, 170, 200, 40), (0, 140, 180, 255)
        else:
            fill, outline = (30, 180, 60, 40), (10, 140, 40, 255)
        draw.polygon(polygon, fill=fill, outline=outline)
        if record["baseline"]:
            draw.line([tuple(p) for p in record["baseline"]], fill=(0, 90, 0, 200), width=1)
        x, y = min(p[0] for p in polygon), min(p[1] for p in polygon)
        label = (
            f"{record['row'] or '?'}" + (" !" if record["flags"] else "")
            if record["source"] != SOURCE_TEMPLATE else record["column"][:12]
        )
        draw.text((x + 1, max(0, y - 10)), label, fill=(200, 0, 0, 255) if record["flags"] else (0, 70, 0, 255))

    canvas.save(out_path, "PNG")


def audit_outlines(result, debug):
    """Check every detected outline against the stroke ownership map.

    For each line: how many of its own ink pixels fall outside its outline (a
    clipped capital or tail) and how many pixels of other lines' ink fall
    inside it (a neighbour's strokes in the crop). Both should be zero.
    """
    owner = debug["owner"]
    height, width = owner.shape
    report = []
    for record in result["lines"]:
        owner_id = debug.get("owner_ids", {}).get(record["id"])
        if owner_id is None:
            continue
        mask = Image.new("L", (width, height), 0)
        ImageDraw.Draw(mask).polygon([tuple(p) for p in record["polygon"]], fill=1, outline=1)
        inside = np.asarray(mask, bool)
        own = owner == owner_id
        report.append({
            "id": record["id"],
            "column": record["column"],
            "row": record["row"],
            "own_outside": int(np.count_nonzero(own & ~inside)),
            "foreign_inside": int(np.count_nonzero(inside & (owner != 0) & ~own)),
        })
    return report


# ============================================================ manual corrections

def place_outline(polygon, lines_json):
    """Row and column for a hand-drawn outline, from the page's saved grid."""
    grid = (lines_json or {}).get("grid")
    if not grid:
        return None, None, []
    rules = [_rule_from_json(r) for r in grid["rules"]]
    columns = [
        {"left_rule": _rule_from_json(c["left"]),
         "right_rule": _rule_from_json(c["right"])}
        for c in grid["columns"]
    ]
    xs = [p[0] for p in polygon]
    ys = [p[1] for p in polygon]
    # A line outline runs from ascenders to descenders; its baseline sits a
    # little below the middle.
    base_y = min(ys) + 0.7 * (max(ys) - min(ys))
    cx = (min(xs) + max(xs)) / 2
    column = _column_at(cx, base_y, columns)
    row, _ = _nearest_row(base_y, cx, rules, grid["offset"], middle=(min(ys) + max(ys)) / 2)
    flags = [] if row is not None else [FLAG_NO_ROW]
    return column, (None if row is None else row + 1), flags


# ============================================================ template grid

def _rules_tilt(h_rules):
    """How far a page's printed row rules are turned, in degrees clockwise (0 without any).

    The median of the rules' slopes, each weighted by its length: a long rule
    is measured best, and a short or bent one does not throw it off.
    """
    if not h_rules:
        return 0.0
    slopes = np.array([float(r["b"]) for r in h_rules])
    weights = np.array([float(r["hi"] - r["lo"] + 1) for r in h_rules])
    order = np.argsort(slopes)
    cumulative = np.cumsum(weights[order])
    slope = slopes[order][int(np.searchsorted(cumulative, cumulative[-1] / 2))]
    return float(math.degrees(math.atan(slope)))


# A row rule covering at least this share of what the table's rules usually
# cover is never taken for a stray line (_drop_stray_rules).
STRAY_MAX_COVER = 0.6

# The ruled body of a table (detect_grid): neighbouring row rules this share of
# the typical row apart, at least and at most.
ROW_RUN_LOW, ROW_RUN_HIGH = 0.65, 1.4

# A gap in a table's row rules this many rows tall at most is taken for rules
# the page lost (faint, creased, worn away), not for the end of the table.
MAX_BRIDGED_ROWS = 4


def _bridge_missing_rules(rules, ys):
    """Row rules the detector missed inside a table, put back where they belong.

    On a worn or creased page a few row rules come out too faint to find, and
    the gap they leave - two, three or four rows tall - would cut the evenly
    ruled run the table body is found by in two. Such a gap is split into
    rows of equal height when ordinary row gaps lie on both sides of it in the
    same unbroken stretch: past the table's first or last rule a gap of that
    size is the header, a margin or the paper below, never lost rows.

    `rules` and `ys` go together (sorted by y, in pixels); a line put back
    borrows the rule above it for its extent. Returns both, lines included.
    """
    if len(ys) < 4:
        return rules, ys
    gaps = np.diff(ys)
    typical = float(np.median(gaps))
    if typical <= 0:
        return rules, ys
    # 1: a row, k >= 2: k rows with their rules missing, 0: anything else.
    # A gap is measured against the rows around it: rows lower on a page
    # photographed at a slant are a little shorter than those at its top.
    normal = [0.75 * typical <= gap <= 1.25 * typical for gap in gaps]
    kinds = []
    for i, gap in enumerate(gaps):
        if normal[i]:
            kinds.append(1)
            continue
        near = [gaps[j] for j in range(max(0, i - 3), min(len(gaps), i + 4)) if normal[j]]
        row = float(np.median(near)) if near else typical
        k = int(round(gap / row))
        kinds.append(k if 2 <= k <= MAX_BRIDGED_ROWS and abs(gap / k - row) <= 0.12 * row else 0)
    # Only gaps inside a stretch, between ordinary rows, are bridged.
    start = 0
    while start < len(kinds):
        if kinds[start] == 0:
            start += 1
            continue
        end = start
        while end + 1 < len(kinds) and kinds[end + 1] != 0:
            end += 1
        lo, hi = start, end
        while lo <= hi and kinds[lo] >= 2:
            kinds[lo] = 0
            lo += 1
        while hi >= lo and kinds[hi] >= 2:
            kinds[hi] = 0
            hi -= 1
        start = end + 1
    if not any(k >= 2 for k in kinds):
        return rules, ys
    out_rules, out_ys = [rules[0]], [ys[0]]
    for k, (rule, y) in enumerate(zip(rules[1:], ys[1:])):
        if kinds[k] >= 2:
            step = (y - ys[k]) / kinds[k]
            for part in range(1, kinds[k]):
                out_rules.append(rules[k])
                out_ys.append(ys[k] + part * step)
        out_rules.append(rule)
        out_ys.append(y)
    return out_rules, out_ys


# A line of writing taken for a rule is at least this many times as thick as
# the page's hairline rules, and this many pixels thick.
WRITING_THICKNESS = 2.0
WRITING_MIN_THICKNESS = 3.5

# Print is found along nearly all of a rule's length; a line of writing has
# the gaps between its words.
PRINT_COVERAGE = 0.9


def _without_writing(rules):
    """Row rules without the lines of writing a small page passes off as rules.

    On a page drawn small (a whole register page some 1,200 px tall) a line
    of joined-up handwriting is only a few pixels tall, thin enough for the
    thin-line test, and its words string together into a "rule" running a
    third of a row above the real one. Those cut the evenly ruled run the
    table is found by into pieces: on one such sample only the last 8 of 20
    rows were found, and on its facing page none at all.

    Such a line is told from print by two things together: it is at least
    twice as thick as the page's hairline rules (on that sample 4 to 5 px
    against 2), and it is broken between the words, where print - a thick
    frame or header rule included - runs unbroken.
    """
    if len(rules) < 4:
        return rules
    hairline = float(np.percentile([rule["thickness"] for rule in rules], 25))
    limit = max(WRITING_MIN_THICKNESS, WRITING_THICKNESS * hairline)
    return [rule for rule in rules
            if rule["thickness"] < limit or rule["covered"] >= PRINT_COVERAGE * (rule["hi"] - rule["lo"] + 1)]


def _drop_stray_rules(rules, ys, partial_only=False):
    """Row rules without the lines that lie off the table's rhythm.

    A fold, a tear or a rule seen only at one end of the page (and so
    measured askew) comes back as a line somewhere inside a row. Left in, it
    ends the evenly ruled run there. A line is dropped when the two lines
    around it are a whole number of rows apart, each of them begins or ends
    an ordinary row on its other side, and the line itself fits neither side:
    it is no whole number of rows from the line above it, nor from the one
    below. (A printed rule with one tall row beside it stays.)

    `rules` and `ys` go together (sorted by y, in pixels). Returns both.

    With `partial_only` (the look for bending rules), only a partial line can
    be stray (STRAY_MAX_COVER of what the table's rules cover): a printed rule
    running the whole table is a row's, however unevenly an old page's rows
    were ruled around it.
    """
    rules, ys = list(rules), list(ys)
    full = float(np.median([float(rule["covered"]) for rule in rules])) if partial_only and rules else 0.0

    def whole_rows(gap, row, tolerance):
        k = int(round(gap / row))
        return 1 <= k <= MAX_BRIDGED_ROWS and abs(gap / k - row) <= tolerance * row

    while len(ys) >= 5:
        gaps = np.diff(ys)
        typical = float(np.median(gaps))
        if typical <= 0:
            break
        normal = [0.75 * typical <= gap <= 1.25 * typical for gap in gaps]
        stray = None
        for i in range(2, len(ys) - 2):
            if not (normal[i - 2] and normal[i + 1]):
                continue
            # The rows around the line, without the two gaps it makes itself.
            near = [gaps[j] for j in range(max(0, i - 5), min(len(gaps), i + 5)) if normal[j] and j not in (i - 1, i)]
            row = float(np.median(near))
            if partial_only and float(rules[i]["covered"]) >= STRAY_MAX_COVER * full:
                continue
            if whole_rows(ys[i + 1] - ys[i - 1], row, 0.12) \
                    and not whole_rows(gaps[i - 1], row, 0.15) and not whole_rows(gaps[i], row, 0.15):
                stray = i
                break
        if stray is None:
            break
        del rules[stray], ys[stray]
    return rules, ys


def _table_extent(v_rules, h_rules, width, height):
    """(top, bottom, reach) of the table: where most long column rules start
    and end, in pixels; None without at least three of them.

    A quarter of the column rules may start lower or end higher (a faded top,
    the book's fold, the paper's own edge); the 25th and 75th percentiles leave
    those out. `reach` allows for a turned page, whose border meets each
    column rule a little higher or lower than it crosses the page's middle.
    """
    long_rules = [r for r in v_rules if r["hi"] - r["lo"] >= 0.4 * height]
    if len(long_rules) < 3:
        return None
    reach = 4.0 + abs(math.tan(math.radians(_rules_tilt(h_rules)))) * width / 2
    return (float(np.percentile([r["lo"] for r in long_rules], 25)),
            float(np.percentile([r["hi"] for r in long_rules], 75)),
            reach)


def _rule_grey(image):
    """The page in grey for finding printed rules.

    Luminance, except that a pixel is as dark as its green channel when that
    is darker: a red or orange rule (low green) on yellowed paper (high green)
    stands out more, while black rules, blue-black writing and the paper keep
    the grey they had.
    """
    if image.mode not in ("RGB", "RGBA"):
        return np.asarray(image.convert("L"), dtype=np.uint8)
    luminance = np.asarray(image.convert("L"), dtype=np.uint8)
    green = np.asarray(image.getchannel("G"), dtype=np.uint8)
    return np.minimum(luminance, green)


def _grid_score(found):
    """How much of a table detect_grid found: its rows and its columns."""
    suggestion = found["suggestion"]
    return max(0, len(suggestion.get("ruled_ys") or []) - 1), len(suggestion.get("columns") or [])


# Below this many rows or with no column, a page's table counts as not found,
# and detect_grid looks again on the page straightened.
MIN_GRID_ROWS = 3
# A page turned less than this (degrees) is not straightened to look again.
RETRY_SKEW = 0.3
# A table found on a page turned this much (degrees) or more is looked for on
# the page straightened as well, and the look finding more of it is kept: thin
# rules that far turned are found only in part.
RETRY_TILT = 2.0


def detect_grid(page):
    """Printed rules on a page: a template sample, or a document being scanned.

    See _detect_grid_level. A thin printed rule on a page turned more than a
    few degrees is lost there: the rule test looks along level pixel rows, and
    a tilted hairline leaves its row every few dozen pixels (a 1 px rule at
    5°, a faint one at 3°, found nothing at all). So when the first look finds
    no table, the page is straightened (estimate_skew) and looked at again,
    and what is found there is put back on the page as it is (see
    _grid_on_page), with the page's tilt. Each look also follows rules that
    bend, where that finds more of the table (see _detect_grid_both).
    """
    image = Image.open(page) if isinstance(page, str) else page
    found = _detect_grid_both(image)
    rows, columns = _grid_score(found)
    # Found, and on a page level enough for its rules to be followed as it is.
    if rows >= MIN_GRID_ROWS and columns > 0 and abs(float(found.get("tilt") or 0.0)) < RETRY_TILT:
        return found
    skew = estimate_skew(image)
    if abs(skew) < RETRY_SKEW:
        return found
    level = straighten_page(image, skew)
    again = _detect_grid_both(level)
    # Only a table found there counts: on a page with none (a form, a
    # certificate), a few evenly spaced lines found straightened are no rows.
    again_rows, again_columns = _grid_score(again)
    if again_rows < MIN_GRID_ROWS or again_columns == 0 or again_rows + again_columns <= rows + columns:
        return found
    return _grid_on_page(again, skew, image.size, level.size)


def _grid_on_page(found, skew, size, level_size):
    """detect_grid's answer for a page, from what was found on it straightened by `skew`.

    Measured as _detect_grid_level measures a page: each row rule where it
    crosses the middle of the page's width, each column rule where it crosses
    the middle of the table (the middle of the page's height for "vertical"),
    and the page's tilt; so the builder and Snap to table turn the grid onto
    the page as they do any tilted page's.
    """
    (width, height), (level_width, level_height) = size, level_size
    tilt = float(skew) + float(found.get("tilt") or 0.0)
    tan = math.tan(math.radians(tilt))
    cos, sin = math.cos(math.radians(skew)), math.sin(math.radians(skew))

    def back(x, y):
        """A point of the straightened page on the page as it is (the inverse of _straightened_point)."""
        dx, dy = x - level_width / 2, y - level_height / 2
        return width / 2 + dx * cos - dy * sin, height / 2 + dx * sin + dy * cos

    def row_y(y_level):
        """A level row rule's height where it crosses the middle of the page (pixels)."""
        px, py = back(level_width / 2, y_level * level_height)
        return py + (width / 2 - px) * tan

    def column_x(x_level, at_level_y, at_y):
        """A level column rule's place where it crosses height `at_y` of the page (pixels)."""
        px, py = back(x_level * level_width, at_level_y)
        return px - (at_y - py) * tan

    suggestion = dict(found["suggestion"])
    ruled = [row_y(y) for y in suggestion.get("ruled_ys") or []]
    suggestion["ruled_ys"] = [round(y / height, 5) for y in ruled]
    if suggestion.get("bridged_ys"):
        suggestion["bridged_ys"] = [round(row_y(y) / height, 5) for y in suggestion["bridged_ys"]]
    if "frame_bottom" in suggestion:
        suggestion["frame_bottom"] = round(row_y(suggestion["frame_bottom"]) / height, 5)
    if suggestion.get("columns") and ruled:
        top, bottom = ruled[0], ruled[-1]
        middle = (top + bottom) / 2
        columns = []
        for column in suggestion["columns"]:
            left, level_top, span_w, span_h = [float(v) for v in column["box"]]
            level_middle = (level_top + span_h / 2) * level_height
            x0 = column_x(left, level_middle, middle)
            x1 = column_x(left + span_w, level_middle, middle)
            columns.append({**column, "box": [round(x0 / width, 5), round(top / height, 5),
                                              round((x1 - x0) / width, 5), round((bottom - top) / height, 5)]})
        suggestion["columns"] = columns
    return {
        "size": [width, height],
        "horizontal": [round(row_y(y) / height, 5) for y in found.get("horizontal") or []],
        "vertical": [round(column_x(x, level_height / 2, height / 2) / width, 5) for x in found.get("vertical") or []],
        "tilt": round(tilt, 3),
        "suggestion": suggestion,
        "straightened": round(float(skew), 3),
    }


def _detect_grid_both(image):
    """_detect_grid_level both ways: printed rules taken as straight lines (as
    always), and followed where they wave, step or lean (an old or hand-ruled
    page, see _find_rules' `bends`). The bending look is used only where it
    finds a table and more of it than the straight one (no fewer rows, no
    fewer columns, and more of one): a printed register comes out as before.
    """
    gray = _rule_grey(image)
    evidence = _rule_pixels(gray)
    merged = tuple(_merged_fragments(pixels, axis) for pixels, axis in zip(evidence, "hv"))
    straight = _detect_grid_level(image, evidence=evidence, merged=merged)
    bent = _detect_grid_level(image, bends=True, evidence=evidence, merged=merged)
    rows, columns = _grid_score(straight)
    bent_rows, bent_columns = _grid_score(bent)
    if bent_rows >= MIN_GRID_ROWS and bent_columns > 0 and bent_rows >= rows and bent_columns >= columns \
            and bent_rows + bent_columns > rows + columns:
        return dict(bent, bends=True)
    return straight


def _detect_grid_level(page, bends=False, evidence=None, merged=(None, None)):
    """Printed rules on a page: a template sample, or a document being scanned.

    Suggests ruled_ys (the longest run of evenly spaced row rules, with rules
    a worn page lost inside it put back - listed again in bridged_ys - see
    _bridge_missing_rules; lines of
    writing and stray lines are left out first: see _without_writing and
    _drop_stray_rules), columns
    (the spans between vertical rules inside that run) and frame_bottom
    (where those column rules end: the bottom of the table), all as page
    fractions. `page` is a path or a PIL image. Also says how far the page's
    rules are turned ("tilt", degrees clockwise). Row rules are measured where
    they cross the middle of the page's width, column rules where they cross
    the middle of its height.
    """
    image = Image.open(page) if isinstance(page, str) else page
    width, height = image.size
    # `evidence`: _rule_pixels of this page, when the caller has it already (`merged`: and its fragments).
    h_evidence, v_evidence = evidence if evidence is not None else _rule_pixels(_rule_grey(image))
    # With `bends`, rules that wave, step or lean (an old page) are followed where they run.
    h_rules, _ = _find_rules(h_evidence, "h", 0.2 * width, bends=bends, merged=merged[0])
    h_rules = _without_writing(h_rules)
    v_rules, _ = _find_rules(v_evidence, "v", 0.15 * height, bends=bends, merged=merged[1])

    suggestion = {"ruled_ys": [], "columns": [], "estimated_ys": 0}
    centre = width / 2
    table = _table_extent(v_rules, h_rules, width, height)
    if table is not None:
        # Where most column rules end: the table's bottom border, which shows
        # even on a page whose row rules are too faint to find (see fit_geometry).
        suggestion["frame_bottom"] = round(table[1] / height, 5)
    # The paper's own top and bottom edge can show as a rule; it is no row's.
    # Nor is a rule above or below the table's column lines: a title box or a
    # form's header strip. On an aged page whose row rules were too faint to
    # find, the two lines of its "City/Municipality" box and the header's rule
    # passed for three evenly spaced rows 62 px apart (the rows are 39 px), and
    # Snap to table stretched the grid to them.
    rows = sorted((r for r in h_rules if 0.004 * height < _rule_at(r, centre) < 0.996 * height
                   and (table is None or table[0] - table[2] <= _rule_at(r, centre) <= table[1] + table[2])),
                  key=lambda r: _rule_at(r, centre))
    ys = [_rule_at(r, centre) for r in rows]
    if len(ys) >= 3:
        # A rule on warped paper, or printed twice, can come back as two
        # near-parallel rules a few pixels apart; that short gap would break
        # the even rhythm the table body is found by. Keep the longer one.
        typical = float(np.median(np.diff(ys)))
        kept = []
        for rule, y in zip(rows, ys):
            if kept and y - kept[-1][1] < 0.3 * typical:
                if rule["hi"] - rule["lo"] > kept[-1][0]["hi"] - kept[-1][0]["lo"]:
                    kept[-1] = (rule, y)
                continue
            kept.append((rule, y))
        rows = [rule for rule, _ in kept]
        ys = [y for _, y in kept]
        rows, ys = _drop_stray_rules(rows, ys, partial_only=bends)
        rows, ys = _bridge_missing_rules(rows, ys)
    # A line put back by _bridge_missing_rules borrows the rule above it: the
    # same rule twice in a row marks it. The builder shows those lines amber.
    bridged = {i for i in range(1, len(rows)) if rows[i] is rows[i - 1]}
    if len(ys) >= 3:
        gaps = np.diff(ys)
        if bends:
            # Wavy rules come closer and part again across the page: how far
            # apart two of them are is measured along their whole length,
            # not only where they cross the page's middle.
            gaps = np.array([_along_gap(rows[k], rows[k + 1]) if k + 1 not in bridged else None
                             for k in range(len(rows) - 1)], dtype=object)
            gaps = np.array([float(g) if g is not None else float(ys[k + 1] - ys[k]) for k, g in enumerate(gaps)])
        typical = float(np.median(gaps))
        # The ruled body of the table is the longest run of evenly spaced rules;
        # the title, header row and bottom margin break the rhythm. "Evenly"
        # allows an old page's rows: ruled by hand or warped, they differ by
        # a quarter of a row and more (ROW_RUN_LOW .. ROW_RUN_HIGH).
        run_low, run_high = (ROW_RUN_LOW, ROW_RUN_HIGH) if bends else (0.75, 1.25)
        best, start = (0, 0), 0
        for k, gap in enumerate(gaps):
            if not (run_low * typical <= gap <= run_high * typical):
                start = k + 1
                continue
            if k + 1 - start > best[1] - best[0]:
                best = (start, k + 1)
        first, last = best
        # A header band a little taller than a row can pass for one; the
        # rows inside the run keep a steadier spacing than that.
        # (On an old page a first row a little shorter is a row: only a much shorter one is not.)
        def header_like(gap, steady):
            return not (0.7 * steady <= gap <= 1.15 * steady) if bends else abs(gap - steady) > 0.15 * steady

        while last - first >= 3 and header_like(gaps[first], float(np.median(gaps[first:last]))):
            first += 1
        run = ys[first:last + 1]
        run_rules = rows[first:last + 1]
        if len(run) >= 3:
            typical = float(np.median(np.diff(run)))
            # Registers often leave the last row(s) without a printed bottom
            # rule. Fill the space down to the table's bottom border with
            # estimated lines so the last written row still has a band.
            next_rule = ys[last + 1] if last + 1 < len(ys) else None
            estimated = []
            if next_rule is not None:
                y = run[-1] + typical
                while y <= next_rule - 0.5 * typical:
                    estimated.append(y)
                    y += typical
                tail = estimated[-1] if estimated else run[-1]
                if estimated and next_rule - tail <= 1.5 * typical:
                    estimated.append(next_rule)
            run = run + estimated
            suggestion["estimated_ys"] = len(estimated)
            suggestion["ruled_ys"] = [round(y / height, 5) for y in run]
            # Lines inside the run put back where the printed rule was too faint.
            suggestion["bridged_ys"] = [round(ys[i] / height, 5) for i in range(first, last + 1) if i in bridged]

            top, bottom = run[0], run[-1]
            span = bottom - top
            lo_x = min(r["lo"] for r in run_rules)
            hi_x = max(r["hi"] for r in run_rules)
            middle = (top + bottom) / 2
            crossing = [
                (_rule_at(r, middle), r) for r in v_rules
                if r["lo"] <= top + 0.5 * span and r["hi"] >= top + 0.5 * span
                and r["hi"] - r["lo"] >= 0.5 * span
            ]
            if first > 0:
                # Faint row rules can all stop short of the table's frame; the
                # rule above the first row (the header's) still reaches it.
                lo_x = min(lo_x, rows[first - 1]["lo"])
                hi_x = max(hi_x, rows[first - 1]["hi"])
            crossing = sorted(((x, r) for x, r in crossing if lo_x - 6 <= x <= hi_x + 6),
                              key=lambda found: found[0])
            if crossing:
                suggestion["frame_bottom"] = round(float(np.median([r["hi"] for _, r in crossing])) / height, 5)
            # Two lines closer than half a row are no column: the much shorter
            # one is a fold or the shadow of the book's spine beside the frame.
            lines = []
            for x, r in crossing:
                length = r["hi"] - r["lo"]
                if lines and x - lines[-1][0] <= max(8.0, 0.5 * typical):
                    if length < 0.8 * lines[-1][1]:
                        continue
                    if lines[-1][1] < 0.8 * length:
                        lines[-1] = (x, length)
                        continue
                lines.append((x, length))
            deduped = []
            for x, _ in lines:
                if not deduped or x - deduped[-1] > 8:
                    deduped.append(x)
            for left, right in zip(deduped[:-1], deduped[1:]):
                if right - left < 10:
                    continue
                suggestion["columns"].append({
                    "box": [round(left / width, 5), round(top / height, 5),
                            round((right - left) / width, 5), round(span / height, 5)],
                })

    return {
        "size": [width, height],
        "horizontal": [round(_rule_at(r, centre) / height, 5) for r in h_rules],
        "vertical": [round(_rule_at(r, height / 2) / width, 5) for r in v_rules],
        "tilt": round(_rules_tilt(h_rules), 3),
        "suggestion": suggestion,
    }


# ============================================================ per-document detection
#
# Every scanned page sits differently: shifted, scaled by the scanner, and
# tilted. The Detect step straightens the page, finds this page's own table,
# fits the template's columns and rows onto it, and outlines every line - so
# The user sees what will be read before anything goes to TrOCR.

MAX_SKEW_DEGREES = 10.0


def estimate_skew(image, max_degrees=MAX_SKEW_DEGREES):
    """Degrees to rotate the page (counter-clockwise, as PIL rotates) to level it.

    Coarse-to-fine search for the rotation that makes the dark pixels' row
    profile sharpest - printed rules and lines of writing are what line up -
    then refined from the slope of the printed rules themselves.
    """
    gray = image.convert("L")
    scale = min(1.0, 1000.0 / max(gray.size))
    small = gray.resize((max(1, int(gray.width * scale)), max(1, int(gray.height * scale)))) if scale < 1 else gray
    pixels = np.asarray(small, dtype=np.float32)
    dark = Image.fromarray(((pixels < np.percentile(pixels, 90) - 40) * 255).astype(np.uint8))

    def sharpness(angle):
        rotated = np.asarray(dark.rotate(float(angle), resample=Image.NEAREST), dtype=bool)
        profile = rotated.sum(axis=1).astype(np.float64)
        return float(np.sum(np.diff(profile) ** 2))

    from concurrent.futures import ThreadPoolExecutor

    # Pillow turns a picture without holding Python's lock: the cores share the turns.
    with ThreadPoolExecutor(max(1, min(4, os.cpu_count() or 1))) as pool:
        def sharpest(angles):
            return angles[int(np.argmax(list(pool.map(sharpness, angles))))]

        best = sharpest(np.arange(-max_degrees, max_degrees + 0.01, 0.5))
        best = sharpest(np.arange(best - 0.5, best + 0.51, 0.05))

    # The printed rules give a more exact residual than the profile.
    levelled = gray.rotate(float(best), resample=Image.BILINEAR, expand=True, fillcolor=int(np.percentile(pixels, 90)))
    h_evidence, _ = _rule_pixels(np.asarray(levelled, dtype=np.uint8))
    rules, _ = _find_rules(h_evidence, "h", 0.3 * levelled.width)
    if rules:
        weights = np.array([r["hi"] - r["lo"] for r in rules], dtype=float)
        slope = float(np.average([r["b"] for r in rules], weights=weights))
        best += math.degrees(math.atan(slope))
    return float(np.clip(best, -max_degrees, max_degrees))


def straighten_page(image, degrees):
    """The page rotated by `degrees`, grown so no corner is cut off, on paper tone."""
    image = image.convert("RGB")
    paper = tuple(int(v) for v in np.percentile(np.asarray(image).reshape(-1, 3), 90, axis=0))
    return image.rotate(float(degrees), resample=Image.BICUBIC, expand=True, fillcolor=paper)


def _straightened_point(x, y, degrees, old_size, new_size):
    """Where page pixel (x, y) lands after straighten_page(image, degrees)."""
    (width, height), (new_width, new_height) = old_size, new_size
    cos, sin = math.cos(math.radians(degrees)), math.sin(math.radians(degrees))
    dx, dy = x - width / 2, y - height / 2
    return new_width / 2 + dx * cos + dy * sin, new_height / 2 - dx * sin + dy * cos


def grid_tilt(geometry):
    """The ledger's tilt as the user marked it, in degrees clockwise (0 if none).

    The user tilts each column marker on its own; the columns' typical (median)
    tilt is taken as the page's.
    """
    angles = [float(column.get("angle") or 0.0) for column in geometry.get("columns") or []]
    return float(np.median(angles)) if angles else 0.0


def _straighten_geometry(geometry, degrees, old_size, new_size, grid_frame):
    """The markers moved onto the page straightened by `degrees`.

    Every field corner goes where the page takes it, so a field keeps its
    place and loses the page's tilt from its own.

    Columns and row lines are moved only when `grid_frame` (the user tilted the
    columns to match the page); otherwise they stay for Detect to refit. A
    column turned about its own centre lands with that centre where the page
    takes it, standing upright: what remains of its own tilt after the page's
    is a column slightly off the typical one, and the printed rule it is
    snapped to decides its edges anyway. A row line is held as its height
    across the middle of the page (the Align step draws it through that point,
    turned with the columns), so that point goes where the page takes it and
    the line runs level through it.
    """
    (width, height), (new_width, new_height) = old_size, new_size
    moved = dict(geometry)
    columns = geometry.get("columns") or []
    if grid_frame and columns:
        placed = []
        for column in columns:
            x, y, w, h = [float(v) for v in column["box"]]
            cx, cy = _straightened_point((x + w / 2) * width, (y + h / 2) * height, degrees, old_size, new_size)
            placed.append((column, cx, cy, w * width, h * height))
        moved["columns"] = [
            {key: value for key, value in column.items() if key != "angle"} | {"box": [
                (cx - w / 2) / new_width, (cy - h / 2) / new_height, w / new_width, h / new_height,
            ]}
            for column, cx, cy, w, h in placed
        ]
        moved["ruled_ys"] = [
            _straightened_point(width / 2, float(y) * height, degrees, old_size, new_size)[1] / new_height
            for y in geometry.get("ruled_ys") or []
        ]
        if geometry.get("ruled_paths"):
            # A bent line's every point goes where the page takes it.
            moved["ruled_paths"] = [
                [[px / new_width, py / new_height] for px, py in
                 (_straightened_point(float(x) * width, float(y) * height, degrees, old_size, new_size)
                  for x, y in path)]
                for path in geometry["ruled_paths"]
            ]
        if geometry.get("column_edges"):
            # And every point of an edge a square moved sideways.
            moved["column_edges"] = [
                [None if not path else [[px / new_width, py / new_height] for px, py in
                                        (_straightened_point(float(x) * width, float(y) * height, degrees, old_size, new_size)
                                         for x, y in path)]
                 for path in (list(pair) + [None, None])[:2]]
                for pair in geometry["column_edges"]
            ]
    else:
        # The rows are refitted (Detect): bends drawn for the page as it was do not fit them.
        moved.pop("ruled_paths", None)
        moved.pop("column_edges", None)

    fields = []
    for field in geometry.get("fields") or []:
        angle = float(field.get("angle") or 0.0)
        if field.get("polygon"):
            corners = [[float(x) * width, float(y) * height] for x, y in field["polygon"]]
        else:
            x, y, w, h = [float(v) for v in field["box"]]
            corners = _turned_rect_polygon(x * width, y * height, w * width, h * height, angle)
        placed = [_straightened_point(x, y, degrees, old_size, new_size) for x, y in corners]
        polygon = [[min(1.0, max(0.0, x / new_width)), min(1.0, max(0.0, y / new_height))] for x, y in placed]
        xs, ys = [p[0] for p in polygon], [p[1] for p in polygon]
        fields.append(field | {
            "polygon": polygon,
            "box": [min(xs), min(ys), max(1e-3, max(xs) - min(xs)), max(1e-3, max(ys) - min(ys))],
            "angle": round(angle - degrees, 3),
        })
    moved["fields"] = fields
    return moved


def outline_page(page_path, geometry, out_dir, detector=kraken_lines, debug=None, cache_path=None):
    """Scan with OCR from the user's markers, straightening a tilted page first.

    When the user tilted the ledger columns to match the page, the page is
    straightened by their typical tilt and saved in place (as Detect does), so the
    outlines, the crops and the page shown in Verify share one pixel grid.
    The result then also carries "deskew" and the "geometry" used.
    """
    degrees = grid_tilt(geometry)
    if abs(degrees) < 0.05:
        return process_page(page_path, geometry, out_dir, detector=detector, debug=debug,
                            cache_path=cache_path)

    image = Image.open(page_path).convert("RGB")
    straight = straighten_page(image, degrees)
    straight.save(page_path, "PNG")
    moved = _straighten_geometry(geometry, degrees, image.size, straight.size, grid_frame=True)

    # Straightening rewrites the page, so its lines are found afresh.
    result = process_page(page_path, moved, out_dir, detector=detector, debug=debug,
                          cache_path=cache_path)
    result["deskew"] = round(degrees, 3)
    # The grid as drawn, carried onto the straightened page: the cells the crops
    # were kept inside, so Re-align shows them, and reading again keeps to them.
    # (Snapped to the printed rules, the row lines would sit on the writing.)
    result["geometry"] = _drawn_geometry(moved) if CLIP_TO_DRAWN_GRID else _snapped_geometry(result, moved)
    with open(os.path.join(out_dir, "lines.json"), "w", encoding="utf-8") as handle:
        json.dump(result, handle)
    return result


def _fit_1d(template, found, tolerance, prior=None, max_gap=None):
    """Scale and shift that put the most template positions on found positions.

    Every pair of template positions is tried against every pair of found
    positions; the mapping that lands the most template positions within
    `tolerance` of a found one wins, ties going to the smaller residual and
    then to the mapping closest to `prior` (scale, shift). A rule the page
    lacks - faded, or cut off at the page edge - just scores one fewer.
    """
    t = np.asarray(sorted(template), dtype=float)
    f = np.asarray(sorted(found), dtype=float)
    if len(t) < 2 or len(f) < 2:
        return None
    best_key, best = None, None
    max_gap = max_gap or len(t)
    for i in range(len(t)):
        for k in range(i + 1, min(len(t), i + 1 + max_gap)):
            for j in range(len(f)):
                for m in range(j + 1, min(len(f), j + 1 + max_gap)):
                    scale = (f[m] - f[j]) / (t[k] - t[i])
                    if not 0.6 <= scale <= 1.6:
                        continue
                    shift = f[j] - scale * t[i]
                    distance = np.abs(f[None, :] - (scale * t + shift)[:, None]).min(axis=1)
                    hits = int(np.sum(distance <= tolerance))
                    residual = float(np.sum(np.minimum(distance, tolerance)))
                    closeness = 0.0 if prior is None else abs(scale - prior[0]) + abs(shift - prior[1])
                    key = (hits, -round(residual / tolerance, 1), -closeness)
                    if best_key is None or key > best_key:
                        best_key, best = key, (float(scale), float(shift), hits)
    return best


def fit_geometry(image, geometry, found=None):
    """Place the template's columns, rows and fields on this page's own table.

    The template says what the table holds (column names, how many rows); the
    page says where it is.

    Columns: the template's column edges are fitted to the page's vertical
    rules by the scale and shift most edges agree on, so a border cut off at
    the page edge or a faded rule does not throw the rest off.

    Rows: the template's first row line is the top of the page's evenly
    ruled run (both come from the same detector), and the row spacing sets
    the scale. Counting matches would be fooled here - the header's own rules
    and the lines estimated below the last printed rule line up with each
    other one row off. Markers that already sit on the printed rules as well
    as the fit would put them are kept where the user put them.

    Rectangle fields follow the same mapping. process_page then snaps every
    edge and row line to the printed rule it belongs to.
    """
    columns = geometry.get("columns") or []
    ruled = [float(y) for y in geometry.get("ruled_ys") or []]
    fields = geometry.get("fields") or []
    if not columns or len(ruled) < 2:
        return geometry, {"fitted": False, "reason": "This template has no ledger grid to fit."}

    found = found or detect_grid(image)
    edges = []
    for column in sorted(columns, key=lambda c: c["box"][0]):
        for edge in (column["box"][0], column["box"][0] + column["box"][2]):
            if not edges or edge - edges[-1] > 0.004:
                edges.append(edge)
    x_fit = _fit_1d(edges, found["vertical"], tolerance=0.006, prior=(1.0, 0.0))

    suggestion = found["suggestion"]
    printed = suggestion["ruled_ys"][:len(suggestion["ruled_ys"]) - int(suggestion.get("estimated_ys", 0))]

    # Any two edges can always be matched to two rules; at least three, and
    # half of a wide table's edges, must agree before the fit is trusted.
    unfitted = {"fitted": False, "reason": "No ruled table matching this template was found on this page."}
    if x_fit is None or x_fit[2] < max(3, math.ceil(0.5 * len(edges))):
        return geometry, unfitted

    sx, tx, x_hits = x_fit
    layout_pitch = max(1e-6, float(np.median(np.diff(ruled))))
    # The rows stretch with the columns: the page is the same table, scanned
    # or photographed whole, and the markers already sit on this page, so the
    # stretch the columns fit at is the one the rows should have too. A ruled
    # run that disagrees by more than ROW_STRETCH_LIMIT, found from fewer than
    # half the template's row lines, is not this table's rows: on an aged page
    # whose row rules were too faint to find, lines of the form above the
    # table passed for rows and stretched the grid 1.59 times (15 rows of the
    # template's 20). Then the template's rows are kept at the columns'
    # stretch, their last line on the table's bottom border (fit["faint_rows"]).
    faint = len(printed) < 3
    if not faint:
        sy = float(np.median(np.diff(printed))) / layout_pitch
        faint = len(printed) < 0.5 * len(ruled) and abs(sy / sx - 1.0) > ROW_STRETCH_LIMIT
    horizontal = np.asarray(found["horizontal"] or printed or [0.0], dtype=float)
    if faint:
        # Rows that come from the columns' stretch are only as good as the
        # column fit: it must be close to whole. A page shrunk 0.9 with half
        # its column edges matched at the wrong scale would otherwise move a
        # grid it used to leave alone.
        frame = suggestion.get("frame_bottom")
        if frame is None or not found["horizontal"] or x_hits < max(4, math.ceil(0.75 * len(edges))):
            return geometry, unfitted
        sy = sx
        pitch = sy * layout_pitch
        # The border is a printed rule; the column rules' ends only say where it is.
        nearest = float(horizontal[np.abs(horizontal - frame).argmin()])
        bottom = nearest if abs(nearest - frame) <= 0.5 * pitch else float(frame)
        ty = bottom - sy * ruled[-1]
        # Both ends on printed rules: the bottom border, and the header's rule
        # the first row line hangs from. Anything less is a guess.
        top = ty + sy * ruled[0]
        if top < 0 or abs(nearest - (ty + sy * ruled[-1])) > 0.3 * pitch \
                or float(np.abs(horizontal - top).min()) > 0.3 * pitch:
            return geometry, unfitted
    else:
        ty = printed[0] - sy * ruled[0]
        pitch = float(np.median(np.diff(printed)))
    # A faded or damaged rule can cut the ruled run short, and its top then
    # lies rows below the table's. A first row line the user already placed on
    # the printed rules is never traded for one that puts fewer rows there.

    def rows_on_rules(scale, shift):
        """The printed rules the grid's row lines meet, placed by (scale, shift).

        Row by row down the grid, each row's height taken from the grid but
        laid from the rule the line before it met: the template's rows come
        from another page, and a few pixels off in each would add up to a
        whole row by the bottom of a long table.
        """
        y, hits = shift + scale * ruled[0], 0
        for k in range(len(ruled)):
            nearest = float(horizontal[np.abs(horizontal - y).argmin()])
            if abs(nearest - y) <= 0.3 * pitch:
                hits += 1
                y = nearest
            if k + 1 < len(ruled):
                y += scale * (ruled[k + 1] - ruled[k])
        return hits

    # A tie goes to the user: when the markers lead onto as many printed rules
    # as the fit would put them on, they stay where the user put them. A header
    # band as tall as a row lies in the ruled run, and matching rules alone
    # cannot tell it from the first row; the user's placement can - when its
    # first row line is on a printed rule. One that is not (the template's,
    # drawn on another page) has no placement to trust.
    placed, page = rows_on_rules(1.0, 0.0), rows_on_rules(sy, ty)
    on_rule = float(np.abs(horizontal - ruled[0]).min()) <= 0.3 * pitch
    if placed > page or (placed == page and on_rule):
        sy, ty = 1.0, 0.0
    y_hits = len(printed)

    def clamp(value):
        return float(min(1.0, max(0.0, value)))

    # Rows the template has and the page lacks fall past its edge. Clamping them
    # would stack several rule lines on the edge, so the grid ends where the page does.
    new_ruled = [clamp(y) for y in _within_page([ty + sy * y for y in ruled])]
    top, bottom = new_ruled[0], new_ruled[-1]
    fitted = {
        "columns": [
            {"name": column["name"],
             "box": [clamp(tx + sx * column["box"][0]), top,
                     max(0.001, min(sx * column["box"][2], 1 - clamp(tx + sx * column["box"][0]))),
                     max(0.001, bottom - top)]}
            for column in columns
        ],
        "ruled_ys": new_ruled,
        "fields": [
            {**field, "box": [clamp(tx + sx * field["box"][0]), clamp(ty + sy * field["box"][1]),
                              max(0.001, sx * field["box"][2]), max(0.001, sy * field["box"][3])],
             **({"polygon": [[clamp(tx + sx * float(x)), clamp(ty + sy * float(y))] for x, y in field["polygon"]]}
                if field.get("polygon") else {})}
            for field in fields
        ],
    }
    return fitted, {
        "fitted": True,
        "column_edges_matched": f"{x_hits}/{len(edges)}",
        "printed_row_lines": y_hits,
        # The page's row rules were too faint to follow: the template's rows were used.
        **({"faint_rows": True} if faint else {}),
    }


def _rows_moved(before, after):
    """Whole rows the first row line moved between two geometries (down is positive).

    Zero when it moved less than three quarters of a row: that is a nudge onto
    the printed rule, not a different row.
    """
    old = [float(y) for y in before.get("ruled_ys") or []]
    new = [float(y) for y in after.get("ruled_ys") or []]
    if len(old) < 2 or len(new) < 2 or np.median(np.diff(old)) <= 0:
        return 0
    rows = (new[0] - old[0]) / float(np.median(np.diff(old)))
    return int(round(rows)) if abs(rows) >= 0.75 else 0


def _within_page(ruled):
    """Row lines (page fractions) cut to the page.

    Rows wholly off the top or bottom edge hold nothing. The edge itself ends
    the grid when at least half a row of page is left there. Fewer than two
    rules on the page is left alone: there is nothing to cut down to.
    """
    ruled = [float(y) for y in ruled]
    inside = []
    for y in ruled:
        if 0.0 <= y <= 1.0 and (not inside or y > inside[-1] + 1e-4):
            inside.append(y)
    if len(ruled) < 2 or len(inside) < 2:
        return ruled
    pitch = float(np.median(np.diff(ruled)))
    if ruled[0] < 0.0 and inside[0] >= 0.5 * pitch:
        inside.insert(0, 0.0)
    if ruled[-1] > 1.0 and 1.0 - inside[-1] >= 0.5 * pitch:
        inside.append(1.0)
    return inside


def _drawn_geometry(moved):
    """The user's grid as process_page was given it (on the straightened page)."""
    return {
        "columns": [
            {"name": column["name"], "box": [round(float(v), 5) for v in column["box"]]}
            for column in moved.get("columns") or []
        ],
        # Rows turned past the page's edge hold nothing, and are refused when sent back.
        "ruled_ys": [round(float(y), 5) for y in _within_page(list(moved.get("ruled_ys") or []))],
        "fields": moved.get("fields") or [],
        "estimated_rows": [],
        **({"ruled_paths": [[[round(float(x), 5), round(float(y), 5)] for x, y in path]
                            for path in moved["ruled_paths"]]}
           if moved.get("ruled_paths") and len(moved["ruled_paths"]) == len(moved.get("ruled_ys") or []) else {}),
        **({"column_edges": [[None if not path else [[round(float(x), 5), round(float(y), 5)] for x, y in path]
                              for path in (list(pair) + [None, None])[:2]]
                             for pair in moved["column_edges"]]}
           if moved.get("column_edges") and len(moved["column_edges"]) == len(moved.get("columns") or []) else {}),
    }


def _snapped_geometry(result, fitted):
    """The geometry process_page actually used, after snapping to printed rules."""
    grid = result.get("grid")
    if not grid:
        return fitted
    width, height = result["size"]
    left, top, right, bottom = grid["table"]
    centre_x = (left + right) / 2
    centre_y = (top + bottom) / 2
    ruled = [(r["a"] + r["b"] * centre_x) / height for r in grid["rules"]]
    # Row lines no printed rule was found for: the Align step draws them
    # amber, for the user to check against the page.
    unprinted = {round(y, 5) for y, rule in zip(ruled, grid["rules"]) if not rule.get("matched")}
    # A page can have fewer rows than the template: the rules estimated below
    # its last printed one then fall past the page's edge. Rows off the page
    # hold nothing, and a marker that extends beyond the page is refused when
    # the markers are sent back (Detect again, Scan, Snap), so the grid ends
    # where the page does.
    ruled = _within_page(ruled)
    columns = []
    for column in grid["columns"]:
        x0 = column["left"]["a"] + column["left"]["b"] * centre_y
        x1 = column["right"]["a"] + column["right"]["b"] * centre_y
        # A column the user shortened keeps to the rows it reaches.
        reached = [r for r in column.get("rows") or [] if r < len(ruled) - 1]
        y0, y1 = (ruled[reached[0]], ruled[reached[-1] + 1]) if reached else (ruled[0], ruled[-1])
        columns.append({
            "name": column["name"],
            "box": [round(x0 / width, 5), round(y0, 5), round((x1 - x0) / width, 5), round(y1 - y0, 5)],
        })
    return {
        "columns": columns,
        "ruled_ys": [round(y, 5) for y in ruled],
        "fields": fitted.get("fields") or [],
        "estimated_rows": [k for k, y in enumerate(ruled) if round(y, 5) in unprinted],
    }


# ============================================================ rows from the page
#
# Snap to table and Detect take a page's row lines from the page itself, as
# the Template Builder's "Detect from sample" does: a page with more rows than
# the template has every row read, and one with fewer does not carry empty
# rows past its table. The template still says where the table starts and
# what its columns are.

# Rows whose heights differ more than this (tallest / shortest) cannot be
# described by a page's evenly ruled run, so the template's rows are kept.
UNEVEN_TEMPLATE_ROWS = 1.35

# The page's run stands in for the template's rows only when its row height
# is within this share of the grid's.
PAGE_ROW_HEIGHT = 0.15

# The fit's rows may stretch this much more or less than its columns before a
# run found from few row rules is taken for something else (see fit_geometry).
ROW_STRETCH_LIMIT = 0.15


def _row_pitch(ys):
    return float(np.median(np.diff(ys))) if len(ys) >= 2 else 0.0


def _estimated_rows(ruled, horizontal):
    """Indexes of the row lines with no printed rule under them (page fractions)."""
    reach = 0.2 * _row_pitch(ruled)
    return [k for k, y in enumerate(ruled) if not any(abs(h - y) <= reach for h in horizontal)]


def _rows_summary(ruled, horizontal, template_rows, reason=None):
    """Where a grid's rows came from: the page, or (with a reason) the template."""
    return {
        "from_page": reason is None,
        "count": max(0, len(ruled) - 1),
        "template": template_rows,
        "estimated": _estimated_rows(ruled, horizontal),
        **({"reason": reason} if reason else {}),
    }


def _rows_from_page(fitted, found, writing=None, template_rows=None):
    """The fitted grid with its row lines taken from the page's printed rows.

    The fit has already put the grid's first row line on the page (the top of
    the table, or where the user put it when that is as good). From there the
    rows follow the page's evenly ruled run (detect_grid) to its end, rows
    estimated below the last printed rule included as long as they lie
    within the table's column lines.

    Where the run does not reach, the grid's own lines stay: above it when a
    faded rule cut it short at the top, and below it while they still sit on
    printed rules, lie inside the table's column lines, or - when `writing`
    is given - have writing in their row. `writing` is a callable returning
    the written lines' (x, y) as page fractions; it is only called when a row
    below the run might be kept for its writing.

    The grid's rows are kept as they are, with a reason, when the page's run
    cannot stand in for them: rows of different heights, a run of another row
    height, or no run at all.

    `template_rows` is how many rows the grid had as it was sent, before the
    fit cut it at the page's edge (by default, the fitted grid's).

    Returns (geometry, rows), rows saying where the rows came from.
    """
    ruled = [float(y) for y in fitted.get("ruled_ys") or []]
    horizontal = [float(y) for y in found.get("horizontal") or []]
    suggestion = found.get("suggestion") or {}
    run = [float(y) for y in suggestion.get("ruled_ys") or []]
    columns = fitted.get("columns") or []
    if template_rows is None:
        template_rows = max(0, len(ruled) - 1)

    def kept(reason):
        return fitted, _rows_summary(ruled, horizontal, template_rows, reason)

    if len(ruled) < 2 or not columns:
        return kept("no_grid")
    if len(run) < 3:
        return kept("no_rows")
    # A row cut off by the page's edge is short only because the page ends there.
    gaps = [b - a for a, b in zip(ruled, ruled[1:])]
    if ruled[-1] >= 1.0 - 1e-6 and len(gaps) > 1:
        gaps = gaps[:-1]
    if ruled[0] <= 1e-6 and len(gaps) > 1:
        gaps = gaps[1:]
    if min(gaps) <= 0 or max(gaps) > UNEVEN_TEMPLATE_ROWS * min(gaps):
        return kept("uneven_rows")
    pitch = float(np.median(gaps))
    if abs(_row_pitch(run) - pitch) > PAGE_ROW_HEIGHT * pitch:
        return kept("row_height")

    # Rows estimated down to the next printed rule end at the table's column
    # lines: below them is paper, a footer or a signature line, not rows.
    estimated = int(suggestion.get("estimated_ys", 0))
    # The run's guessed lines: down to the next rule, which may be the frame.
    guessed = {round(y, 5) for y in run[len(run) - estimated:]} if estimated else set()
    frame = suggestion.get("frame_bottom")
    frame = float(frame) if frame is not None else None
    if estimated and frame is not None:
        run = run[:len(run) - estimated] + [y for y in run[len(run) - estimated:] if y <= frame + 0.5 * pitch]

    reach = 0.35 * pitch
    if ruled[0] < run[0] - reach:
        # Lines above the run are rows the page lost its rules for; a line
        # less than most of a row above it would only make a sliver.
        head, body = [y for y in ruled if y < run[0] - 0.6 * pitch], run
    else:
        start = min(range(len(run)), key=lambda k: abs(run[k] - ruled[0]))
        if abs(run[start] - ruled[0]) > reach or len(run) - start < 2:
            return kept("no_match")
        head, body = [], run[start:]

    left = min(c["box"][0] for c in columns)
    right = max(c["box"][0] + c["box"][2] for c in columns)
    tail = []
    written = None
    for y in ruled:
        above = tail[-1] if tail else body[-1]
        if y <= above + reach:
            continue
        keep = any(abs(h - y) <= 0.2 * pitch for h in horizontal) \
            or (frame is not None and y <= frame + 0.25 * pitch)
        if not keep and writing is not None:
            if written is None:
                written = [spot for spot in writing() if left <= spot[0] <= right]
            # Writing sits on or just above its row's bottom line.
            keep = any(above + 0.25 * pitch < spot[1] <= y + 0.15 * pitch for spot in written)
        if not keep:
            break
        tail.append(y)

    rows = _within_page(head + body + tail)
    # Past the template's own rows, a line the page does not print, one only
    # guessed down to the table's frame, one below the frame (its outer
    # border) or the paper's very edge is a blank band under the last row,
    # not another row.
    while len(rows) - 1 > template_rows and len(rows) > 2 and (
            rows[-1] >= 1.0 - 0.005 or round(rows[-1], 5) in guessed
            or (frame is not None and rows[-1] > frame + 0.25 * pitch)
            or not any(abs(h - rows[-1]) <= 0.2 * pitch for h in horizontal)):
        rows.pop()
    top, bottom = rows[0], rows[-1]
    geometry = {
        **fitted,
        "columns": [{**column, "box": [column["box"][0], round(top, 5), column["box"][2], round(bottom - top, 5)]}
                    for column in columns],
        "ruled_ys": [round(y, 5) for y in rows],
    }
    return geometry, _rows_summary(rows, horizontal, template_rows)


def _say_rows_were_faint(fit):
    """Name the reason the Align step shows when fit_geometry kept the
    template's rows because the page's row rules were too faint to follow."""
    rows = fit.get("rows")
    if fit.get("faint_rows") and isinstance(rows, dict) and not rows.get("from_page"):
        rows["reason"] = "faint_rows"


def _writing_at(image, page_path, detector, cache_path):
    """Where each written line sits (its baseline's middle), as page fractions."""
    raw, _ = detected_lines(image, page_path, detector, cache_path)
    width, height = image.size
    spots = []
    for entry in raw:
        baseline = np.asarray(entry["baseline"], float)
        spots.append((float(baseline[:, 0].mean()) / width, float(np.median(baseline[:, 1])) / height))
    return spots


def detect_page(page_path, geometry, out_dir, detector=kraken_lines, debug=None, cache_path=None):
    """Straighten a scanned page, fit the template to it, and outline every line.

    The straightened page replaces `page_path`, so everything downstream - the
    outlines, the crops, the page the user sees - shares one pixel grid. Returns
    process_page's result with the rotation applied, the fit, and the
    geometry that was used.

    `keep_grid` in the geometry: the grid was placed on this very page (Snap to
    table or 4 corners in Align, perhaps adjusted by hand since). It is read
    as it is, exactly as Scan reads it (outline_page: a tilted grid has its
    page straightened by the grid's own tilt, its bent lines carried along),
    and not fitted again: the straight refit below would undo a grid bent onto
    a curled page. fit["kept"] and geometry["kept_grid"] say so.
    """
    if geometry.get("keep_grid") and geometry.get("columns") and len(geometry.get("ruled_ys") or []) >= 2:
        return _detect_kept_grid(page_path, geometry, out_dir, detector=detector, debug=debug,
                                 cache_path=cache_path)

    image = Image.open(page_path).convert("RGB")
    degrees = estimate_skew(image)
    if abs(degrees) >= 0.1:
        original_size = image.size
        image = straighten_page(image, degrees)
        image.save(page_path, "PNG")
        # Fields follow the page. Columns do too if the user had already tilted
        # them with the page; upright columns are refitted below.
        geometry = _straighten_geometry(geometry, degrees, original_size, image.size,
                                        grid_frame=abs(grid_tilt(geometry)) >= 0.05)
    else:
        degrees = 0.0

    found = detect_grid(image)
    fitted, fit = fit_geometry(image, geometry, found=found)
    # The rows come from the page, unless the user set them by hand in Align.
    if fit["fitted"] and not geometry.get("keep_rows"):
        fitted, fit["rows"] = _rows_from_page(
            fitted, found, writing=lambda: _writing_at(image, page_path, detector, cache_path),
            template_rows=max(0, len(geometry.get("ruled_ys") or []) - 1))
        _say_rows_were_faint(fit)
    if fit["fitted"]:
        fitted = _keep_shortened_columns(geometry, fitted)
    result = process_page(page_path, fitted, out_dir, detector=detector, debug=debug,
                          row_reach=FITTED_ROW_REACH if fit["fitted"] else ROW_REACH,
                          cache_path=cache_path)
    result["deskew"] = round(degrees, 3)
    result["fit"] = fit
    result["geometry"] = _snapped_geometry(result, fitted)
    moved = _rows_moved(geometry, fitted) if fit["fitted"] else 0
    if moved:
        result["notes"].insert(0, {"code": NOTE_GRID_MOVED, "rows": moved})

    with open(os.path.join(out_dir, "lines.json"), "w", encoding="utf-8") as handle:
        json.dump(result, handle)
    return result


def _detect_kept_grid(page_path, geometry, out_dir, detector=kraken_lines, debug=None, cache_path=None):
    """detect_page for a grid placed on this page (see there): outlined as Scan does."""
    geometry = {key: value for key, value in geometry.items() if key not in ("keep_grid", "keep_rows")}
    result = outline_page(page_path, geometry, out_dir, detector=detector, debug=debug, cache_path=cache_path)
    result["deskew"] = float(result.get("deskew") or 0.0)
    result["fit"] = {"fitted": True, "kept": True}
    # The grid as drawn (on the straightened page when it was turned): the cells
    # the crops were kept inside, bends and all.
    drawn = result.get("geometry") or (_drawn_geometry(geometry) if CLIP_TO_DRAWN_GRID
                                       else _snapped_geometry(result, geometry))
    result["geometry"] = {**drawn, "kept_grid": True}
    with open(os.path.join(out_dir, "lines.json"), "w", encoding="utf-8") as handle:
        json.dump(result, handle)
    return result


def _snap_to_lines(geometry, vertical, horizontal):
    """Each column edge and row line onto its own printed rule, when one is near.

    The fit moves and scales the whole grid at once; real pages are a little
    uneven, so each edge still lands a few pixels off its rule. Edges with no
    printed rule close by (a faded border, the estimated rows below the last
    printed one) stay where the fit put them.
    """
    def nearest(value, lines, reach):
        if not lines:
            return value
        best = min(lines, key=lambda line: abs(line - value))
        return best if abs(best - value) <= reach else value

    ruled = [float(y) for y in geometry.get("ruled_ys") or []]
    spacing = float(np.median(np.diff(ruled))) if len(ruled) >= 2 else 0.02
    ruled = [nearest(y, horizontal, 0.35 * spacing) for y in ruled]
    # Rows stay in order even if two were drawn to one rule.
    ruled = [y for k, y in enumerate(ruled) if k == 0 or y > ruled[k - 1] + 1e-4]

    columns = []
    top, bottom = (ruled[0], ruled[-1]) if ruled else (None, None)
    for column in geometry.get("columns") or []:
        x, y, w, h = [float(v) for v in column["box"]]
        left, right = nearest(x, vertical, 0.015), nearest(x + w, vertical, 0.015)
        if right - left < 0.005:
            left, right = x, x + w
        if top is not None:
            y, h = top, bottom - top
        columns.append({**column, "box": [round(left, 5), round(y, 5), round(right - left, 5), round(h, 5)]})

    return {**geometry, "columns": columns, "ruled_ys": [round(y, 5) for y in ruled]}


def _tilted_grid(geometry, degrees, size):
    """A grid fitted as if its page were level, turned `degrees` clockwise with the page.

    The fit measures every column edge where its printed rule crosses the
    middle of the page's height, and every row line where its rule crosses the
    middle of the page's width. On a tilted page each column is then turned by
    `degrees` about its centre, and that centre is put where its own rules'
    middle and its rows' middle cross: the turned markers lie along the
    tilted table, the outer columns' tops on its first row line rather than a
    few pixels off it. Row lines keep their heights: the Align step draws each
    one through its height at the middle of the page, turned with the columns
    (as _straighten_geometry reads it back). Fields are left as they are.
    """
    width, height = size
    theta = math.radians(degrees)
    cos, sin = math.cos(theta), math.sin(theta)
    columns = []
    for column in geometry.get("columns") or []:
        x, y, w, h = [float(v) for v in column["box"]]
        across = (x + w / 2) * width - width / 2
        middle = (y + h / 2) * height
        # How far along the turned row through the column's middle its centre lies.
        along = across * cos - (middle - height / 2) * sin
        cx, cy = width / 2 + along * cos, middle + along * sin
        # The fit's sizes are measured level; the turned marker's own sides are a little shorter.
        box_w, box_h = w * cos, h * cos
        left = min(max(0.0, cx / width - box_w / 2), 1.0 - box_w)
        top = min(max(0.0, cy / height - box_h / 2), 1.0 - box_h)
        columns.append({**column, "box": [round(left, 5), round(top, 5), round(box_w, 5), round(box_h, 5)],
                        "angle": degrees})
    return {**geometry, "columns": columns}


# ============================================================ flexible grid
#
# Snap to table bends the layout's grid onto the page (flex_grid.py) rather
# than looking for each printed rule on its own: on a faded, curled page the
# rules are too faint or too bent to be found one by one, but the grid as a
# whole still lies on them. The bent grid comes back in the Align step's own
# terms: columns (each turned as its own rules lean), row lines (each held at
# the middle of the page, turned by the table's tilt and its own), and each
# line's bends at the column edges.

# A bent grid this sure of itself, at least, replaces the markers. Measured on
# copies of a synthetic register made old: right fits score 1.0 to 1.8, a page
# with no table at all below 0.9.
FLEX_MIN_SCORE = 0.9

# Another table (a register of another kind, or the wrong layout) also has
# lines to bend a grid onto, and scores as well as a badly worn right one; but
# there some of the grid's lines lie on nothing. A row line met by less than
# FLEX_MISSED_ROW of the typical line's evidence, or a column edge by less than
# FLEX_MISSED_COLUMN, is missed, and more than FLEX_MISSED of either missed is
# not this table. Measured: right fits, worn or not, missed at most 1 of 13
# row lines and 2 of 12 column edges; 14 wrong pages missed 3 or more of one.
FLEX_MISSED_ROW = 0.62
FLEX_MISSED_COLUMN = 0.75
FLEX_MISSED = 0.2

# A row line met by less than this share of the typical line's evidence has no
# printed rule under it to speak of: the Align step draws it amber, to check.
FLEX_FAINT_LINE = 0.5

# A bend smaller than this (page fractions, about half a pixel) is no bend.
FLEX_BEND = 0.0004


def _flex_layout(geometry, size):
    """The grid as flex_grid takes it: column edges and row lines in page pixels.

    Returns (xs, ys, edge_of, ruled) with edge_of[i] = (left, right) indexes
    into xs for column i and `ruled` the row lines used (page fractions: rows
    squeezed to nothing against the page's edge left out), or None without a
    ledger grid.
    """
    width, height = size
    columns = geometry.get("columns") or []
    ruled = sorted(float(y) for y in geometry.get("ruled_ys") or [])
    if len(ruled) >= 3:
        pitch = float(np.median(np.diff(ruled)))
        kept = [ruled[0]]
        for y in ruled[1:]:
            if y - kept[-1] >= 0.3 * pitch:
                kept.append(y)
        ruled = kept
    if not columns or len(ruled) < 2:
        return None
    reach = max(4.0, 0.004 * width)
    raw = sorted((float(c["box"][0]) * width, (float(c["box"][0]) + float(c["box"][2])) * width) for c in columns)
    xs = []
    for left, right in raw:
        for x in (left, right):
            if not xs or x - xs[-1] > reach:
                xs.append(x)
            elif x > xs[-1]:
                # Two columns sharing a rule: one edge between them.
                xs[-1] = (xs[-1] + x) / 2
    edge_of = []
    for column in columns:
        left = float(column["box"][0]) * width
        right = left + float(column["box"][2]) * width
        i = int(np.argmin([abs(x - left) for x in xs]))
        j = int(np.argmin([abs(x - right) for x in xs]))
        if j <= i:
            j = min(i + 1, len(xs) - 1)
        edge_of.append((i, j))
    return xs, [y * height for y in ruled], edge_of, ruled


def _flex_geometry(geometry, fit, size, edge_of):
    """The Align step's markers from a bent grid (flex_grid.fit_grid's answer).

    Returns (geometry, tilts, bends): the columns turned as their edges lean,
    the row lines (heights at the page's middle), and per row line its own
    tilt beyond the table's (degrees) and per column its [left, right] end
    moved up or down from the straight line (page fractions), as the Align
    step's row lines draw them (row-lines.js): a line runs straight from the
    table's left edge to its right edge, turned by the columns' median tilt
    and its own, and each column's piece of it ends where the bends put it.
    """
    width, height = size
    aspect = width / height
    nodes = np.asarray(fit["nodes"], float)
    ruled = sorted(float(y) for y in geometry.get("ruled_ys") or [])
    rows = len(ruled)

    def nearest_line(y):
        return int(np.argmin([abs(r - y) for r in ruled]))

    columns = []
    for column, (i, j) in zip(geometry.get("columns") or [], edge_of):
        x, y, w, h = [float(v) for v in column["box"]]
        # A column the user shortened keeps to the row lines it reached.
        top, bottom = nearest_line(y), nearest_line(y + h)
        if bottom <= top:
            top, bottom = 0, rows - 1
        left, right = nodes[top:bottom + 1, i], nodes[top:bottom + 1, j]
        # Each edge as x = a + b*y; a column turned clockwise leans its foot left (b < 0).
        slope = (np.polyfit(left[:, 1], left[:, 0], 1)[0] + np.polyfit(right[:, 1], right[:, 0], 1)[0]) / 2
        angle = round(-math.degrees(math.atan(slope)), 1)
        corners = np.array([nodes[top, i], nodes[top, j], nodes[bottom, j], nodes[bottom, i]])
        cx, cy = corners.mean(0)
        cos = math.cos(math.radians(angle))
        # Across: the edges' distance at the centre's height, square to the column.
        x_left = float(np.interp(cy, left[:, 1], left[:, 0]))
        x_right = float(np.interp(cy, right[:, 1], right[:, 0]))
        box_w = max(1.0, (x_right - x_left) * cos)
        box_h = max(1.0, float(np.hypot(*((corners[2] + corners[3]) / 2 - (corners[0] + corners[1]) / 2))))
        box = [cx / width - box_w / width / 2, cy / height - box_h / height / 2, box_w / width, box_h / height]
        box[0] = min(max(0.0, box[0]), 1.0 - box[2])
        box[1] = min(max(0.0, box[1]), 1.0 - box[3])
        columns.append({**{k: v for k, v in column.items() if k != "angle"},
                        "box": [round(v, 5) for v in box], **({"angle": angle} if angle != 0 else {})})

    # The table's tilt as the Align step takes it: the columns' median turn.
    table_tilt = float(np.median([c.get("angle", 0.0) for c in columns])) if columns else 0.0
    left = min(c["box"][0] for c in columns)
    right = max(c["box"][0] + c["box"][2] for c in columns)
    order = sorted(range(len(columns)), key=lambda k: columns[k]["box"][0])

    ruled_ys, tilts, bends = [], [], []
    for k in range(rows):
        # Row line k as the bent grid has it: through its nodes, carried on straight past the ends.
        xs, ys = nodes[k, :, 0] / width, nodes[k, :, 1] / height
        sort = np.argsort(xs)
        xs, ys = xs[sort], ys[sort]

        def line_at(x, xs=xs, ys=ys):
            if x < xs[0]:
                return ys[0] + (ys[1] - ys[0]) / (xs[1] - xs[0]) * (x - xs[0])
            if x > xs[-1]:
                return ys[-1] + (ys[-1] - ys[-2]) / (xs[-1] - xs[-2]) * (x - xs[-1])
            return float(np.interp(x, xs, ys))

        # Straight through its two ends, at a turn in tenths of a degree.
        slope = (line_at(right) - line_at(left)) / max(1e-6, right - left)
        own = round(math.degrees(math.atan(slope / aspect)) - table_tilt, 1)
        rise = math.tan(math.radians(table_tilt + own)) * aspect
        y = float(np.mean([line_at(x) - rise * (x - 0.5) for x in (left, right)]))
        ruled_ys.append(y)
        tilts.append(own)
        shifts = []
        for c in order:
            xl = columns[c]["box"][0]
            xr = xl + columns[c]["box"][2]
            dl = line_at(xl) - (y + rise * (xl - 0.5)) if xl > left + 0.002 else 0.0
            dr = line_at(xr) - (y + rise * (xr - 0.5)) if xr < right - 0.002 else 0.0
            shifts.append([round(float(dl), 5) if abs(dl) >= FLEX_BEND else 0.0,
                           round(float(dr), 5) if abs(dr) >= FLEX_BEND else 0.0])
        bends.append(shifts if any(d != 0.0 for pair in shifts for d in pair) else None)

    # Rows in order, on the page: a line pushed past its neighbour keeps a sliver of a row.
    for k in range(1, rows):
        ruled_ys[k] = max(ruled_ys[k], ruled_ys[k - 1] + 1e-4)

    # Fields move with the table (centre where the bent grid takes it), at its stretch.
    placement = fit.get("placement") or {}
    sx, sy = float(placement.get("column_scale", 1.0)), float(placement.get("row_scale", 1.0))
    fields = []
    for field in geometry.get("fields") or []:
        x, y, w, h = [float(v) for v in field["box"]]
        px, py = fit["map"]([(x + w / 2) * width], [(y + h / 2) * height])
        fw, fh = min(1.0, w * sx), min(1.0, h * sy)
        fx = min(max(0.0, float(px[0]) / width - fw / 2), 1.0 - fw)
        fy = min(max(0.0, float(py[0]) / height - fh / 2), 1.0 - fh)
        fields.append({**{k: v for k, v in field.items() if k != "polygon"},
                       "box": [round(fx, 5), round(fy, 5), round(fw, 5), round(fh, 5)]})

    fitted = {
        **{k: v for k, v in geometry.items() if k not in ("columns", "ruled_ys", "fields", "ruled_paths", "column_edges")},
        "columns": columns,
        "ruled_ys": [round(min(1.0, max(0.0, y)), 5) for y in ruled_ys],
        "fields": fields,
    }
    return fitted, tilts, bends


# A page may hold more rows than the layout (a register of 25 rows read with a
# layout drawn on one of 20) or fewer: the bent grid grows by a row while the
# next row down has a printed row line and the column rules run on to it, and
# loses its last row while that row has neither. At most this many times the
# layout's rows.
FLEX_MAX_ROWS = 2.0


def _flex_rows_on_page(found, evidence, size):
    """The bent grid's nodes with rows added or taken off at the bottom (see FLEX_MAX_ROWS).

    Returns (nodes, row strengths, rows added (negative: taken off)). The
    strengths are the fit's own (found["rows"]) for the layout's row lines,
    and measured the same way for the lines added.
    """
    import flex_grid
    from scipy import ndimage

    h_map, v_map, scale = evidence
    row_map = flex_grid.blurred(h_map, 2.2, 0)
    column_map = flex_grid.blurred(v_map, 0, 2.2)
    nodes = np.asarray(found["nodes"], float)
    template_rows = len(nodes) - 1

    def along(points, evidence_map, steps=12):
        """Mean evidence along the polyline through `points` (page pixels)."""
        points = np.asarray(points, float) * scale
        t = np.linspace(0, 1, steps)[:, None]
        path = np.concatenate([(1 - t) * a + t * b for a, b in zip(points[:-1], points[1:])])
        return float(ndimage.map_coordinates(evidence_map, [path[:, 1], path[:, 0]], order=1, mode="constant").mean())

    def row_strength(line):
        return along(line, row_map)

    def columns_through(upper, lower):
        """Mean evidence down the column edges between two row lines."""
        return float(np.mean([along([upper[e], lower[e]], column_map) for e in range(len(upper))]))

    measured = [row_strength(line) for line in nodes]
    typical_row = float(np.median(measured))
    # Lines added are measured here; brought to the fit's own measure of the layout's lines.
    own = [float(v) for v in found["rows"]]
    to_own = float(np.median(own)) / typical_row if typical_row > 0 else 1.0
    strengths = list(own)
    typical_column = float(np.median([columns_through(a, b) for a, b in zip(nodes[:-1], nodes[1:])]))

    def is_row(upper, lower):
        return row_strength(lower) >= FLEX_MISSED_ROW * typical_row \
            and columns_through(upper, lower) >= FLEX_MISSED_COLUMN * typical_column

    added = 0
    width, height = size
    pitch = float(np.median(np.diff(nodes[:, :, 1], axis=0)))
    while len(nodes) - 1 < FLEX_MAX_ROWS * template_rows:
        step = nodes[-1] - nodes[-2]
        if float(np.median(step[:, 1])) < 0.5 * pitch:
            break
        nxt = nodes[-1] + step
        if nxt[:, 1].max() >= height or not is_row(nodes[-1], nxt):
            break
        nodes = np.concatenate([nodes, nxt[None]])
        strengths.append(row_strength(nxt) * to_own)
        added += 1
    if added == 0:
        while len(nodes) > 3 and not is_row(nodes[-2], nodes[-1]):
            nodes = nodes[:-1]
            strengths.pop()
            added -= 1
    return nodes, strengths, added


# A grid on the page's own rows this sure of itself is taken without fitting
# the layout's own rows too (measured: right fits on clean or worn pages score
# up to 1.9, the layout's rows bent onto a page with other rows 0.9 to 1.6).
FLEX_SURE_SCORE = 1.6

# Rows read off the page always fit it, so a grid with another number of rows
# than the layout's rests on its columns alone and must be this sure of itself
# (measured: right fits at the heaviest wear 1.23 and up, wrong layouts mostly below 1.16).
FLEX_OTHER_ROWS_SCORE = 1.16

# Carrying a grid on below its last row: how far the next line may lie from
# where the last row's height puts it, and either end from its middle (rows).
FLEX_CARRY_REACH = 0.25
FLEX_CARRY_TURN = 0.2
# The columns may be worn at the table's foot; the next line may not.
FLEX_CARRY_COLUMN = 0.6


def _geometry_with_rows(geometry, ruled):
    """The grid with other row lines: columns reaching its first or last row line
    reach the new ones, and one the user shortened keeps its share of the rows."""
    old = sorted(float(y) for y in geometry.get("ruled_ys") or [])
    reach = 0.5 * _row_pitch(old)
    stretch = (ruled[-1] - ruled[0]) / (old[-1] - old[0])

    def moved(y):
        if abs(y - old[0]) <= reach:
            return ruled[0]
        if abs(y - old[-1]) <= reach:
            return ruled[-1]
        return min(ruled[-1], max(ruled[0], ruled[0] + (y - old[0]) * stretch))

    columns = []
    for column in geometry.get("columns") or []:
        x, y, w, h = [float(v) for v in column["box"]]
        top, bottom = moved(y), moved(y + h)
        columns.append({**column, "box": [x, top, w, max(1e-3, bottom - top)]})
    return {**geometry, "ruled_ys": list(ruled), "columns": columns}


def _flex_carry_on(found, evidence, size):
    """The bent grid's nodes with rows added at the bottom, each on its own printed line
    (or its last one taken off, when the columns end above it).

    One row at a time: the next line is looked for a row below the last,
    higher or lower and turned a little, and must be printed as the table's
    others are, with the column rules running on to it. The rows of a page
    that shrinks or tilts towards its foot are followed line by line.

    Returns (nodes, row strengths), the added lines' measured as the fit's own.
    """
    import flex_grid
    from scipy import ndimage

    h_map, v_map, scale = evidence
    sharp = flex_grid.blurred(h_map, 1.2, 0)
    column_map = flex_grid.blurred(v_map, 0, 2.2)
    nodes = np.asarray(found["nodes"], float)
    strengths = [float(v) for v in found["rows"]]

    def along(points, evidence_map, steps=12):
        points = np.asarray(points, float) * scale
        t = np.linspace(0, 1, steps)[:, None]
        path = np.concatenate([(1 - t) * a + t * b for a, b in zip(points[:-1], points[1:])])
        return float(ndimage.map_coordinates(evidence_map, [path[:, 1], path[:, 0]], order=1, mode="constant").mean())

    def columns_through(upper, lower):
        return float(np.mean([along([upper[e], lower[e]], column_map) for e in range(len(upper))]))

    measured = [along(line, sharp) for line in nodes]
    typical_row = float(np.median(measured))
    typical_column = float(np.median([columns_through(a, b) for a, b in zip(nodes[:-1], nodes[1:])]))
    if typical_row <= 0:
        return nodes, strengths
    to_own = float(np.median(strengths)) / typical_row
    # A last row no column rule runs through ends on the paper's edge, not on a row line.
    if len(nodes) > flex_grid.MIN_PAGE_ROWS + 1 \
            and columns_through(nodes[-2], nodes[-1]) < FLEX_CARRY_COLUMN * typical_column:
        return nodes[:-1], strengths[:-1]
    edge = flex_grid.PAGE_EDGE / scale
    while len(strengths) < 400:
        step = nodes[-1] - nodes[-2]
        pitch = float(np.median(step[:, 1]))
        xs = nodes[-1][:, 0]
        across = (xs - xs.mean()) / max(1.0, (xs.max() - xs.min()) / 2)
        best = None
        for shift in np.arange(-FLEX_CARRY_REACH * pitch, FLEX_CARRY_REACH * pitch + 1e-6, 0.5 / scale):
            for turn in np.linspace(-FLEX_CARRY_TURN * pitch, FLEX_CARRY_TURN * pitch, 9):
                line = nodes[-1] + step
                line[:, 1] += shift + turn * across
                value = along(line, sharp)
                if best is None or value > best[0]:
                    best = (value, line)
        value, line = best
        if line[:, 1].max() >= size[1] - edge or value < FLEX_MISSED_ROW * typical_row \
                or columns_through(nodes[-1], line) < FLEX_CARRY_COLUMN * typical_column:
            break
        nodes = np.concatenate([nodes, line[None]])
        strengths.append(value * to_own)
    if len(nodes) > len(measured) and flex_grid.REFINE:
        nodes = flex_grid.refine_rows(nodes, h_map, scale)
    return nodes, strengths


def _flex_on_page_rows(image, geometry, layout, evidence):
    """The grid bent onto the rows the page itself has (flex_grid.page_rows).

    Returns (geometry with those rows, the fit, row strengths, row lines with
    nothing printed), or None when the page's rows cannot be read.
    """
    import flex_grid

    xs, ys, _, _ = layout
    page = flex_grid.page_rows(evidence, xs, ys, tilt=grid_tilt(geometry))
    if page is None:
        return None
    rows, seen = list(page["ys"]), list(page["seen"])
    found = flex_grid.fit_grid(image, xs, rows, evidence=evidence, start=page["start"])
    # A page bent most at its foot can end the run early there, or on the paper's edge.
    nodes, strength = _flex_carry_on(found, evidence, image.size)
    added = len(nodes) - len(rows)
    rows = rows[:len(nodes)] + [rows[-1] + (rows[-1] - rows[-2]) * (k + 1) for k in range(added)]
    seen = seen[:len(nodes)] + [1.0] * added
    found = {**found, "nodes": nodes, "rows": strength}
    unseen = [k for k, value in enumerate(seen) if value < flex_grid.ROW_SEEN]
    if unseen:
        # Nothing printed to bend them onto: they lie between their printed neighbours.
        nodes = np.array(found["nodes"], float)
        printed = [k for k in range(len(nodes)) if k not in unseen]
        for k in unseen:
            for e in range(nodes.shape[1]):
                for axis in (0, 1):
                    nodes[k, e, axis] = np.interp(k, printed, nodes[printed, e, axis])
        found = {**found, "nodes": nodes}
    stretch = page["column_scale"]
    on_page = found["map"]
    found = {
        **found,
        "placement": {"row_scale": stretch, "column_scale": stretch},
        # Fields were drawn over the layout's rows: they keep their distance from its first row line.
        "map": lambda x, y: on_page(x, rows[0] + (np.asarray(y, float) - ys[0]) * stretch),
    }
    height = image.size[1]
    return _geometry_with_rows(geometry, [y / height for y in rows]), found, found["rows"], unseen


def _flex_on_layout_rows(image, geometry, layout, evidence):
    """The grid bent onto the page with the layout's own rows (some added or taken off at the bottom).

    Returns the same as _flex_on_page_rows.
    """
    import flex_grid

    xs, ys, _, ruled = layout
    found = flex_grid.fit_grid(image, xs, ys, tilt=grid_tilt(geometry), evidence=evidence)
    nodes, strength, added = _flex_rows_on_page(found, evidence, image.size)
    if added:
        # The layout's rows as the page has them: carried on at its last row's
        # height, or cut, and every column that reached the bottom still does.
        step = ruled[-1] - ruled[-2]
        bottom = ruled[-1]
        ruled = ruled[:len(nodes)] if added < 0 else ruled + [bottom + step * (k + 1) for k in range(added)]
        columns = []
        for column in geometry.get("columns") or []:
            x, y, w, h = [float(v) for v in column["box"]]
            if abs(y + h - bottom) <= 0.5 * step or y + h > ruled[-1]:
                h = ruled[-1] - y
            columns.append({**column, "box": [x, y, w, max(1e-3, h)]})
        geometry = {**geometry, "ruled_ys": ruled, "columns": columns}
        found = {**found, "nodes": nodes}
    return geometry, found, strength, []


def _flex_answer(tried, size, edge_of, template_rows):
    """(geometry, fit) as flex_snap returns them, for one way the grid was bent onto the page."""
    geometry, found, strength, unseen = tried
    fitted, tilts, bends = _flex_geometry(geometry, found, size, edge_of)
    strength = np.asarray(strength, float)
    typical = float(np.median(strength)) if len(strength) else 0.0
    estimated = sorted({k for k, value in enumerate(strength) if value < FLEX_FAINT_LINE * typical} | set(unseen))
    edges = np.asarray(found["columns"], float)
    missed_rows = int(np.sum(strength < FLEX_MISSED_ROW * typical))
    missed_edges = int(np.sum(edges < FLEX_MISSED_COLUMN * float(np.median(edges))))
    table_tilt = float(np.median([c.get("angle", 0.0) for c in fitted["columns"]]))
    return fitted, {
        # The first row line is the header's bottom rule, printed on every
        # register: a grid whose first line meets none sits rows off its table.
        "fitted": bool(found["score"] >= FLEX_MIN_SCORE and missed_rows <= FLEX_MISSED * len(strength)
                       and missed_edges <= FLEX_MISSED * len(edges) and strength[0] >= FLEX_MISSED_ROW * typical),
        "missed": [missed_rows, missed_edges],
        "flexible": True,
        "score": round(found["score"], 3),
        "seconds": found["seconds"],
        "rows": {"from_page": True, "count": len(fitted["ruled_ys"]) - 1, "template": template_rows,
                 "estimated": estimated},
        **({"tilt": round(table_tilt, 1)} if abs(table_tilt) >= SNAP_TILT else {}),
        "ruled_tilts": tilts,
        "ruled_bends": bends,
    }


def flex_snap(image, geometry, evidence=None):
    """The grid bent onto the page: (geometry, fit), or None without a ledger grid.

    The page's own rows are read first, however many there are and however
    tall (_flex_on_page_rows). Unless that fit is sure of itself, the grid is
    also bent with the layout's rows, and the one that meets more of the
    page's lines is kept.

    fit: {"fitted", "flexible": True, "score", "rows", "ruled_tilts", "ruled_bends"}.
    """
    import flex_grid

    layout = _flex_layout(geometry, image.size)
    if layout is None:
        return None
    _, _, edge_of, ruled = layout
    template_rows = max(0, len(geometry.get("ruled_ys") or []) - 1)
    geometry = {**geometry, "ruled_ys": ruled}
    evidence = evidence or flex_grid.line_evidence(image)

    def answer(tried):
        return _flex_answer(tried, image.size, edge_of, template_rows)

    # Rows read off the page are about even. A layout with rows of different
    # heights may well be right about them: the page's are then taken only
    # when every one is printed and there are more than it has.
    gaps = np.diff(ruled)
    even = max(gaps) <= UNEVEN_TEMPLATE_ROWS * min(gaps)
    tried = _flex_on_page_rows(image, geometry, layout, evidence)
    on_page = None
    if tried is not None and (even or (not tried[3] and len(tried[0]["ruled_ys"]) > len(ruled))):
        on_page = answer(tried)
        if len(tried[0]["ruled_ys"]) != len(ruled) and on_page[1]["score"] < FLEX_OTHER_ROWS_SCORE:
            on_page[1]["fitted"] = False
        if on_page[1]["fitted"] and on_page[1]["score"] >= FLEX_SURE_SCORE:
            return on_page
    on_layout = answer(_flex_on_layout_rows(image, geometry, layout, evidence))
    if on_page is None:
        return on_layout
    return max(on_page, on_layout, key=lambda fit: (fit[1]["fitted"], fit[1]["score"]))


# Snap turns the grid with the page from this tilt on (degrees). Markers are
# turned in tenths of a degree, and a tenth across a whole register page moves
# a row line's ends by a pixel or two.
SNAP_TILT = 0.1


def sample_grid(page):
    """Template Builder, "Detect from sample": the printed rules (detect_grid),
    and the table they show bent onto the sample as Snap to table bends a grid
    onto a staff page (flex_snap from _layout_from_page): faint, broken and
    curled rules too, with as many rows as the sample is ruled for.

    Returns detect_grid's answer and "flex": the bent grid as the builder's
    "4 corners" gets it ({"columns": [{"box", "angle"?}], "ruled_ys", "tilts",
    "bends", "estimated"}), or None when no table could be bent onto the page
    (the builder then uses the straight suggestion, as before).
    """
    image = Image.open(page).convert("RGB") if isinstance(page, str) else page.convert("RGB")
    found = detect_grid(image)
    flex = None
    layout = _layout_from_page(found)
    if layout is not None:
        try:
            bent = flex_snap(image, layout)
        except Exception:  # the straight suggestion still stands
            bent = None
        if bent is not None and bent[1].get("fitted"):
            fitted, fit = bent
            ruled = fitted.get("ruled_ys") or []
            flex = {
                "columns": [{key: value for key, value in column.items() if key != "name"}
                            for column in fitted.get("columns") or []],
                "ruled_ys": ruled,
                "tilts": fit.get("ruled_tilts") or [0.0] * len(ruled),
                "bends": fit.get("ruled_bends") or [None] * len(ruled),
                "estimated": list((fit.get("rows") or {}).get("estimated") or []),
                "score": fit.get("score"),
            }
    return {**found, "flex": flex}


def _layout_from_page(found):
    """A starting layout from the table detect_grid found on a page: its
    columns (named Column 1, 2, ... left to right) and its row lines, as
    page fractions; None where it found no table (no column, or fewer than
    two row lines)."""
    suggestion = found.get("suggestion") or {}
    ruled = [float(y) for y in suggestion.get("ruled_ys") or []]
    spans = sorted((column for column in suggestion.get("columns") or [] if column.get("box")),
                   key=lambda column: float(column["box"][0]))
    if not spans or len(ruled) < 2:
        return None
    columns = []
    for column in spans:
        x, y, w, h = [min(1.0, max(0.0, float(v))) for v in column["box"]]
        w, h = min(w, 1.0 - x), min(h, 1.0 - y)
        if w > 0 and h > 0:
            columns.append({"name": f"Column {len(columns) + 1}", "box": [x, y, w, h]})
    if not columns:
        return None
    ruled = sorted(min(1.0, max(0.0, y)) for y in ruled)
    # As the Template Builder's Detect (rowsWithinFrame): lines below the
    # table's frame (a signature line, the margin) are no rows.
    bottom = float(suggestion.get("frame_bottom") or 0.0)
    if len(ruled) >= 3 and bottom > 0:
        row = float(np.median(np.diff(ruled)))
        kept = [y for y in ruled if y <= bottom + 0.5 * row]
        ruled = kept if len(kept) >= 2 else ruled[:2]
    return {"columns": columns, "ruled_ys": ruled, "fields": []}


def snap_page(page_path, geometry, lines_only=False):
    """Snap to table: the markers fitted to this page's printed table, fast.

    The grid is bent onto the page (flex_snap): its columns, row lines, each
    line's own tilt (fit["ruled_tilts"]) and its bends at the column edges
    (fit["ruled_bends"]), with as many rows as the page is ruled for. Only when
    that finds no such table does the older fit run: the column-and-row fit Detect makes on
    the printed rules it finds one by one (the row lines then are the page's
    own, see _rows_from_page, and a page scanned a little turned gets its grid
    turned with it, see _tilted_grid).

    Also returns printed lines (page fractions) for the markers' magnetic
    edges while the user drags them: the bent grid's own, or every printed
    rule found. With `lines_only` nothing is fitted (the Align step asks for
    the lines as a page opens).

    A page with no markers at all (every field deleted in Align) has its
    table found from scratch (_layout_from_page) and that is fitted instead.
    """
    image = Image.open(page_path).convert("RGB")
    found = None
    if not lines_only and not geometry.get("columns") and not geometry.get("fields"):
        found = detect_grid(image)
        geometry = _layout_from_page(found)
        if geometry is None:
            return {
                "size": list(image.size),
                "fit": {"fitted": False,
                        "reason": "No printed table was found on this page. Add a column or a field, then snap again."},
                "geometry": {"columns": [], "ruled_ys": [], "fields": []},
                "lines": {"vertical": found["vertical"], "horizontal": found["horizontal"]},
            }
    if not lines_only:
        flexible = flex_snap(image, geometry)
        if flexible is not None and flexible[1]["fitted"]:
            fitted, fit = flexible
            return {
                "size": list(image.size),
                "fit": fit,
                "geometry": fitted,
                "lines": _grid_lines(fitted),
            }
    found = found or detect_grid(image)
    if lines_only:
        return {
            "size": list(image.size),
            "fit": {"fitted": False, "reason": "Only the printed lines were asked for."},
            "geometry": geometry,
            "lines": {"vertical": found["vertical"], "horizontal": found["horizontal"]},
        }
    fitted, fit = fit_geometry(image, geometry, found=found)
    if fit["fitted"]:
        # The page's own rows first, from the fit's even grid: lines pulled
        # one by one onto the nearest rule first would look uneven to it.
        # Rows taken from the page already lie on its rules (or between
        # them, where it lost one), so only the columns are snapped then.
        fitted, fit["rows"] = _rows_from_page(fitted, found,
                                              template_rows=max(0, len(geometry.get("ruled_ys") or []) - 1))
        _say_rows_were_faint(fit)
        fitted = _snap_to_lines(fitted, found["vertical"],
                                [] if fit["rows"]["from_page"] else found["horizontal"])
        fitted = _keep_shortened_columns(geometry, fitted)
        tilt = round(float(found.get("tilt") or 0.0), 1)
        if abs(tilt) >= SNAP_TILT:
            fitted = _tilted_grid(fitted, tilt, image.size)
            fit["tilt"] = tilt
    return {
        "size": list(image.size),
        "fit": fit,
        "geometry": fitted,
        "lines": {"vertical": found["vertical"], "horizontal": found["horizontal"]},
    }


def _ordered_corners(corners, size):
    """Four clicked corners (page fractions) as page pixels, in order whatever
    order they were clicked in: the top two left to right, then the bottom two
    right to left. Raises ValueError for corners too close together."""
    width, height = size
    points = np.array([[float(x) * width, float(y) * height] for x, y in corners], float)
    if points.shape != (4, 2):
        raise ValueError("Four corners are needed.")
    by_height = points[np.argsort(points[:, 1], kind="stable")]
    top = by_height[:2][np.argsort(by_height[:2, 0])]
    bottom = by_height[2:][np.argsort(-by_height[2:, 0])]
    points = np.vstack([top, bottom])
    area = 0.5 * abs(sum(points[k, 0] * points[(k + 1) % 4, 1] - points[(k + 1) % 4, 0] * points[k, 1]
                         for k in range(4)))
    if area < 0.01 * width * height or min(np.hypot(*(points[1] - points[0])), np.hypot(*(points[3] - points[0]))) < 20:
        raise ValueError("The four corners are too close together: click the corners of the whole table.")
    return points


# "4 corners" counts at most this many rows (the Align step's own limit).
MAX_CORNER_ROWS = 200


def _edge_pixels(edge_points, size):
    """Extra dots clicked on the table's outline (page fractions) as page pixels, or None."""
    if not edge_points:
        return None
    width, height = size
    points = np.array([[float(x) * width, float(y) * height] for x, y in edge_points], float)
    if points.ndim != 2 or points.shape[1] != 2:
        raise ValueError("Each extra dot on the outline needs an x and a y.")
    return points


def corners_snap(page_path, geometry, corners, rows=None, columns=None, edge_points=None):
    """Align step, "4 corners": Snap to table from the table's four corners,
    clicked by a person, for a page Snap cannot find the table on by itself.

    `corners`: page fractions of the first row line's left and right ends and
    the last row line's right and left ends (any order). The layout's own
    columns (names, gaps) and fields are kept and bent onto the page from
    there (flex_grid.fit_grid with corners: no search is made). `rows`: how
    many rows the table has; another number than the markers' spreads that
    many rows evenly between the first and last row line. Without `rows` they
    are counted on the page between the corners, as Snap to table reads a
    page's own rows (flex_grid.count_rows); the markers' own number only when
    the page has no rules to count.

    A page with no columns at all (the layout's deleted in Align) gets a new
    grid of `rows` rows and `columns` columns inside the corners instead, its
    column edges found on the page (corners_grid); fields placed by hand stay.

    `edge_points`: extra dots (page fractions) clicked on the outline between
    the corners where the page curls: the grid starts bent through them
    (flex_grid.outline_map).

    The outline is the area to be read ("Set scan area"): the grid's frame
    stays on it as clicked and every other line inside it
    (flex_grid.keep_to_outline).

    Returns what snap_page returns; "fitted" is always true (the person put
    the corners), and lines with hardly a printed rule under them are listed
    in fit["rows"]["estimated"] (drawn amber, to check).
    """
    import flex_grid

    image = Image.open(page_path).convert("RGB")
    points = _ordered_corners(corners, image.size)
    edge_pixels = _edge_pixels(edge_points, image.size)
    evidence = flex_grid.line_evidence(image)
    counted = None
    if not rows:
        # As Snap to table: the page's own rows, between the first and last row line clicked.
        counted = flex_grid.count_rows(image, points, edge_pixels, evidence=evidence, most=MAX_CORNER_ROWS)
    if not geometry.get("columns"):
        return _corners_fresh_grid(image, geometry, corners, int(rows) if rows else counted, columns,
                                   edge_points, evidence=evidence, counted=counted is not None)
    layout = _flex_layout(geometry, image.size)
    if layout is None:
        raise ValueError("These markers have no table (columns and row lines) to place. Press Reset, then try again.")
    xs, ys, edge_of, ruled = layout
    template_rows = max(0, len(geometry.get("ruled_ys") or []) - 1)
    rows = int(rows) if rows else (counted or len(ruled) - 1)
    if rows < 1:
        raise ValueError("A table needs at least one row.")
    geometry = {**geometry, "ruled_ys": ruled}
    if rows != len(ruled) - 1:
        # Another number of rows: as many, evenly between the first and last line.
        ruled = [ruled[0] + (ruled[-1] - ruled[0]) * k / rows for k in range(rows + 1)]
        geometry = _geometry_with_rows(geometry, ruled)
        ys = [y * image.size[1] for y in ruled]
    found = flex_grid.fit_grid(image, xs, ys, corners=points, evidence=evidence, edge_points=edge_pixels,
                               keep_outline=True)
    fitted, fit = _flex_answer((geometry, found, found["rows"], []), image.size, edge_of, template_rows)
    fit = {**fit, "fitted": True, "corners": True, "rows": {**fit["rows"], "counted": counted is not None}}
    return {
        "size": list(image.size),
        "fit": fit,
        "geometry": fitted,
        "lines": _grid_lines(fitted),
    }


def _corners_fresh_grid(image, geometry, corners, rows, columns, edge_points=None, evidence=None, counted=False):
    """corners_snap for a page with no columns: a grid of `rows` by `columns`
    inside the corners (corners_grid), as snap_page answers. `counted`: the
    rows were counted on the page, not typed."""
    if not columns:
        raise ValueError("This page has no columns: type how many columns the table has, then press Set scan area.")
    if not rows:
        raise ValueError("No row lines could be counted between those corners: type how many rows the table has, "
                         "then press Set scan area.")
    grid = corners_grid(image, corners, rows, columns, edge_points=edge_points, evidence=evidence,
                        keep_outline=True)
    fitted = {
        **geometry,
        "columns": [{"name": f"Column {k + 1}", **column} for k, column in enumerate(grid["columns"])],
        "ruled_ys": grid["ruled_ys"],
        "fields": list(geometry.get("fields") or []),
    }
    tilt = float(np.median([c.get("angle", 0.0) for c in fitted["columns"]])) if fitted["columns"] else 0.0
    fit = {
        "fitted": True,
        "corners": True,
        "flexible": True,
        "score": grid["score"],
        "rows": {"from_page": True, "count": len(fitted["ruled_ys"]) - 1, "template": 0,
                 "estimated": grid["estimated"], "counted": counted},
        **({"tilt": round(tilt, 1)} if abs(tilt) >= SNAP_TILT else {}),
        "ruled_tilts": grid["tilts"],
        "ruled_bends": grid["bends"],
    }
    return {"size": list(image.size), "fit": fit, "geometry": fitted, "lines": _grid_lines(fitted)}


def corners_grid(page, corners, rows, columns, layout=None, edge_points=None, evidence=None,
                 keep_outline=False):
    """Template Builder: a grid of `rows` rows and `columns` columns inside the
    four corners a person clicked on the sample (page fractions: the first row
    line's left and right ends, then the last row line's right and left ends),
    bent onto the page (flex_grid.grid_from_corners). The column edges between
    the corners are found on the page; the rows start evenly spaced.

    `layout`: the layout's own columns, as [left, right] shares (0..1) of its
    table's width, left to right: kept as they are (names, gaps where printed
    columns are left out) and bent onto the page, instead of finding `columns`.
    `keep_outline`: the outline as clicked is the grid's frame (the Align
    step's "Set scan area"); else the frame is fitted to the rules too.

    Returns {"size", "columns": [{"box", "angle"?}] left to right, "ruled_ys",
    "tilts", "bends" (as the Align step and the builder draw row lines),
    "estimated": row lines with hardly a printed rule under them, "score"}.
    """
    import flex_grid

    image = Image.open(page).convert("RGB") if isinstance(page, str) else page.convert("RGB")
    width, height = image.size
    rows, columns = int(rows), int(columns)
    if rows < 1 or columns < 1:
        raise ValueError("A grid needs at least one row and one column.")
    points = _ordered_corners(corners, image.size)

    pairs = [(c, c + 1) for c in range(columns)]
    edges = None
    if layout:
        # The layout's own edges: shared ones once, a gap's two sides both.
        spans = [(float(left), float(right)) for left, right in layout]
        edges = []
        for left, right in spans:
            for x in (left, right):
                if not any(abs(x - e) <= 0.002 for e in edges):
                    edges.append(x)
        edges.sort()
        pairs = [(min(range(len(edges)), key=lambda k: abs(edges[k] - left)),
                  min(range(len(edges)), key=lambda k: abs(edges[k] - right))) for left, right in spans]
    found = flex_grid.grid_from_corners(image, points, rows, columns, edges=edges, evidence=evidence,
                                        edge_points=_edge_pixels(edge_points, image.size), keep_outline=keep_outline)
    nodes = np.asarray(found["nodes"], float)
    xs = nodes[:, :, 0].mean(axis=0)
    top_y, bottom_y = float(nodes[0, :, 1].min()), float(nodes[-1, :, 1].max())
    layout = {
        "columns": [{"name": f"Column {c + 1}", "box": [xs[i] / width, top_y / height, (xs[j] - xs[i]) / width,
                                                        (bottom_y - top_y) / height]}
                    for c, (i, j) in enumerate(pairs)],
        "ruled_ys": [float(np.interp(width / 2, nodes[k, :, 0], nodes[k, :, 1])) / height for k in range(rows + 1)],
        "fields": [],
    }
    fitted, tilts, bends = _flex_geometry(layout, found, image.size, pairs)
    strength = np.asarray(found["rows"], float)
    typical = float(np.median(strength)) if len(strength) else 0.0
    return {
        "size": [width, height],
        "columns": [{k: v for k, v in column.items() if k != "name"} for column in fitted["columns"]],
        "ruled_ys": fitted["ruled_ys"],
        "tilts": tilts,
        "bends": bends,
        "estimated": [k for k, value in enumerate(strength) if value < FLEX_FAINT_LINE * typical],
        "score": round(float(found["score"]), 3),
    }


def builder_corners(page_path, corners, rows, columns, layout=None, edge_points=None):
    """Template Builder, "4 corners", as the Align step's: a grid inside the
    four corners clicked on the sample (corners_grid), with

    - `rows` None or 0: the rows counted on the sample between the first and
      last row line clicked (flex_grid.count_rows, as Align's "Auto");
    - `edge_points`: extra dots (page fractions) clicked on the outline where
      the page curls: the grid starts bent through them;
    - the outline as clicked kept as the grid's frame, every other line inside
      it (flex_grid.keep_to_outline).

    Returns corners_grid's answer and "counted": whether the rows were counted.
    """
    import flex_grid

    image = Image.open(page_path).convert("RGB")
    points = _ordered_corners(corners, image.size)
    evidence = flex_grid.line_evidence(image)
    counted = None
    if not rows:
        counted = flex_grid.count_rows(image, points, _edge_pixels(edge_points, image.size), evidence=evidence,
                                       most=MAX_CORNER_ROWS)
        if not counted:
            raise ValueError("No row lines could be counted between those corners: type how many rows the table has, "
                             "then press Fit grid.")
    grid = corners_grid(image, corners, int(rows) if rows else counted, columns, layout=layout,
                        edge_points=edge_points, evidence=evidence, keep_outline=True)
    return {**grid, "counted": counted is not None}


def _grid_lines(geometry):
    """A grid's row lines and column edges as magnetic lines (page fractions)."""
    edges = sorted({round(float(c["box"][0]), 5) for c in geometry.get("columns") or []}
                   | {round(float(c["box"][0]) + float(c["box"][2]), 5) for c in geometry.get("columns") or []})
    return {"vertical": edges, "horizontal": [round(float(y), 5) for y in geometry.get("ruled_ys") or []]}


# ============================================================ CLI

def _read_json_arg(value):
    if value.startswith("@"):
        with open(value[1:], "r", encoding="utf-8") as handle:
            return json.load(handle)
    if os.path.isfile(value):
        with open(value, "r", encoding="utf-8") as handle:
            return json.load(handle)
    return json.loads(value)


def main(argv=None):
    _run_at_full_speed()  # before any work, and before the helpers start
    code, summary = run_command(argv)
    print(json.dumps(summary))
    return code


def run_command(argv=None):
    """Run one command line ("process --page ..."): (exit code, the JSON summary).

    The script prints the summary as its last line; the long-running helper
    (ml/line_markers_service.py) sends it back instead."""
    parser = argparse.ArgumentParser(description=__doc__.split("\n\n")[0])
    commands = parser.add_subparsers(dest="command", required=True)

    process = commands.add_parser("process", help="Outline and crop every line on a page.")
    process.add_argument("--page", required=True)
    process.add_argument("--geometry", required=True, help="JSON file or string, page fractions.")
    process.add_argument("--out", required=True)
    process.add_argument("--cache", help="Where the detector's lines are kept, to reuse them.")

    detect = commands.add_parser("detect", help="Straighten a page, fit the template to it, and outline every line.")
    detect.add_argument("--page", required=True, help="Replaced by the straightened page.")
    detect.add_argument("--geometry", required=True, help="JSON file or string, page fractions.")
    detect.add_argument("--out", required=True)
    detect.add_argument("--cache", help="Where the detector's lines are kept, to reuse them.")

    crop = commands.add_parser("crop", help="Crop one outline (manual correction).")
    crop.add_argument("--page", required=True)
    crop.add_argument("--polygon", required=True, help="JSON file or string, page pixels.")
    crop.add_argument("--out", required=True)
    crop.add_argument("--lines", help="lines.json of the page, to place the outline in a row.")

    grid = commands.add_parser("grid", help="Detect printed rules on a template sample.")
    grid.add_argument("--page", required=True)
    grid.add_argument("--flex", action="store_true", help="Also the table bent onto the sample (Detect from sample).")

    snap = commands.add_parser("snap", help="Fit the markers to the page's printed table (no line detection).")
    snap.add_argument("--page", required=True)
    snap.add_argument("--geometry", required=True, help="JSON file or string, page fractions.")
    snap.add_argument("--lines-only", action="store_true", help="Only the printed lines, no fit.")
    snap.add_argument("--corners", help="JSON file or string: the table's four corners clicked (page fractions).")
    snap.add_argument("--rows", type=int, help="With --corners: how many rows the table has.")
    snap.add_argument("--columns", type=int,
                      help="With --corners, for a page with no columns: how many columns the new grid has.")
    snap.add_argument("--edge-points",
                      help="With --corners: JSON file or string, extra [x, y] dots on the outline (page fractions).")

    corners = commands.add_parser("corners", help="A grid inside four clicked corners, bent onto the page.")
    corners.add_argument("--page", required=True)
    corners.add_argument("--corners", required=True, help="JSON file or string: four [x, y] page fractions.")
    corners.add_argument("--rows", type=int, help="How many rows; left out, they are counted on the page.")
    corners.add_argument("--columns", required=True, type=int)
    corners.add_argument("--layout", help="JSON file or string: the layout's columns as [left, right] table shares.")
    corners.add_argument("--edge-points",
                         help="JSON file or string, extra [x, y] dots on the outline (page fractions).")

    args = parser.parse_args(argv)

    try:
        if args.command == "process":
            result = outline_page(args.page, _read_json_arg(args.geometry), args.out,
                                  cache_path=args.cache)
            summary = {
                "ok": True,
                "lines": len(result["lines"]),
                "flagged": sum(1 for line in result["lines"] if line["flags"]),
                **({"deskew": result["deskew"]} if "deskew" in result else {}),
                "detector_device": result["detector_device"],
                "timings": result["timings"],
            }
        elif args.command == "detect":
            result = detect_page(args.page, _read_json_arg(args.geometry), args.out,
                                 cache_path=args.cache)
            summary = {
                "ok": True,
                "lines": len(result["lines"]),
                "flagged": sum(1 for line in result["lines"] if line["flags"]),
                "deskew": result["deskew"],
                "fit": result["fit"],
                "detector_device": result["detector_device"],
                "timings": result["timings"],
            }
        elif args.command == "crop":
            polygon = _read_json_arg(args.polygon)
            _, bbox = crop_line(args.page, polygon, args.out)
            lines_json = _read_json_arg(args.lines) if args.lines else None
            column, row, flags = place_outline(polygon, lines_json)
            summary = {"ok": True, "bbox": bbox, "column_index": column, "row": row, "flags": flags}
        elif args.command == "corners":
            summary = {"ok": True, **builder_corners(args.page, _read_json_arg(args.corners), args.rows, args.columns,
                                                     layout=_read_json_arg(args.layout) if args.layout else None,
                                                     edge_points=_read_json_arg(args.edge_points)
                                                     if args.edge_points else None)}
        elif args.command == "snap":
            if args.corners:
                summary = {"ok": True, **corners_snap(args.page, _read_json_arg(args.geometry),
                                                      _read_json_arg(args.corners), rows=args.rows,
                                                      columns=args.columns,
                                                      edge_points=_read_json_arg(args.edge_points)
                                                      if args.edge_points else None)}
            else:
                summary = {"ok": True, **snap_page(args.page, _read_json_arg(args.geometry), lines_only=args.lines_only)}
        else:
            summary = {"ok": True, **(sample_grid(args.page) if args.flex else detect_grid(args.page))}
    except Exception as error:  # reported to Laravel as a message, not a traceback
        return 1, {"ok": False, "error": f"{type(error).__name__}: {error}"}

    return 0, summary


if __name__ == "__main__":
    # flex_grid imports line_markers: it gets this very script, not a second copy read and compiled again.
    sys.modules.setdefault("line_markers", sys.modules["__main__"])
    sys.exit(main())
