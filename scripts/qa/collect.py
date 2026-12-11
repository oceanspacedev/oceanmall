#!/usr/bin/env python3
"""Collect every lane's scenarios and defects into the hub's two registers.

    scripts/qa/collect.py [lanes-dir]

Reads <lanes-dir>/*/docs/production-readiness/lanes/<lane>/{scenarios,defects}.tsv
(default lanes-dir: ../oceanmall-qa-lanes next to this checkout) and rewrites
docs/production-readiness/scenarios.tsv and lane-defects.tsv. It prints the
counts per lane and every launch-critical scenario that is not PASS, and exits 1
when a row carries a status outside PASS, FAIL, BLOCKED, NOT TESTED.
"""

import csv
import sys
from collections import Counter
from pathlib import Path

HUB = Path(__file__).resolve().parents[2]
LANES = Path(sys.argv[1]) if len(sys.argv) > 1 else HUB.parent / "oceanmall-qa-lanes"
OUT = HUB / "docs" / "production-readiness"
STATUSES = ("PASS", "FAIL", "BLOCKED", "NOT TESTED")


def rows(path):
    with path.open(newline="", encoding="utf-8") as handle:
        for row in csv.DictReader(handle, delimiter="\t", quoting=csv.QUOTE_NONE, restkey="_extra"):
            # A row with more cells than the header lands in "_extra" as a list.
            yield {
                (key or "").strip(): (" ".join(value) if isinstance(value, list) else (value or "")).strip()
                for key, value in row.items()
            }


def write(path, header, records):
    with path.open("w", newline="", encoding="utf-8") as handle:
        writer = csv.writer(handle, delimiter="\t", quoting=csv.QUOTE_NONE, escapechar="\\", lineterminator="\n")
        writer.writerow(header)
        for record in records:
            writer.writerow([record.get(column, "").replace("\t", " ") for column in header])


scenarios, defects, invalid = [], [], []

for folder in sorted(LANES.glob("*/docs/production-readiness/lanes/*")):
    lane = folder.name.upper()
    worktree = folder.parents[3]

    # A review checkout is a copy of a lane branch: counting it would double the lane.
    if worktree.name.startswith("review-"):
        continue

    if (folder / "scenarios.tsv").is_file():
        for row in rows(folder / "scenarios.tsv"):
            if not row.get("id"):
                continue
            row["lane"] = lane
            row["source"] = str(worktree)
            scenarios.append(row)
            if row.get("status") not in STATUSES:
                invalid.append(f"{row['id']}: status '{row.get('status')}'")

    if (folder / "defects.tsv").is_file():
        for row in rows(folder / "defects.tsv"):
            if not row.get("id"):
                continue
            row["lane"] = lane
            row["source"] = str(worktree)
            defects.append(row)



def owned(rows_):
    """One row per id. After lanes merge each other a lane folder exists in several
    worktrees: keep the copy from the worktree named after the lane."""
    best = {}
    for row in rows_:
        key = (row["lane"], row["id"])
        owner = Path(row["source"]).name.lower().startswith(row["lane"].lower() + "-")
        if key not in best or (owner and not best[key][0]):
            best[key] = (owner, row)
    return [row for _, row in best.values()]


scenarios, defects = owned(scenarios), owned(defects)

write(OUT / "scenarios.tsv", ["lane", "id", "critical", "title", "roles", "status", "evidence", "notes", "source"], scenarios)
write(OUT / "lane-defects.tsv", ["lane", "id", "severity", "status", "area", "title", "fix", "regression_test", "scenario", "source"], defects)

by_lane = {}
for row in scenarios:
    by_lane.setdefault(row["lane"], Counter())[row.get("status") or "(empty)"] += 1

for lane, counts in sorted(by_lane.items()):
    print(lane, " ".join(f"{status}={counts[status]}" for status in sorted(counts)))

total = Counter(row.get("status") or "(empty)" for row in scenarios)
print("ALL", " ".join(f"{status}={total[status]}" for status in sorted(total)), f"scenarios={len(scenarios)}")

open_critical = [row for row in scenarios if row.get("critical", "").lower() == "yes" and row.get("status") != "PASS"]
print(f"launch-critical not PASS: {len(open_critical)}")
for row in open_critical:
    if row.get("status") in ("FAIL", "BLOCKED"):
        print(f"  {row['id']} {row['status']}: {row.get('title', '')[:90]}")

severity = Counter((row.get("severity", "").lower() or "(none)", row.get("status", "").lower() or "(none)") for row in defects)
print("lane defects:", " ".join(f"{sev}/{state}={count}" for (sev, state), count in sorted(severity.items())), f"total={len(defects)}")

if invalid:
    print("invalid status values:")
    for line in invalid:
        print(" ", line)
    sys.exit(1)
