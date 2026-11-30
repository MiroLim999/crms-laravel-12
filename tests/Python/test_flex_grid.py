"""Snap to table on an old register: faint, curled rules (flex_grid.py), and
reading a page along the bent row lines it gives (process_page, ruled_paths).

Why: on copies of a synthetic birth register made old, a fade to 55% alone left
detect_grid with no rows at all, so Snap to table could only leave the markers
where they were; a page curling near the book's spine bends every rule, and
straight row lines cut the writing at the page's end. The grid is now bent
onto the page as a whole, and read along its bends.

    ml\\.venv-kraken\\Scripts\\python.exe -m unittest tests.Python.test_flex_grid
"""

import importlib.util
import json
import math
import os
import subprocess
import sys
import tempfile
import unittest

import numpy as np
from PIL import Image, ImageDraw

sys.path.insert(0, os.path.join(os.path.dirname(__file__), "..", "..", "ml"))

import line_markers as lm  # noqa: E402

HAS_STACK = all(importlib.util.find_spec(name) for name in ("scipy", "skimage", "shapely", "torch"))

PAPER = (236, 222, 190)
WIDTH, HEIGHT = 1400, 1120
EDGES = [80, 140, 420, 560, 680, 900, 1150, 1320]
TOP, PITCH, ROWS = 200, 52, 12


class Register:
    """A register page whose rules curl down toward its right edge (the book's
    spine), drawn `shade` grey levels darker than the paper."""

    def __init__(self, shade=80, curl=0.0, rows=ROWS, edges=EDGES, words=False, pitch=PITCH):
        self.edges, self.rows, self.curl, self.pitch = list(edges), rows, curl, pitch
        self.image = Image.new("RGB", (WIDTH, HEIGHT), PAPER)
        draw = ImageDraw.Draw(self.image)
        colour = tuple(max(0, c - shade) for c in PAPER)
        bottom = TOP + rows * pitch
        header = TOP - int(1.4 * PITCH)
        # Every row rule, the header's top, and the columns down to the bottom border.
        for y in [header] + [TOP + k * pitch for k in range(rows + 1)]:
            xs = np.arange(self.edges[0], self.edges[-1] + 1, 8)
            draw.line([(float(x), self.y_at(y, x)) for x in xs], fill=colour, width=2)
        for x in self.edges:
            ys = np.arange(header, bottom + 1, 8)
            draw.line([(float(x), float(y) + self.drop(x)) for y in ys], fill=colour, width=2)
        self.detected = []
        if words:
            for r in range(rows):
                for c in range(len(self.edges) - 1):
                    x0, x1 = self.edges[c] + 14, self.edges[c + 1] - 14
                    xs = np.arange(x0, x1 + 1, 6)
                    base = [self.y_at(TOP + (r + 1) * PITCH, x) - 0.22 * PITCH for x in xs]
                    points = [(float(x), b - (0.25 * PITCH if k % 2 else 0)) for k, (x, b) in enumerate(zip(xs, base))]
                    draw.line(points, fill=(30, 30, 60), width=2)
                    self.detected.append({
                        "baseline": [[float(x), float(b)] for x, b in zip(xs[::4], base[::4])],
                        "boundary": [[x0 - 2, base[0] - 0.45 * PITCH], [x1 + 2, base[-1] - 0.45 * PITCH],
                                     [x1 + 2, base[-1] + 0.12 * PITCH], [x0 - 2, base[0] + 0.12 * PITCH]],
                    })

    def drop(self, x):
        """How far the paper's curl pulls a rule down at x (pixels)."""
        t = (x - self.edges[0]) / (self.edges[-1] - self.edges[0])
        return self.curl * t ** 2

    def y_at(self, y, x):
        return y + self.drop(x)

    def true_rows(self):
        return [TOP + k * self.pitch for k in range(self.rows + 1)]

    def geometry(self, rows=None, dy=0.0, curled_paths=False):
        """The layout as the template would put it: level, straight, `dy` px off."""
        rows = rows or self.rows
        ys = [(TOP + k * PITCH + dy + self.drop(WIDTH / 2)) / HEIGHT for k in range(rows + 1)]
        geometry = {
            "columns": [{"name": f"C{c + 1}", "box": [self.edges[c] / WIDTH, ys[0],
                                                      (self.edges[c + 1] - self.edges[c]) / WIDTH, ys[-1] - ys[0]]}
                        for c in range(len(self.edges) - 1)],
            "ruled_ys": ys,
            "fields": [],
        }
        if curled_paths:
            xs = np.linspace(self.edges[0], self.edges[-1], 15)
            geometry["ruled_paths"] = [[[float(x) / WIDTH, self.y_at(TOP + k * PITCH, x) / HEIGHT] for x in xs]
                                       for k in range(rows + 1)]
        return geometry

    def save(self):
        folder = tempfile.mkdtemp()
        path = os.path.join(folder, "page.png")
        self.image.save(path)
        return path


def drawn_row_line(snapped, index, x):
    """Row line `index` at page pixel x, as the Align step draws it from Snap's answer
    (row-lines.js): straight through its height at the page's middle, turned by the
    columns' median tilt and its own, plus its bend at the column edges."""
    geometry, fit = snapped["geometry"], snapped["fit"]
    width, height = snapped["size"]
    aspect = width / height
    columns = sorted(geometry["columns"], key=lambda c: c["box"][0])
    tilt = float(np.median([c.get("angle", 0.0) for c in columns])) + (fit.get("ruled_tilts") or [0] * 99)[index]
    rise = math.tan(math.radians(tilt)) * aspect
    y = geometry["ruled_ys"][index]
    left = min(c["box"][0] for c in columns)
    right = max(c["box"][0] + c["box"][2] for c in columns)
    bends = (fit.get("ruled_bends") or [None] * 99)[index]
    xs, ys = [left], [y + rise * (left - 0.5)]
    for c, column in enumerate(columns):
        xl, xr = column["box"][0], column["box"][0] + column["box"][2]
        bend = bends[c] if bends else [0.0, 0.0]
        xs += [xl, xr]
        ys += [y + rise * (xl - 0.5) + (bend[0] if xl > left + 0.002 else 0.0),
               y + rise * (xr - 0.5) + (bend[1] if xr < right - 0.002 else 0.0)]
    xs.append(right)
    ys.append(y + rise * (right - 0.5))
    order = np.argsort(xs, kind="stable")
    return float(np.interp(x / width, np.asarray(xs)[order], np.asarray(ys)[order])) * height


@unittest.skipUnless(HAS_STACK, "needs scipy, scikit-image, shapely and torch (ml/.venv-kraken)")
class FlexibleSnapTest(unittest.TestCase):
    def test_a_faint_curled_register_is_snapped_line_for_line(self):
        page = Register(shade=13, curl=28.0)
        # The rules are too faint for the printed-rule finder: no table at all.
        self.assertLess(len(lm.detect_grid(page.image)["suggestion"]["ruled_ys"]), 3)

        snapped = lm.snap_page(page.save(), page.geometry(dy=14))

        # As the CLI prints it for Laravel.
        json.loads(json.dumps(snapped))
        self.assertTrue(snapped["fit"]["fitted"])
        self.assertTrue(snapped["fit"]["flexible"])
        self.assertEqual(ROWS + 1, len(snapped["geometry"]["ruled_ys"]))
        # Every row line on its curled rule, at every column edge, as Align draws it.
        for k, y in enumerate(page.true_rows()):
            for x in page.edges:
                self.assertAlmostEqual(page.y_at(y, x), drawn_row_line(snapped, k, x), delta=3,
                                       msg=f"row line {k} at x={x}")
        # Every column edge on its rule (at the table's middle).
        columns = sorted(snapped["geometry"]["columns"], key=lambda c: c["box"][0])
        for column, (left, right) in zip(columns, zip(page.edges, page.edges[1:])):
            self.assertAlmostEqual(left, column["box"][0] * WIDTH, delta=3)
            self.assertAlmostEqual(right, (column["box"][0] + column["box"][2]) * WIDTH, delta=3)

    def test_a_level_clean_register_keeps_a_straight_grid(self):
        page = Register()
        snapped = lm.snap_page(page.save(), page.geometry(dy=-10))

        self.assertTrue(snapped["fit"]["flexible"])
        self.assertTrue(all(abs(t) < 0.15 for t in snapped["fit"]["ruled_tilts"]))
        for k, y in enumerate(page.true_rows()):
            self.assertAlmostEqual(y, snapped["geometry"]["ruled_ys"][k] * HEIGHT, delta=2)

    def test_a_page_with_more_rows_than_the_layout_is_read_row_for_row(self):
        page = Register(rows=15)
        snapped = lm.snap_page(page.save(), page.geometry(rows=12))

        self.assertTrue(snapped["fit"]["flexible"])
        self.assertEqual({"from_page": True, "count": 15, "template": 12, "estimated": []}, snapped["fit"]["rows"])
        for k, y in enumerate(page.true_rows()):
            self.assertAlmostEqual(y, snapped["geometry"]["ruled_ys"][k] * HEIGHT, delta=2)
        # The columns reach the new last row line.
        for column in snapped["geometry"]["columns"]:
            self.assertAlmostEqual(page.true_rows()[-1], (column["box"][1] + column["box"][3]) * HEIGHT, delta=3)

    def other_rows(self, page, layout_rows, dy=0.0):
        """The page's columns with a layout of `layout_rows` rows down a 12-row table."""
        geometry = page.geometry(dy=dy)
        top, bottom = (TOP + dy) / HEIGHT, (TOP + ROWS * PITCH + dy) / HEIGHT
        geometry["ruled_ys"] = [float(y) for y in np.linspace(top, bottom, layout_rows + 1)]
        geometry["columns"] = [{**c, "box": [c["box"][0], top, c["box"][2], bottom - top]}
                               for c in geometry["columns"]]
        return geometry

    def assertRowsFound(self, page, snapped, layout_rows):
        self.assertTrue(snapped["fit"]["fitted"])
        self.assertTrue(snapped["fit"]["flexible"])
        rows = snapped["fit"]["rows"]
        self.assertEqual((True, page.rows, layout_rows), (rows["from_page"], rows["count"], rows["template"]))
        self.assertEqual(page.rows + 1, len(snapped["geometry"]["ruled_ys"]))
        for k, y in enumerate(page.true_rows()):
            for x in (200, 500, 800, 1100, 1280):
                self.assertAlmostEqual(page.y_at(y, x), drawn_row_line(snapped, k, x), delta=0.2 * page.pitch,
                                       msg=f"row line {k} at {x}")

    def test_rows_of_another_height_are_counted_on_the_page(self):
        # The user's page, 2026-11-30: ruled for 20 rows, read with a layout of 12. The 12 were
        # bent onto whichever of its rules were nearest.
        for rows, pitch, layout_rows in ((20, 31, 12), (16, 39, 12), (8, 78, 12), (8, 52, 12), (25, 25, 20)):
            with self.subTest(rows=rows, layout_rows=layout_rows):
                page = Register(shade=40, curl=24.0, rows=rows, pitch=pitch)

                self.assertRowsFound(page, lm.snap_page(page.save(), self.other_rows(page, layout_rows, dy=8)),
                                     layout_rows)

    def test_rows_are_counted_where_the_curl_is_more_than_a_row(self):
        page = Register(shade=25, curl=60.0, rows=20, pitch=31)

        self.assertRowsFound(page, lm.snap_page(page.save(), self.other_rows(page, 12)), 12)

    def test_a_shortened_column_keeps_its_share_of_the_pages_rows(self):
        geometry = {"columns": [{"name": "A", "box": [0.1, 0.2, 0.3, 0.6]}, {"name": "B", "box": [0.4, 0.2, 0.3, 0.3]}],
                    "ruled_ys": [0.2, 0.35, 0.5, 0.65, 0.8]}

        moved = lm._geometry_with_rows(geometry, [0.1, 0.2, 0.3, 0.4, 0.5, 0.6, 0.7, 0.8, 0.9])

        self.assertEqual(9, len(moved["ruled_ys"]))
        whole, half = (column["box"] for column in moved["columns"])
        self.assertAlmostEqual(0.1, whole[1])
        self.assertAlmostEqual(0.9, whole[1] + whole[3])
        self.assertAlmostEqual(0.5, half[1] + half[3])

    def test_a_page_with_another_table_is_not_bent_onto(self):
        # The layout has seven columns; this page's table has four, in other places.
        page = Register(edges=[100, 400, 700, 1000, 1300])
        layout = Register().geometry()

        flexible = lm.flex_snap(page.image, layout)

        self.assertFalse(flexible[1]["fitted"])

    def test_blank_paper_is_not_bent_onto(self):
        image = Image.new("RGB", (WIDTH, HEIGHT), PAPER)
        self.assertFalse(lm.flex_snap(image, Register().geometry())[1]["fitted"])

    def test_the_lines_alone_are_found_without_a_fit(self):
        page = Register()
        geometry = page.geometry(dy=20)

        snapped = lm.snap_page(page.save(), geometry, lines_only=True)

        self.assertFalse(snapped["fit"]["fitted"])
        self.assertIs(geometry, snapped["geometry"])
        self.assertGreaterEqual(len(snapped["lines"]["horizontal"]), ROWS)
        self.assertGreaterEqual(len(snapped["lines"]["vertical"]), len(EDGES) - 1)

    def test_a_page_with_every_marker_deleted_is_snapped_to_its_own_table(self):
        page = Register()

        snapped = lm.snap_page(page.save(), {"columns": [], "ruled_ys": [], "fields": []})

        self.assertTrue(snapped["fit"]["fitted"], snapped["fit"].get("reason"))
        columns = snapped["geometry"]["columns"]
        self.assertEqual(len(EDGES) - 1, len(columns))
        self.assertEqual([f"Column {k + 1}" for k in range(len(columns))], [c["name"] for c in columns])
        self.assertGreaterEqual(len(snapped["geometry"]["ruled_ys"]), ROWS)

    def test_blank_paper_with_every_marker_deleted_says_no_table_was_found(self):
        path = os.path.join(tempfile.mkdtemp(), "blank.png")
        Image.new("RGB", (WIDTH, HEIGHT), PAPER).save(path)

        snapped = lm.snap_page(path, {"columns": [], "ruled_ys": [], "fields": []})

        self.assertFalse(snapped["fit"]["fitted"])
        self.assertIn("No printed table", snapped["fit"]["reason"])


@unittest.skipUnless(HAS_STACK, "needs scipy, scikit-image, shapely and torch (ml/.venv-kraken)")
class FastSnapTest(unittest.TestCase):
    """Snap starts Python afresh for every page: loading torch took longer than its work."""

    def test_the_script_snaps_a_page_without_loading_torch(self):
        page = Register()
        script = os.path.join(os.path.dirname(lm.__file__), "line_markers.py")
        # -X importtime lists every module loaded, on stderr.
        run = subprocess.run([sys.executable, "-X", "importtime", script, "snap", "--page", page.save(),
                              "--geometry", json.dumps(page.geometry(dy=8))],
                             capture_output=True, text=True, stdin=subprocess.DEVNULL)

        self.assertTrue(json.loads(run.stdout.strip().splitlines()[-1])["fit"]["flexible"])
        loaded = [line.split("|")[-1].strip() for line in run.stderr.splitlines() if line.startswith("import time:")]
        self.assertIn("flex_grid", loaded)
        self.assertNotIn("torch", loaded)
        # Nor is line_markers read and compiled a second time (flex_grid imports it).
        self.assertNotIn("line_markers", loaded)

    def test_the_bending_reads_its_control_points_as_torch_does(self):
        import flex_grid
        import torch
        import torch.nn.functional as F

        control = np.random.default_rng(3).normal(size=(2, 5, 6))
        # Past the frame's ends too (carried-on rows, fields outside the table).
        points = np.random.default_rng(4).uniform(-1.4, 1.4, (200, 2))
        theirs = F.grid_sample(torch.tensor(control)[None], torch.tensor(points)[None, None], mode="bicubic",
                               align_corners=True, padding_mode="border")[0, :, 0].T.numpy()
        np.testing.assert_allclose(flex_grid._displacement(control, points), theirs, atol=1e-9)

        finer = F.interpolate(torch.tensor(control)[None], size=(7, 8), mode="bicubic", align_corners=True)[0].numpy()
        ours = flex_grid._cubic_weights(np.linspace(-1, 1, 7), 5) @ control @ flex_grid._cubic_weights(np.linspace(-1, 1, 8), 6).T
        np.testing.assert_allclose(ours, finer, atol=1e-9)

    def test_the_evidence_is_sampled_as_torch_does_with_its_slopes(self):
        import flex_grid
        import torch
        import torch.nn.functional as F

        evidence = np.random.default_rng(5).random((40, 60)).astype(np.float32)
        x = np.random.default_rng(6).uniform(-6, 66, 400)
        y = np.random.default_rng(7).uniform(-6, 46, 400)
        tx, ty = (torch.tensor(v, requires_grad=True) for v in (x, y))
        grid = torch.stack([tx / 59 * 2 - 1, ty / 39 * 2 - 1], -1)[None, None]
        theirs = F.grid_sample(torch.tensor(evidence, dtype=torch.float64)[None, None], grid, align_corners=True)
        theirs.sum().backward()

        value, dx, dy = flex_grid._bilinear(*flex_grid._padded(evidence), x, y)
        np.testing.assert_allclose(value, theirs.detach().numpy().ravel(), atol=1e-5)
        np.testing.assert_allclose(dx, tx.grad.numpy(), atol=1e-5)
        np.testing.assert_allclose(dy, ty.grad.numpy(), atol=1e-5)

    def test_a_kept_blur_belongs_to_its_own_map(self):
        import flex_grid
        from scipy import ndimage

        for seed in range(4):
            evidence = np.random.default_rng(seed).random((30, 30)).astype(np.float32)
            np.testing.assert_array_equal(ndimage.gaussian_filter(evidence, (1.2, 0)),
                                          flex_grid.blurred(evidence, 1.2, 0))
            self.assertIs(flex_grid.blurred(evidence, 1.2, 0), flex_grid.blurred(evidence, 1.2, 0))
            del evidence
        # Nothing is kept once its map is gone (the line finder runs for days).
        self.assertEqual({}, {k: v for k, v in flex_grid._blurred_maps.items() if v[0]() is None})

    def test_part_of_a_turned_page_is_that_part_of_the_whole(self):
        import flex_grid

        picture = Image.fromarray(np.random.default_rng(8).random((90, 120)).astype(np.float32))
        for angle in (-5.0, -0.5, 0.0, 1.7, 5.0):
            whole = np.asarray(picture.rotate(angle, resample=Image.BILINEAR))
            np.testing.assert_allclose(flex_grid._turned_back(picture, angle, 18, 81), whole[18:81], atol=1e-4)


@unittest.skipUnless(HAS_STACK, "needs scipy, scikit-image, shapely and torch (ml/.venv-kraken)")
class FastRulesTest(unittest.TestCase):
    """The rule test's windows (detect_grid: asked as every page opens) give what scipy's filters gave."""

    def test_the_windows_are_scipys(self):
        from scipy import ndimage

        rng = np.random.default_rng(9)
        for shape in ((70, 90), (5, 64), (64, 3), (33, 33)):
            page = rng.integers(0, 256, shape, dtype=np.uint8)
            mask = rng.random(shape) < 0.5
            for axis in (0, 1):
                size = (9, 1) if axis == 0 else (1, 9)
                np.testing.assert_array_equal(ndimage.grey_dilation(page, size=size),
                                              lm._sliding(page, 9, axis, np.maximum))
                np.testing.assert_array_equal(ndimage.grey_erosion(page, size=size),
                                              lm._sliding(page, 9, axis, np.minimum))
                for length in (1, 7, 31, 60, 64):
                    counted = ndimage.uniform_filter1d(mask.astype(np.float64), length, axis=axis) * length
                    np.testing.assert_array_equal(np.rint(counted).astype(int),
                                                  lm._sliding(mask.astype(np.uint8), length, axis, np.add))
            np.testing.assert_array_equal(ndimage.binary_dilation(mask, np.ones((3, 3), bool)), lm._grown(mask))

    def test_the_rule_pixels_are_those_of_the_plain_filters(self):
        from scipy import ndimage

        def plain(gray, axis, bridge=None):
            g = gray.astype(np.int16)
            dark = (ndimage.grey_closing(g, size=(9, 1) if axis == "h" else (1, 9)) - g) > 15
            if bridge is not None:
                dark |= ndimage.binary_dilation(bridge, np.ones((3, 3), bool))
            return dark & (ndimage.uniform_filter1d(dark.astype(np.float32), 60, axis=1 if axis == "h" else 0) >= 0.55)

        for page in (Register(words=True), Register(shade=22, curl=30.0)):
            gray = np.asarray(page.image.convert("L"), dtype=np.uint8)
            upright = plain(gray, "v")
            level = plain(gray, "h", upright)
            horizontal, vertical = lm._rule_pixels(gray)
            np.testing.assert_array_equal(level, horizontal)
            np.testing.assert_array_equal(plain(gray, "v", level), vertical)

    def test_the_second_look_does_not_change_what_the_first_one_found(self):
        # Both looks start from the same fragments (_merged_fragments): neither may alter them.
        page = Register(curl=24.0, words=True)
        evidence = lm._rule_pixels(lm._rule_grey(page.image))
        merged = tuple(lm._merged_fragments(pixels, axis) for pixels, axis in zip(evidence, "hv"))
        for bends in (True, False, True):
            self.assertEqual(lm._detect_grid_level(page.image, bends=bends, evidence=evidence),
                             lm._detect_grid_level(page.image, bends=bends, evidence=evidence, merged=merged))


@unittest.skipUnless(HAS_STACK, "needs scipy, scikit-image, shapely and torch (ml/.venv-kraken)")
class GridFromCornersTest(unittest.TestCase):
    """Template Builder: rows and columns typed, the table's four corners clicked."""

    def test_columns_of_any_width_are_found_between_the_corners(self):
        import flex_grid

        page = Register(shade=40, curl=12.0)
        bottom = TOP + ROWS * PITCH
        corners = [(EDGES[0] + 3, TOP - 2), (EDGES[-1] - 2, page.y_at(TOP, EDGES[-1]) + 3),
                   (EDGES[-1] + 2, page.y_at(bottom, EDGES[-1]) - 2), (EDGES[0] - 3, bottom + 2)]

        found = flex_grid.grid_from_corners(page.image, corners, ROWS, len(EDGES) - 1)

        nodes = found["nodes"]
        self.assertEqual((ROWS + 1, len(EDGES), 2), nodes.shape)
        for k, y in enumerate(page.true_rows()):
            for e, x in enumerate(EDGES):
                self.assertAlmostEqual(x, nodes[k, e, 0], delta=3, msg=f"edge {e}, row line {k}")
                self.assertAlmostEqual(page.y_at(y, x), nodes[k, e, 1], delta=3, msg=f"row line {k}, edge {e}")


    def test_the_layouts_own_columns_are_kept_with_their_gaps(self):
        # The layout reads 4 of the 7 printed columns: the 2nd, 3rd, 5th and 7th.
        page = Register(shade=40, curl=12.0)
        bottom = TOP + ROWS * PITCH
        corners = [[EDGES[1] / WIDTH, TOP / HEIGHT], [EDGES[-1] / WIDTH, page.y_at(TOP, EDGES[-1]) / HEIGHT],
                   [EDGES[-1] / WIDTH, page.y_at(bottom, EDGES[-1]) / HEIGHT], [EDGES[1] / WIDTH, bottom / HEIGHT]]
        kept = [(1, 2), (2, 3), (4, 5), (6, 7)]
        left, right = EDGES[1], EDGES[-1]
        layout = [[(EDGES[a] - left) / (right - left), (EDGES[b] - left) / (right - left)] for a, b in kept]

        grid = lm.corners_grid(page.image, corners, ROWS, len(kept), layout=layout)

        self.assertEqual(len(kept), len(grid["columns"]))
        for column, (a, b) in zip(grid["columns"], kept):
            self.assertAlmostEqual(EDGES[a], column["box"][0] * WIDTH, delta=4)
            self.assertAlmostEqual(EDGES[b], (column["box"][0] + column["box"][2]) * WIDTH, delta=4)
        self.assertEqual(ROWS + 1, len(grid["ruled_ys"]))

    @staticmethod
    def drawn(grid, index, x):
        """Row line `index` at page pixel x, as the builder draws corners_grid's answer."""
        return drawn_row_line({"geometry": {"columns": grid["columns"], "ruled_ys": grid["ruled_ys"]},
                               "fit": {"ruled_tilts": grid["tilts"], "ruled_bends": grid["bends"]},
                               "size": grid["size"]}, index, x)

    def corners(self, page, rows=ROWS):
        bottom = TOP + rows * PITCH
        return [[EDGES[0] / WIDTH, TOP / HEIGHT], [EDGES[-1] / WIDTH, page.y_at(TOP, EDGES[-1]) / HEIGHT],
                [EDGES[-1] / WIDTH, page.y_at(bottom, EDGES[-1]) / HEIGHT], [EDGES[0] / WIDTH, bottom / HEIGHT]]

    def test_the_builder_counts_the_rows_when_none_are_typed(self):
        # As the Align step's "Auto": the sample is ruled for 15 rows, nothing typed.
        page = Register(rows=15, shade=40, curl=10.0)

        grid = lm.builder_corners(page.save(), self.corners(page, rows=15), None, len(EDGES) - 1)

        self.assertTrue(grid["counted"])
        self.assertEqual(16, len(grid["ruled_ys"]))
        typed = lm.builder_corners(page.save(), self.corners(page, rows=15), 15, len(EDGES) - 1)
        self.assertFalse(typed["counted"])

    def test_the_builder_keeps_the_outline_as_clicked(self):
        # The top corners clicked 12 px above the first rule: the grid's first line stays there.
        page = Register(shade=35, curl=12.0)
        corners = self.corners(page)
        for point in corners[:2]:
            point[1] -= 12 / HEIGHT

        grid = lm.builder_corners(page.save(), corners, ROWS, len(EDGES) - 1)

        for x in (EDGES[0] + 5, EDGES[-1] - 5):
            self.assertAlmostEqual(page.y_at(TOP, x) - 12, self.drawn(grid, 0, x), delta=3, msg=f"first line at {x}")
            self.assertAlmostEqual(page.y_at(TOP + ROWS * PITCH, x), self.drawn(grid, ROWS, x), delta=4,
                                   msg=f"last line at {x}")

    def test_the_builder_bends_the_grid_through_dots_on_a_curled_outline(self):
        page = Register(shade=35, curl=3 * PITCH)
        bottom = TOP + ROWS * PITCH
        span = EDGES[-1] - EDGES[0]
        extra = [[(EDGES[0] + share * span) / WIDTH, page.y_at(y, EDGES[0] + share * span) / HEIGHT]
                 for share in (1 / 3, 2 / 3) for y in (TOP, bottom)]

        grid = lm.builder_corners(page.save(), self.corners(page), ROWS, len(EDGES) - 1, edge_points=extra)

        self.assertEqual(ROWS + 1, len(grid["ruled_ys"]))
        for k, y in enumerate(page.true_rows()):
            for x in (EDGES[0] + 30, (EDGES[0] + EDGES[-1]) / 2, EDGES[-1] - 30):
                self.assertAlmostEqual(page.y_at(y, x), self.drawn(grid, k, x), delta=5, msg=f"row line {k} at {x}")

    def test_the_builder_says_when_no_rows_can_be_counted(self):
        blank = Image.new("RGB", (WIDTH, HEIGHT), PAPER)
        path = os.path.join(tempfile.mkdtemp(), "blank.png")
        blank.save(path)
        with self.assertRaisesRegex(ValueError, "type how many rows"):
            lm.builder_corners(path, [[0.1, 0.2], [0.9, 0.2], [0.9, 0.8], [0.1, 0.8]], None, 4)

    def test_the_script_counts_rows_and_takes_dots(self):
        page = Register(shade=40, curl=12.0)
        folder = tempfile.mkdtemp()
        corners_path = os.path.join(folder, "corners.json")
        dots_path = os.path.join(folder, "dots.json")
        with open(corners_path, "w", encoding="utf-8") as handle:
            json.dump(self.corners(page), handle)
        with open(dots_path, "w", encoding="utf-8") as handle:
            json.dump([[(EDGES[0] + EDGES[-1]) / 2 / WIDTH, page.y_at(TOP, (EDGES[0] + EDGES[-1]) / 2) / HEIGHT]],
                      handle)

        code, summary = lm.run_command(["corners", "--page", page.save(), "--corners", corners_path,
                                        "--columns", str(len(EDGES) - 1), "--edge-points", dots_path])

        self.assertEqual(0, code, summary)
        self.assertTrue(summary["counted"])
        self.assertEqual(ROWS + 1, len(summary["ruled_ys"]))


@unittest.skipUnless(HAS_STACK, "needs scipy, scikit-image, shapely and torch (ml/.venv-kraken)")
class SampleGridTest(unittest.TestCase):
    """Template Builder, "Detect from sample": the table bent onto the sample, as Snap to table does."""

    def test_a_curled_sample_has_its_grid_bent_onto_every_rule(self):
        # Curled 40 px at the spine: a straight grid's lines run most of a row off there.
        page = Register(shade=40, curl=40.0)

        found = lm.sample_grid(page.save())

        # The straight suggestion is still there for magnetic lines and a fallback.
        self.assertIn("suggestion", found)
        flex = found["flex"]
        self.assertIsNotNone(flex)
        self.assertEqual(ROWS + 1, len(flex["ruled_ys"]))
        # The columns detect_grid found are the ones bent (this steep a curl hides the
        # last two from it: as before, they are added by hand or with 4 corners).
        self.assertEqual(len(found["suggestion"]["columns"]), len(flex["columns"]))
        right = max(column["box"][0] + column["box"][2] for column in flex["columns"]) * WIDTH
        grid = {**flex, "size": [WIDTH, HEIGHT]}
        for k, y in enumerate(page.true_rows()):
            for x in (EDGES[0] + 30, (EDGES[0] + right) / 2, right - 30):
                self.assertAlmostEqual(page.y_at(y, x), GridFromCornersTest.drawn(grid, k, x), delta=4,
                                       msg=f"row line {k} at {x}")

    def test_blank_paper_has_no_grid_to_bend(self):
        path = os.path.join(tempfile.mkdtemp(), "blank.png")
        Image.new("RGB", (WIDTH, HEIGHT), PAPER).save(path)
        self.assertIsNone(lm.sample_grid(path)["flex"])

    def test_the_script_answers_with_the_bent_grid(self):
        page = Register(shade=40, curl=12.0)
        code, summary = lm.run_command(["grid", "--page", page.save(), "--flex"])
        self.assertEqual(0, code, summary)
        self.assertEqual(ROWS + 1, len(summary["flex"]["ruled_ys"]))
        self.assertEqual(len(EDGES) - 1, len(summary["flex"]["columns"]))
        # Without --flex (the printed lines as a sample opens): no bent grid, no extra time.
        code, plain = lm.run_command(["grid", "--page", page.save()])
        self.assertEqual(0, code, plain)
        self.assertNotIn("flex", plain)
        self.assertIn("horizontal", summary)


@unittest.skipUnless(HAS_STACK, "needs scipy, scikit-image, shapely and torch (ml/.venv-kraken)")
class CornersSnapTest(unittest.TestCase):
    """Align step, "4 corners": the table's corners clicked by hand when Snap cannot find it."""

    def corners(self, page, rows=ROWS, wobble=3):
        """The four corners as a person clicks them: a few pixels off, in any order (page fractions)."""
        bottom = TOP + rows * PITCH
        clicked = [(EDGES[-1] + wobble, page.y_at(bottom, EDGES[-1]) - wobble), (EDGES[0] - wobble, TOP + wobble),
                   (EDGES[0] + wobble, bottom - wobble), (EDGES[-1] - wobble, page.y_at(TOP, EDGES[-1]) + wobble)]
        return [[x / WIDTH, y / HEIGHT] for x, y in clicked]

    def assertOnRules(self, page, snapped, rows=ROWS):
        self.assertEqual(rows + 1, len(snapped["geometry"]["ruled_ys"]))
        for k, y in enumerate(page.true_rows()):
            for x in (EDGES[0] + 30, (EDGES[0] + EDGES[-1]) / 2, EDGES[-1] - 30):
                self.assertAlmostEqual(page.y_at(y, x), drawn_row_line(snapped, k, x), delta=4,
                                       msg=f"row line {k} at x={x}")

    def test_a_faint_curled_table_far_from_its_markers_is_placed_from_the_corners(self):
        page = Register(shade=35, curl=18.0)
        # The markers sit three rows too low, as on a page Snap could not fit.
        layout = page.geometry(dy=3 * PITCH)

        snapped = lm.corners_snap(page.save(), layout, self.corners(page))

        self.assertTrue(snapped["fit"]["fitted"])
        self.assertOnRules(page, snapped)
        # The layout's own columns, by name, on the printed ones.
        columns = sorted(snapped["geometry"]["columns"], key=lambda c: c["box"][0])
        self.assertEqual([f"C{c + 1}" for c in range(len(EDGES) - 1)], [c["name"] for c in columns])
        for column, (a, b) in zip(columns, zip(EDGES, EDGES[1:])):
            self.assertAlmostEqual(a, column["box"][0] * WIDTH, delta=5)
            self.assertAlmostEqual(b, (column["box"][0] + column["box"][2]) * WIDTH, delta=5)

    def test_a_field_above_the_table_moves_with_it(self):
        page = Register()
        layout = page.geometry(dy=2 * PITCH)
        # A header field half a row above the first row line, as the layout has it.
        above = layout["ruled_ys"][0] - 0.5 * PITCH / HEIGHT
        layout["fields"] = [{"name": "Book", "box": [300 / WIDTH, above - 10 / HEIGHT, 200 / WIDTH, 20 / HEIGHT]}]

        snapped = lm.corners_snap(page.save(), layout, self.corners(page))

        field = snapped["geometry"]["fields"][0]
        self.assertEqual("Book", field["name"])
        middle = (field["box"][1] + field["box"][3] / 2) * HEIGHT
        self.assertAlmostEqual(TOP - 0.5 * PITCH, middle, delta=6)

    def test_another_number_of_rows_is_spread_between_the_corners(self):
        # The page is ruled for 15 rows; the layout has 12.
        page = Register(rows=15, curl=10.0)
        layout = Register().geometry()

        snapped = lm.corners_snap(page.save(), layout, self.corners(page, rows=15), rows=15)

        self.assertOnRules(page, snapped, rows=15)
        self.assertEqual(15, snapped["fit"]["rows"]["count"])

    def test_the_outline_clicked_is_the_area_read_even_off_the_rules(self):
        # The top corners clicked 12 px above the first rule: the area to read
        # starts there, and the lines inside stay on their own rules.
        page = Register(shade=35, curl=12.0)
        corners = [[x, y] for x, y in self.corners(page, wobble=0)]
        for point in corners:
            if point[1] * HEIGHT < TOP + PITCH:
                point[1] -= 12 / HEIGHT

        snapped = lm.corners_snap(page.save(), page.geometry(), corners, rows=ROWS)

        for x in (EDGES[0] + 5, EDGES[-1] - 5):
            self.assertAlmostEqual(page.y_at(TOP, x) - 12, drawn_row_line(snapped, 0, x), delta=3)
        for k in range(1, ROWS + 1):
            x = (EDGES[0] + EDGES[-1]) / 2
            self.assertAlmostEqual(page.y_at(TOP + k * PITCH, x), drawn_row_line(snapped, k, x), delta=4,
                                   msg=f"row line {k}")
        # Nothing outside the frame: every column within the outline's sides.
        for column in snapped["geometry"]["columns"]:
            self.assertGreaterEqual(column["box"][0] * WIDTH, EDGES[0] - 3)
            self.assertLessEqual((column["box"][0] + column["box"][2]) * WIDTH, EDGES[-1] + 3)

    def test_without_a_row_count_the_pages_own_rows_are_counted(self):
        # As Snap to table: the page is ruled for 15 rows, the layout has 12, nothing typed.
        page = Register(rows=15, curl=10.0)

        snapped = lm.corners_snap(page.save(), Register().geometry(), self.corners(page, rows=15))

        self.assertOnRules(page, snapped, rows=15)
        self.assertTrue(snapped["fit"]["rows"]["counted"])

    def test_rows_are_counted_between_corners_of_a_page_curled_past_them(self):
        import flex_grid

        # Curled more than a row at the spine (or three rows), short and tall rows alike.
        for rows, pitch, curl in ((20, 31, 40.0), (15, 40, 120.0), (30, 24, 20.0), (5, 60, 10.0)):
            with self.subTest(rows=rows, pitch=pitch, curl=curl):
                page = Register(shade=30, curl=curl, rows=rows, pitch=pitch)
                bottom = TOP + rows * pitch
                corners = np.array([(EDGES[0], TOP), (EDGES[-1], page.y_at(TOP, EDGES[-1])),
                                    (EDGES[-1], page.y_at(bottom, EDGES[-1])), (EDGES[0], bottom)], float)
                self.assertEqual(rows, flex_grid.count_rows(page.image, corners))

    def test_blank_paper_has_no_rows_to_count(self):
        import flex_grid

        blank = Image.new("RGB", (WIDTH, HEIGHT), PAPER)
        corners = np.array([(100, 200), (1300, 200), (1300, 900), (100, 900)], float)
        self.assertIsNone(flex_grid.count_rows(blank, corners))

    def test_corners_too_close_together_are_refused(self):
        page = Register()
        with self.assertRaisesRegex(ValueError, "too close together"):
            lm.corners_snap(page.save(), page.geometry(), [[0.5, 0.5], [0.51, 0.5], [0.51, 0.51], [0.5, 0.51]])

    def test_dots_added_on_a_steeply_curled_outline_bend_the_grid_through_them(self):
        # Curled three rows deep at the spine, where four corners alone leave every
        # row line a row off (53 px): the outline's top and bottom are clicked at a
        # third and two thirds of the way across too.
        page = Register(shade=35, curl=3 * PITCH)
        bottom = TOP + ROWS * PITCH
        span = EDGES[-1] - EDGES[0]
        extra = [(EDGES[0] + share * span, page.y_at(y, EDGES[0] + share * span))
                 for share in (1 / 3, 2 / 3) for y in (TOP, bottom)]

        snapped = lm.corners_snap(page.save(), page.geometry(), self.corners(page, wobble=0),
                                  edge_points=[[x / WIDTH, y / HEIGHT] for x, y in extra])

        self.assertTrue(snapped["fit"]["fitted"])
        self.assertOnRules(page, snapped)

    def test_the_outline_runs_through_its_added_dots_and_keeps_its_corners(self):
        import flex_grid

        corners = np.array([[100.0, 100.0], [900.0, 120.0], [880.0, 700.0], [90.0, 690.0]])
        plain = flex_grid.outline_map(corners)
        # Without dots: the corners' perspective, as before.
        h = flex_grid._homography([(0, 0), (1, 0), (1, 1), (0, 1)], corners)
        for u, v in ((0, 0), (1, 0), (1, 1), (0, 1), (0.3, 0.6)):
            self.assertAlmostEqual(float(flex_grid._apply_homography(h, u, v)[1]), float(plain(u, v)[1]), places=6)

        # A dot pulled 40 px below the top side's middle, one 25 px right of the right side's.
        top_x, top_y = (float(value) for value in plain(0.5, 0.0))
        right_x, right_y = (float(value) for value in plain(1.0, 0.4))
        curved = flex_grid.outline_map(corners, [[top_x, top_y + 40], [right_x + 25, right_y]])
        self.assertAlmostEqual(top_y + 40, float(curved(0.5, 0.0)[1]), delta=0.5)
        self.assertAlmostEqual(right_x + 25, float(curved(1.0, 0.4)[0]), delta=0.5)
        # The corners and the untouched bottom side stay; the middle moves part way.
        for u, v in ((0, 0), (1, 0), (1, 1), (0, 1), (0.5, 1.0)):
            for k in (0, 1):
                self.assertAlmostEqual(float(plain(u, v)[k]), float(curved(u, v)[k]), places=6)
        self.assertGreater(float(curved(0.5, 0.5)[1]), float(plain(0.5, 0.5)[1]) + 10)

    def test_a_page_with_no_columns_asks_how_many(self):
        page = Register()
        with self.assertRaisesRegex(ValueError, "no columns"):
            lm.corners_snap(page.save(), {"columns": [], "ruled_ys": [], "fields": []}, self.corners(page), rows=ROWS)

    def test_a_page_with_no_columns_gets_a_new_grid_inside_the_corners(self):
        # Every field deleted in Align: the corners, rows and columns typed place a new grid.
        page = Register(shade=35, curl=12.0)
        kept = {"name": "Book", "box": [0.1, 0.02, 0.1, 0.02]}

        # The rows counted on the page (nothing typed), the columns typed.
        snapped = lm.corners_snap(page.save(), {"columns": [], "ruled_ys": [], "fields": [kept]},
                                  self.corners(page), columns=len(EDGES) - 1)

        self.assertTrue(snapped["fit"]["fitted"])
        self.assertOnRules(page, snapped)
        columns = sorted(snapped["geometry"]["columns"], key=lambda c: c["box"][0])
        self.assertEqual([f"Column {c + 1}" for c in range(len(EDGES) - 1)], [c["name"] for c in columns])
        for column, (a, b) in zip(columns, zip(EDGES, EDGES[1:])):
            self.assertAlmostEqual(a, column["box"][0] * WIDTH, delta=6)
            self.assertAlmostEqual(b, (column["box"][0] + column["box"][2]) * WIDTH, delta=6)
        # A field placed by hand stays.
        self.assertEqual([kept], snapped["geometry"]["fields"])
        self.assertEqual(len(snapped["fit"]["ruled_tilts"]), ROWS + 1)

    def test_the_script_takes_the_corners(self):
        page = Register(shade=40, curl=12.0)
        folder = tempfile.mkdtemp()
        geometry_path = os.path.join(folder, "geometry.json")
        corners_path = os.path.join(folder, "corners.json")
        with open(geometry_path, "w", encoding="utf-8") as handle:
            json.dump(page.geometry(dy=2 * PITCH), handle)
        with open(corners_path, "w", encoding="utf-8") as handle:
            json.dump(self.corners(page), handle)

        code, summary = lm.run_command(["snap", "--page", page.save(), "--geometry", geometry_path,
                                        "--corners", corners_path, "--rows", str(ROWS)])

        self.assertEqual(0, code, summary)
        self.assertTrue(summary["fit"]["fitted"])
        self.assertOnRules(page, summary)


@unittest.skipUnless(HAS_STACK, "needs scipy, scikit-image, shapely and torch (ml/.venv-kraken)")
class BentRowsScanTest(unittest.TestCase):
    """Scan with OCR reads each row along its line as Align drew it (ruled_paths)."""

    def run_scan(self, page, geometry):
        folder = tempfile.mkdtemp()
        path = os.path.join(folder, "page.png")
        page.image.save(path)
        return lm.process_page(path, geometry, os.path.join(folder, "out"),
                               detector=lambda _image: [dict(line) for line in page.detected])

    def test_writing_under_a_curled_rule_is_read_in_its_own_row_and_cut_along_it(self):
        # Curled down 40 px at the right: more than half a row past a straight line.
        page = Register(curl=40.0, words=True)

        result = self.run_scan(page, page.geometry(curled_paths=True))

        table = [line for line in result["lines"] if line["source"] in (lm.SOURCE_DETECTED, lm.SOURCE_INK)]
        self.assertEqual(ROWS * (len(EDGES) - 1), len(table))
        self.assertTrue(all(not line["flags"] for line in table))
        for line in table:
            column = line["column_index"]
            x = float(np.mean([p[0] for p in line["baseline"]]))
            base = float(np.median([p[1] for p in line["baseline"]]))
            row = min(range(ROWS), key=lambda r: abs(page.y_at(TOP + (r + 1) * PITCH, x) - 0.22 * PITCH - base))
            self.assertEqual(row + 1, line["row"], msg=f"column {column + 1} at x={x:.0f}")
            # The crop keeps to its cell between the two curled lines.
            for px, py in line["polygon"]:
                self.assertGreaterEqual(py, page.y_at(TOP + row * PITCH, px) - 1.5)
                self.assertLessEqual(py, page.y_at(TOP + (row + 1) * PITCH, px) + 1.5)
        # The grid kept with the page reads back bent.
        self.assertTrue(all("path" in rule for rule in result["grid"]["rules"]))

    def test_detect_reads_a_grid_placed_on_the_page_as_it_is(self):
        # Snap to table bent the grid onto a page curled 40 px at the spine; Detect
        # (keep_grid) reads it as Scan does, not refitted straight.
        page = Register(curl=40.0, words=True)
        folder = tempfile.mkdtemp()
        path = os.path.join(folder, "page.png")
        page.image.save(path)
        placed = {**page.geometry(curled_paths=True), "keep_grid": True}

        result = lm.detect_page(path, placed, os.path.join(folder, "out"),
                                detector=lambda _image: [dict(line) for line in page.detected])

        self.assertEqual({"fitted": True, "kept": True}, result["fit"])
        self.assertEqual(0.0, result["deskew"])
        self.assertTrue(result["geometry"]["kept_grid"])
        self.assertEqual(ROWS + 1, len(result["geometry"]["ruled_paths"]))
        self.assertNotIn("keep_grid", result["geometry"])
        table = [line for line in result["lines"] if line["source"] in (lm.SOURCE_DETECTED, lm.SOURCE_INK)]
        self.assertEqual(ROWS * (len(EDGES) - 1), len(table))
        for line in table:
            x = float(np.mean([p[0] for p in line["baseline"]]))
            base = float(np.median([p[1] for p in line["baseline"]]))
            row = min(range(ROWS), key=lambda r: abs(page.y_at(TOP + (r + 1) * PITCH, x) - 0.22 * PITCH - base))
            self.assertEqual(row + 1, line["row"], msg=f"column {line['column_index'] + 1} at x={x:.0f}")
        with open(os.path.join(folder, "out", "lines.json"), encoding="utf-8") as handle:
            self.assertTrue(json.load(handle)["fit"]["kept"])

    def cut_off(self, result):
        """Table crops that stop above their own writing's baseline (the writing cut off)."""
        return sum(1 for line in result["lines"]
                   if line["source"] == lm.SOURCE_DETECTED and line["baseline"]
                   and max(py for _, py in line["polygon"]) < max(p[1] for p in line["baseline"]) - 1)

    def test_the_same_page_read_on_straight_lines_cuts_the_writing_at_its_curled_end(self):
        # Why the bends are sent: each crop keeps to its cell as drawn (CLIP_TO_DRAWN_GRID),
        # and a straight row line runs through the writing where the page curls down.
        page = Register(curl=40.0, words=True)

        self.assertGreater(self.cut_off(self.run_scan(page, page.geometry())), 0)
        self.assertEqual(0, self.cut_off(self.run_scan(page, page.geometry(curled_paths=True))))


@unittest.skipUnless(HAS_STACK, "needs scipy, scikit-image, shapely and torch (ml/.venv-kraken)")
class DrawnColumnEdgesTest(unittest.TestCase):
    """A square moved sideways on a row line moves that column edge there (column_edges):
    the scan reads the edge as drawn and cuts the cells along it."""

    SHIFT_FROM = 6   # row lines 7.. have the C3/C4 edge at 600 instead of 560
    NEW_EDGE = 600

    def edges_geometry(self, page):
        geometry = page.geometry()
        path = [[(560 if k <= self.SHIFT_FROM else self.NEW_EDGE) / WIDTH, (TOP + k * PITCH) / HEIGHT]
                for k in range(ROWS + 1)]
        # C3's right edge and C4's left edge are the one square, so they get the same points.
        geometry["column_edges"] = [[None, path if c == 2 else None] if c != 3 else [path, None]
                                    for c in range(len(EDGES) - 1)]
        return geometry

    def test_the_edge_becomes_a_path_rule_and_the_cell_runs_along_it(self):
        from shapely.geometry import Polygon

        page = Register(words=True)
        columns, _, _ = lm._page_geometry(self.edges_geometry(page), WIDTH, HEIGHT)
        lm._use_drawn_edges(columns)

        right_of_c3 = columns[2]["right_rule"]
        self.assertIsInstance(right_of_c3, lm.PathRule)
        self.assertAlmostEqual(560, right_of_c3.at(TOP + 2 * PITCH), delta=0.5)
        self.assertAlmostEqual(self.NEW_EDGE, right_of_c3.at(TOP + 9 * PITCH), delta=0.5)
        # Edges nobody moved are not drawn ones: the page's printed rules decide those.
        self.assertNotIn("drawn_right", columns[1])

        # A wide outline across the cell is cut to it: row 9 (1-based), column C4, edge at 600.
        top, bottom = TOP + 8 * PITCH, TOP + 9 * PITCH
        shape = Polygon([(500, top), (700, top), (700, bottom), (500, bottom)])
        cell = lm._clip_to_drawn_cell(shape, columns[3]["drawn_left"], 680.0, float(top), float(bottom))
        self.assertAlmostEqual(self.NEW_EDGE, min(x for x, _ in cell), delta=1.0)
        self.assertAlmostEqual(680, max(x for x, _ in cell), delta=1.0)

    def test_a_slanting_edge_cuts_the_cell_on_a_slant(self):
        from shapely.geometry import Polygon

        left = lm.PathRule([0.0, 100.0], [100.0, 120.0], True)    # leans 20 px right over 100 px down
        shape = Polygon([(0, 0), (400, 0), (400, 100), (0, 100)])
        cell = lm._clip_to_drawn_cell(shape, left, 300.0, 0.0, 100.0)
        self.assertAlmostEqual(100, min(x for x, y in cell if y < 2), delta=1.5)
        self.assertAlmostEqual(120, min(x for x, y in cell if y > 98), delta=1.5)
        self.assertAlmostEqual(300, max(x for x, _ in cell), delta=1.0)

    def run_scan(self, page, geometry):
        folder = tempfile.mkdtemp()
        path = os.path.join(folder, "page.png")
        page.image.save(path)
        return lm.process_page(path, geometry, os.path.join(folder, "out"),
                               detector=lambda _image: [dict(line) for line in page.detected])

    def test_writing_right_of_a_moved_edge_is_cut_there_and_rows_above_are_untouched(self):
        page = Register(words=True)

        result = self.run_scan(page, self.edges_geometry(page))

        c4 = [line for line in result["lines"] if line.get("column_index") == 3 and line["polygon"]]
        below = [line for line in c4 if line["row"] >= self.SHIFT_FROM + 3]
        above = [line for line in c4 if line["row"] <= self.SHIFT_FROM - 1]
        self.assertTrue(below and above)
        for line in below:
            self.assertGreaterEqual(min(x for x, _ in line["polygon"]), self.NEW_EDGE - 1.5)
        # Where nothing moved, the writing starts where it always did (its box begins at 560 + 14 - 2).
        self.assertTrue(all(min(x for x, _ in line["polygon"]) < 585 for line in above))
        # The grid kept with the page holds the edge as drawn.
        c4_rule = result["grid"]["columns"][3]["left"]
        self.assertIn("path", c4_rule)


if __name__ == "__main__":
    unittest.main()
