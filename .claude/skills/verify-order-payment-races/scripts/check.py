"""Model-check OceanMall's order payment races against the code as it is now.

    python3 .claude/skills/verify-order-payment-races/scripts/check.py [--mutants] [--out DIR]

1. Fetches TLC (tla2tools.jar 1.7.4, sha256 pinned) into ~/.cache/oceanmall-formal
   unless OCEANMALL_TLC_JAR names a copy; needs Java 11 or later on PATH.
2. Reads anchors.tsv: each guard of the model is on only while its code is
   still there, so deleting a guard in the code switches it off in the model.
3. Runs TLC on model/OrderPaymentRaces.tla for each provider (payment_api,
   qrisly, manual); a broken rule prints its shortest counterexample as steps.
4. --mutants instead applies one row of mutants.tsv at a time (a guard
   switched off, or Name=TRUE) and checks that the rule named there breaks:
   proof the rules can fail, and the open finding under StrictTiming.

Exit 0: every rule holds (or, with --mutants, every mutant is caught).
Exit 1: a rule broke, an anchor is missing, or a mutant was not caught.
Exit 2: TLC or Java could not run.
"""

from __future__ import annotations

import argparse
import hashlib
import os
import re
import shutil
import subprocess
import sys
import tempfile
import urllib.request
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path

HERE = Path(__file__).resolve().parent
SKILL = HERE.parent
REPO = SKILL.parents[2]
MODEL = SKILL / "model" / "OrderPaymentRaces.tla"

TLC_VERSION = "1.7.4"
TLC_URL = f"https://github.com/tlaplus/tlaplus/releases/download/v{TLC_VERSION}/tla2tools.jar"
TLC_SHA256 = "936a262061c914694dfd669a543be24573c45d5aa0ff20a8b96b23d01e050e88"

PROVIDERS = ["payment_api", "qrisly", "manual"]
CANCELLERS = '{"expiry", "staff"}'
PARALLEL = 3  # TLC processes at once, each with at most 2 GB of heap
RULES = [
    "OrderPaidFiresOnce",
    "CancelledOrderNeverPaid",
    "RefundedOrderNeverRepaid",
    "ExpiryNeverCancelsPaid",
    "ExpiryOnlyWhileAwaitingPayment",
    "EveryCaptureAccounted",
    "NoChargeForClosedOrder",
    "OnePayableCharge",
    "StockReleasedOnce",
    "CancelledGoodsNeverShip",
    "WithdrawnStockComesBack",
    "StockBackOnlyWhenCancelled",
    "NoBookingLeftBehind",
    "BookingWithdrawnOnce",
    "ParcelSaysWhoHoldsIt",
    "CouponReleasedOnce",
    "PaidOrderKeepsCoupon",
]
SENTENCES = {
    "OrderPaidFiresOnce": "OrderPaid fires once per order (one fulfilment, one invoice, one paid mail).",
    "CancelledOrderNeverPaid": "A cancelled or voided order is never marked paid.",
    "RefundedOrderNeverRepaid": "A partially or fully refunded order is never marked paid again.",
    "ExpiryNeverCancelsPaid": "The expiry never cancels an order that was paid meanwhile.",
    "ExpiryOnlyWhileAwaitingPayment": "At the locked write expiry can cancel only a new order with pending payment.",
    "EveryCaptureAccounted": "Every paid charge Komerce acknowledged is the order's capture or a payment dispute.",
    "NoChargeForClosedOrder": "No replacement charge is opened or published for a cancelled, voided or fully refunded order.",
    "OnePayableCharge": "The customer never holds two charges of one order that can both be paid.",
    "StockReleasedOnce": "Reserved stock goes back to the warehouse at most once.",
    "CancelledGoodsNeverShip": "Once a cancel has played out, the courier never collects a cancelled order.",
    "WithdrawnStockComesBack": "Once a cancel has played out, a cancelled order's parcel no courier carries has its stock back.",
    "StockBackOnlyWhenCancelled": "Reserved stock goes back only for a cancelled order, never while it stays open.",
    "NoBookingLeftBehind": "Once a cancel has played out, Komerce holds no live booking of the cancelled order's parcel.",
    "BookingWithdrawnOnce": "Komerce is asked to withdraw one booking at most once.",
    "ParcelSaysWhoHoldsIt": "A parcel reads as cancelled when its booking was withdrawn, never while Komerce holds one.",
    "CouponReleasedOnce": "An unpaid cancelled order gives its coupon use back at most once.",
    "PaidOrderKeepsCoupon": "A paid order keeps its coupon use, cancelled or not.",
}


def die(message: str, code: int = 2) -> None:
    print(message, file=sys.stderr)
    sys.exit(code)


def tlc_jar() -> Path:
    named = os.environ.get("OCEANMALL_TLC_JAR")
    jar = Path(named) if named else Path.home() / ".cache" / "oceanmall-formal" / f"tla2tools-{TLC_VERSION}.jar"
    if not jar.exists():
        if named:
            die(f"OCEANMALL_TLC_JAR={named} does not exist")
        jar.parent.mkdir(parents=True, exist_ok=True)
        print(f"downloading TLC {TLC_VERSION} to {jar}")
        part = jar.with_suffix(".part")
        with urllib.request.urlopen(TLC_URL, timeout=120) as response, part.open("wb") as out:
            shutil.copyfileobj(response, out)
        part.rename(jar)
    digest = hashlib.sha256(jar.read_bytes()).hexdigest()
    if digest != TLC_SHA256:
        die(f"{jar} has sha256 {digest}, expected {TLC_SHA256}: delete it and rerun")
    if shutil.which("java") is None:
        die("java is not on PATH (TLC needs Java 11 or later)")
    return jar


def read_tsv(name: str) -> list[list[str]]:
    rows = []
    for line in (HERE / name).read_text().splitlines():
        if line.strip() and not line.startswith("#"):
            rows.append(line.split("\t"))
    return rows


def guards_from_code() -> tuple[dict[str, bool], list[str]]:
    guards: dict[str, bool] = {}
    missing = []
    for guard, rel, pattern in read_tsv("anchors.tsv"):
        path = REPO / rel
        found = path.exists() and re.search(pattern, path.read_text(), re.S) is not None
        guards[guard] = guards.get(guard, True) and found
        if not found:
            missing.append(f"{guard}: {rel} no longer matches {pattern}")
    return guards, missing


def write_config(path: Path, provider: str, guards: dict[str, bool], rules: list[str]) -> None:
    guards = {"StrictTiming": False, **guards}
    constants = "\n".join(f"    {name} = {'TRUE' if on else 'FALSE'}" for name, on in sorted(guards.items()))
    invariants = "\n".join(f"    {rule}" for rule in ["TypeOK", *rules])
    path.write_text(
        "SPECIFICATION Spec\nCONSTANTS\n"
        f'    Provider = "{provider}"\n    Cancellers = {CANCELLERS}\n{constants}\n'
        f"INVARIANTS\n{invariants}\n"
    )


def run_tlc(jar: Path, workdir: Path, config: Path) -> str:
    with tempfile.TemporaryDirectory() as meta:
        result = subprocess.run(
            [
                "java", "-Xmx2g", "-XX:+UseSerialGC",
                # TLC unpacks its standard modules here; processes sharing it overwrite each other's.
                f"-Djava.io.tmpdir={meta}",
                # The default fingerprint set of TLC 1.7.4 can throw "Division by zero"
                # after a finished search on this model; the off-heap set does not.
                "-Dtlc2.tool.fp.FPSet.impl=tlc2.tool.fp.OffHeapDiskFPSet",
                "-cp", str(jar), "tlc2.TLC", "-workers", "1", "-metadir", meta,
                "-config", config.name, MODEL.name,
            ],
            cwd=workdir, capture_output=True, text=True,
        )
    output = result.stdout + result.stderr
    if "is violated" not in output and "No error has been found" not in output:
        die(f"TLC did not finish on {config}:\n{output[-3000:]}")
    return output


def check(jar: Path, out: Path, provider: str, guards: dict[str, bool], rules: list[str] = RULES, quiet: bool = False) -> list[str]:
    """Run the rules; return those that broke, printing each counterexample."""
    workdir = out / provider
    workdir.mkdir(parents=True, exist_ok=True)
    shutil.copy(MODEL, workdir / MODEL.name)
    config = workdir / "all.cfg"
    write_config(config, provider, guards, rules)
    output = run_tlc(jar, workdir, config)
    (workdir / "all.out").write_text(output)
    if "No error has been found" in output:
        states = re.search(r"(?m)^[\d,]+ states generated, ([\d,]+) distinct states found, 0 states left on queue\.", output)
        if not quiet:
            print(f"  {provider}: all {len(rules)} rules hold ({states.group(1) if states else '?'} distinct states)")
        return []

    # One run per rule, so each broken rule gets its own shortest counterexample.
    broken = []
    for rule in rules:
        rule_config = workdir / f"{rule}.cfg"
        write_config(rule_config, provider, guards, [rule])
        rule_output = run_tlc(jar, workdir, rule_config)
        (workdir / f"{rule}.out").write_text(rule_output)
        if "is violated" in rule_output:
            if f"Invariant {rule} is violated" not in rule_output:
                die(f"Unexpected invariant failure (not {rule}); see {workdir / (rule + '.out')}", 1)
            broken.append(rule)
            if not quiet:
                print(f"  {provider}: BROKEN {rule}: {SENTENCES[rule]}")
                print(f"    spec {workdir / MODEL.name}, config {rule_config}, TLC output {workdir / (rule + '.out')}")
                for line in plain_trace(rule_output):
                    print(f"    {line}")
    return broken


def plain_trace(output: str) -> list[str]:
    sys.dont_write_bytecode = True
    sys.path.insert(0, str(HERE))
    from steps import explain  # noqa: PLC0415

    return explain(output)


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("--mutants", action="store_true", help="prove each rule can fail")
    parser.add_argument("--out", type=Path, help="keep specs, configs and TLC output here (default: a temp dir)")
    args = parser.parse_args()

    jar = tlc_jar()
    out = args.out or Path(tempfile.mkdtemp(prefix="oceanmall-payment-races-"))
    out.mkdir(parents=True, exist_ok=True)
    guards, missing = guards_from_code()

    print("guards read from the code:")
    for name, on in sorted(guards.items()):
        print(f"  {'on ' if on else 'OFF'} {name}")
    for line in missing:
        print(f"  missing anchor: {line}")

    if args.mutants:
        failed = False
        rows = read_tsv("mutants.tsv")

        def breaks(row: list[str]) -> list[str]:
            name, overrides, provider, rule, _ = row
            mutant = dict(guards)
            for override in overrides.split(","):
                setting, _, value = override.partition("=")
                mutant[setting] = value == "TRUE"
            return check(jar, out / f"mutant-{name}", provider, mutant, rules=[rule], quiet=True)

        with ThreadPoolExecutor(PARALLEL) as pool:
            results = list(pool.map(breaks, rows))
        for (name, _, _, rule, meaning), broken in zip(rows, results):
            caught = rule in broken
            failed |= not caught
            print(f"{'caught' if caught else 'MISSED'} {name}: {meaning} -> {rule if caught else 'no rule broke: ' + ', '.join(broken)}")
        print(f"TLC output: {out}")
        sys.exit(1 if failed or missing else 0)

    print("rules:")
    with ThreadPoolExecutor(PARALLEL) as pool:
        broken_any = any(list(pool.map(lambda provider: check(jar, out, provider, {**guards, "StrictTiming": True}), PROVIDERS)))
    print(f"TLC output: {out}")
    sys.exit(1 if broken_any or missing else 0)


if __name__ == "__main__":
    main()
