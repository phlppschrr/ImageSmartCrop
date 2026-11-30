#!/usr/bin/env python3
"""
Measure real Linux execution metrics for the compiled `smartcrop` binary:
- Binary file size
- End-to-end runtime & peak RSS of `smartcrop analyze` (process start + decode + model init + inference)
- End-to-end runtime & peak RSS of `smartcrop crop` (metadata JSON -> crop rect)
- CLI output validation across multiple aspect ratios and Minimal/Maximal modes
"""

import json
import os
import resource
import subprocess
import sys
import tempfile
import time

BIN = sys.argv[1] if len(sys.argv) > 1 else "rust/target/x86_64-unknown-linux-musl/release/smartcrop"

if not os.path.isfile(BIN):
    print(f"Binary not found: {BIN}", file=sys.stderr)
    sys.exit(1)

size_bytes = os.path.getsize(BIN)
print(f"Binary path : {BIN}")
print(f"Binary size : {size_bytes:,} bytes ({size_bytes / (1024 * 1024):.2f} MiB)")

with tempfile.TemporaryDirectory(prefix="smartcrop_bench_") as tmp:
    img_path = os.path.join(tmp, "sample_2400x1600.jpg")
    meta_path = os.path.join(tmp, "sample.crop.json")

    # Generate a realistic 2400x1600 JPEG using PHP GD (which is installed in the environment).
    php_gen = f"""
    $gd = imagecreatetruecolor(2400, 1600);
    imagefilledrectangle($gd, 0, 0, 2399, 580, imagecolorallocate($gd, 125, 175, 225));
    imagefilledrectangle($gd, 0, 581, 2399, 1599, imagecolorallocate($gd, 68, 92, 62));
    imagefilledrectangle($gd, 1550, 360, 2050, 1220, imagecolorallocate($gd, 235, 70, 50));
    imagefilledellipse($gd, 1800, 540, 260, 320, imagecolorallocate($gd, 240, 200, 170));
    imagejpeg($gd, {json.dumps(img_path)}, 90);
    imagedestroy($gd);
    """
    subprocess.run(["php", "-r", php_gen], check=True)

    # Measure `smartcrop analyze` (cold CLI invocation)
    t0 = time.perf_counter()
    res_a = subprocess.run([BIN, "analyze", img_path], capture_output=True, text=True, check=True)
    analyze_ms = (time.perf_counter() - t0) * 1000.0
    ru_after_analyze = resource.getrusage(resource.RUSAGE_CHILDREN).ru_maxrss

    with open(meta_path, "w", encoding="utf-8") as f:
        f.write(res_a.stdout)
    meta_bytes = os.path.getsize(meta_path)
    meta_obj = json.loads(res_a.stdout)
    print(f"Analyze (2400x1600 JPEG): {analyze_ms:.1f} ms | metadata JSON: {meta_bytes:,} bytes | version: {meta_obj.get('v')}")
    if "saliency" in meta_obj:
        print(f"Saliency grid           : {meta_obj['saliency']['w']}x{meta_obj['saliency']['h']}")

    # Measure `smartcrop crop` across 4 aspect ratios x 2 modes
    crop_times = []
    for ratio in ["16:9", "4:3", "1:1", "9:16"]:
        for mode in ["minimal", "maximal"]:
            t1 = time.perf_counter()
            res_c = subprocess.run(
                [BIN, "crop", meta_path, "--width", "2400", "--height", "1600", "--ratio", ratio, "--mode", mode],
                capture_output=True,
                text=True,
                check=True,
            )
            dt = (time.perf_counter() - t1) * 1000.0
            crop_times.append(dt)
            rect = json.loads(res_c.stdout)
            print(f"  crop {ratio:>4} ({mode:>7}): {dt:5.1f} ms -> {rect}")

    avg_crop = sum(crop_times) / len(crop_times)
    print(f"Crop avg (from metadata): {avg_crop:.1f} ms (min {min(crop_times):.1f} ms, max {max(crop_times):.1f} ms)")
    print(f"Peak child RSS (Linux KB): {ru_after_analyze:,} KB ({ru_after_analyze / 1024.0:.1f} MiB)")
