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


if __name__ == "__main__":
    unittest.main()
