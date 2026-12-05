#!/usr/bin/env python3
"""Dopasowuje czasy transkrypcji z YouTube do plików mp3 podcastu (offset + skala).

Dla każdego nauczania z filmem i nagraniem cloudfront wycina trzy okna po ~60 s
(początek, środek, koniec), transkrybuje je lokalnie (faster-whisper, CPU)
i dopasowuje tekst do zdań transkrypcji. Wynik: t_audio = skala * t_yt + offset,
zapis w user/data/transkrypcje/audio-sync.json (bez zmiany plików transkrypcji).
"""
from __future__ import annotations

import argparse
import json
import math
import os
import re
import subprocess
import sys
import tempfile
import time
import unicodedata
from datetime import datetime, timezone
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
TR_DIR = ROOT / "user/data/transkrypcje"
OUT = TR_DIR / "audio-sync.json"
DEFAULT_ITEMS = Path("/workspace/schpulawska/mokotow-grav/tools/audio-sync-work/items.json")
WORK = Path("/workspace/schpulawska/mokotow-grav/tools/audio-sync-work")
FFMPEG = "ffmpeg"
FFPROBE = "ffprobe"


def norm(s: str) -> list[str]:
    s = s.lower()
    s = unicodedata.normalize("NFKC", s)
    tr = str.maketrans("ąćęłńóśźż", "acelnoszz")
    s = s.translate(tr)
    s = re.sub(r"[^\w\s]+", " ", s, flags=re.UNICODE)
    return [w for w in s.split() if w]


def load_json(path: Path, default):
    if not path.is_file():
        return default
    try:
        return json.loads(path.read_text(encoding="utf-8"))
    except Exception:
        return default


def save_json(path: Path, data) -> None:
    tmp = path.with_suffix(path.suffix + ".tmp")
    tmp.write_text(json.dumps(data, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
    tmp.replace(path)


def probe_duration(url: str, timeout: int = 90) -> float:
    r = subprocess.run(
        [FFPROBE, "-v", "error", "-show_entries", "format=duration", "-of", "default=nk=1:nw=1", url],
        capture_output=True, text=True, timeout=timeout,
    )
    if r.returncode != 0:
        raise RuntimeError((r.stderr or r.stdout or "ffprobe").strip()[:240])
    d = float((r.stdout or "").strip())
    if not math.isfinite(d) or d < 10:
        raise RuntimeError(f"dziwna długość: {d}")
    return d


def http_len(url: str, timeout: int = 30) -> int:
    r = subprocess.run(
        ["curl", "-sSI", "--max-time", str(timeout), url],
        capture_output=True, text=True, timeout=timeout + 5,
    )
    if r.returncode != 0:
        raise RuntimeError("nie udało się odczytać długości pliku")
    for line in (r.stdout or "").splitlines():
        if line.lower().startswith("content-length:"):
            return int(line.split(":", 1)[1].strip())
    raise RuntimeError("brak Content-Length")


def http_range(url: str, a: int, b: int, dest: Path, timeout: int = 40) -> None:
    dest.parent.mkdir(parents=True, exist_ok=True)
    last = "pusty zakres HTTP"
    for attempt in range(3):
        r = subprocess.run(
            ["curl", "-sS", "-L", "--max-time", str(timeout), "-r", f"{a}-{b}", "-o", str(dest), url],
            capture_output=True, text=True, timeout=timeout + 5,
        )
        if r.returncode == 0 and dest.is_file() and dest.stat().st_size >= 500:
            # jeśli dostaliśmy prawie całą prośbę (albo typowy limit ~2 MB nas uciął), uznaj gdy jest dość na 10 s dźwięku
            if dest.stat().st_size >= min(b - a, 80_000):
                return
        last = (r.stderr or f"za mało bajtów ({dest.stat().st_size if dest.is_file() else 0})").strip()[:200]
    raise RuntimeError(last)


def cut_window(url: str, start: float, dur: float, dest: Path, timeout: int = 120,
               total_dur: float | None = None, content_len: int | None = None) -> None:
    """Wycina okno przez HTTP Range (pełne pobranie mp3 z tej sieci często się urywa)."""
    dest.parent.mkdir(parents=True, exist_ok=True)
    if total_dur and total_dur > 1 and content_len and content_len > 10000:
        bps = content_len / total_dur
        pad = 3.0
        a = max(0, int((start - pad) * bps) - 65536)
        b = min(content_len - 1, int((start + dur + pad) * bps) + 65536)
        part = dest.with_suffix(dest.suffix + ".part")
        http_range(url, a, b, part, timeout=min(timeout, 60))
        ss = 0.0 if a == 0 else pad
        r = subprocess.run(
            [FFMPEG, "-hide_banner", "-loglevel", "error", "-nostdin", "-y",
             "-ss", f"{ss:.3f}", "-t", f"{dur:.3f}", "-i", str(part),
             "-ac", "1", "-ar", "16000", "-vn", str(dest)],
            capture_output=True, text=True, timeout=timeout,
        )
        try:
            part.unlink(missing_ok=True)
        except Exception:
            pass
        if r.returncode != 0 or not dest.is_file() or dest.stat().st_size < 1000:
            raise RuntimeError((r.stderr or r.stdout or "ffmpeg").strip()[:240] or "pusty wycinek")
        return
    r = subprocess.run(
        [FFMPEG, "-hide_banner", "-loglevel", "error", "-nostdin", "-y",
         "-ss", f"{start:.3f}", "-t", f"{dur:.3f}", "-i", url,
         "-ac", "1", "-ar", "16000", "-vn", str(dest)],
        capture_output=True, text=True, timeout=timeout,
    )
    if r.returncode != 0 or not dest.is_file() or dest.stat().st_size < 1000:
        raise RuntimeError((r.stderr or r.stdout or "ffmpeg").strip()[:240] or "pusty wycinek")


def transcript_words(path: Path) -> tuple[list[tuple[str, float]], float]:
    d = json.loads(path.read_text(encoding="utf-8"))
    stream: list[tuple[str, float]] = []
    for para in d.get("akapity") or []:
        for row in para:
            if not row:
                continue
            t = float(row[0])
            for w in norm(str(row[1])):
                stream.append((w, t))
    return stream, float(d.get("wideo_dlugosc") or d.get("dlugosc") or 0)


def load_wav16(path: Path):
    """Wczytaj mono 16 kHz WAV do float32 (omijamy PyAV – niezgodne z faster-whisper 1.2.1)."""
    import numpy as np
    import wave
    with wave.open(str(path), "rb") as w:
        if w.getnchannels() != 1 or w.getframerate() != 16000 or w.getsampwidth() != 2:
            raise RuntimeError(f"nieoczekiwany WAV: ch={w.getnchannels()} hz={w.getframerate()} sw={w.getsampwidth()}")
        raw = w.readframes(w.getnframes())
    return np.frombuffer(raw, dtype=np.int16).astype(np.float32) / 32768.0


def asr_words(model, wav: Path, t0: float) -> list[tuple[str, float]]:
    segments, _info = model.transcribe(
        load_wav16(wav), language="pl", beam_size=1, vad_filter=True,
        word_timestamps=True, condition_on_previous_text=False,
    )
    stream: list[tuple[str, float]] = []
    for seg in segments:
        words = getattr(seg, "words", None) or []
        if words:
            for w in words:
                for tok in norm(getattr(w, "word", "") or ""):
                    stream.append((tok, t0 + float(w.start)))
        else:
            toks = norm(seg.text or "")
            if not toks:
                continue
            dur = max(0.05, float(seg.end) - float(seg.start))
            for i, tok in enumerate(toks):
                stream.append((tok, t0 + float(seg.start) + dur * i / len(toks)))
    return stream


def ratio(a: list[str], b: list[str]) -> float:
    if not a or not b or len(a) != len(b):
        n = min(len(a), len(b))
        if not n:
            return 0.0
        a, b = a[:n], b[:n]
    same = sum(1 for x, y in zip(a, b) if x == y)
    # lekkie dopuszczenie 1-literowej pomyłki
    near = 0
    for x, y in zip(a, b):
        if x == y:
            continue
        if abs(len(x) - len(y)) <= 1 and (x[:3] == y[:3] if min(len(x), len(y)) >= 3 else False):
            near += 0.5
    return (same + near) / len(a)


def collect_pairs(asr: list[tuple[str, float]], yt: list[tuple[str, float]], n: int = 6, min_r: float = 0.72):
    pairs = []
    if len(asr) < n or len(yt) < n:
        return pairs
    yt_w = [w for w, _ in yt]
    # indeks pierwszej litery + długość, żeby nie skanować wszystkiego za każdym razem
    buckets: dict[str, list[int]] = {}
    for j, w in enumerate(yt_w):
        buckets.setdefault(w[:2] if len(w) >= 2 else w, []).append(j)
    for i in range(0, len(asr) - n + 1, 3):
        needle = [w for w, _ in asr[i : i + n]]
        if sum(1 for w in needle if len(w) >= 4) < 3:
            continue
        key = needle[0][:2] if len(needle[0]) >= 2 else needle[0]
        cands = buckets.get(key, [])
        # też pobliskie klucze (literówki na początku) – pomijamy, za rzadkie
        best = (0.0, -1)
        for j in cands:
            if j + n > len(yt_w):
                continue
            r = ratio(needle, yt_w[j : j + n])
            if r > best[0]:
                best = (r, j)
        # gdy kubełek pusty / słaby, spróbuj co 4. słowo (rzadziej)
        if best[0] < min_r:
            for j in range(0, len(yt_w) - n + 1, 4):
                # szybki odrzut: co najmniej 2 identyczne tokeny
                hay = yt_w[j : j + n]
                if sum(1 for a, b in zip(needle, hay) if a == b) < 2:
                    continue
                r = ratio(needle, hay)
                if r > best[0]:
                    best = (r, j)
        if best[0] >= min_r and best[1] >= 0:
            pairs.append((yt[best[1]][1], asr[i][1], best[0]))
    return pairs


def fit(pairs: list[tuple[float, float, float]]):
    """audio = skala * yt + offset. Zwraca (offset, skala, rmse, n) albo None."""
    if len(pairs) < 3:
        if len(pairs) >= 2:
            offs = [a - y for y, a, _ in pairs]
            off = sum(offs) / len(offs)
            res = [a - (y + off) for y, a, _ in pairs]
            rmse = math.sqrt(sum(r * r for r in res) / len(res))
            return off, 1.0, rmse, len(pairs)
        return None
    # prima: skala=1, offset = mediana (audio - yt)
    diffs = sorted(a - y for y, a, _ in pairs)
    med = diffs[len(diffs) // 2]
    pts = [(y, a) for y, a, _ in pairs if abs((a - y) - med) <= 8 or abs((a - y) - med) <= 0.08 * max(30, abs(med) + 1)]
    if len(pts) < 3:
        pts = [(y, a) for y, a, _ in pairs]

    def lstsq(pts_):
        # [yt, 1] * [skala, offset] = audio
        n = len(pts_)
        sxx = sum(y * y for y, _ in pts_)
        sx = sum(y for y, _ in pts_)
        sy = sum(a for _, a in pts_)
        sxy = sum(y * a for y, a in pts_)
        det = sxx * n - sx * sx
        if abs(det) < 1e-6:
            return 1.0, (sy - sx) / n if n else 0.0
        scale = (sxy * n - sx * sy) / det
        offset = (sxx * sy - sx * sxy) / det
        return scale, offset

    scale, offset = lstsq(pts)
    res = [a - (scale * y + offset) for y, a in pts]
    # usuń odchylenia
    if res:
        mad = sorted(abs(r) for r in res)[len(res) // 2] or 1.0
        keep = [p for p, r in zip(pts, res) if abs(r) <= max(4.0, 3 * mad)]
        if len(keep) >= 3:
            pts = keep
            scale, offset = lstsq(pts)
            res = [a - (scale * y + offset) for y, a in pts]
    rmse = math.sqrt(sum(r * r for r in res) / len(res)) if res else 99.0
    if scale < 0.85 or scale > 1.15:
        # prawdopodobnie zły fit – zostań przy skali 1 i medianie offsetu
        offs = sorted(a - y for y, a in pts)
        offset = offs[len(offs) // 2]
        scale = 1.0
        res = [a - (y + offset) for y, a in pts]
        rmse = math.sqrt(sum(r * r for r in res) / len(res)) if res else 99.0
    if rmse > 6 or len(pts) < 3:
        return None
    return offset, scale, rmse, len(pts)


def windows_for(dur: float, width: float = 30.0):
    w = min(width, max(20.0, dur / 3))
    starts = [0.0]
    mid = max(0.0, dur / 2 - w / 2)
    end = max(0.0, dur - w)
    for s in (mid, end):
        if all(abs(s - x) >= w * 0.4 for x in starts):
            starts.append(s)
    return [(s, min(w, max(1.0, dur - s))) for s in starts]


def main() -> int:
    ap = argparse.ArgumentParser()
    ap.add_argument("--items", type=Path, default=DEFAULT_ITEMS)
    ap.add_argument("--model", default="tiny")
    ap.add_argument("--limit", type=int, default=0)
    ap.add_argument("--only", default="")
    ap.add_argument("--force", action="store_true")
    ap.add_argument("--retry-failed", action="store_true")
    args = ap.parse_args()

    items = load_json(args.items, [])
    if not items:
        print("brak listy nagrań", file=sys.stderr)
        return 2
    only = {x.strip() for x in args.only.split(",") if x.strip()}
    if only:
        items = [it for it in items if it.get("video") in only]
    sync = load_json(OUT, {})
    if not isinstance(sync, dict):
        sync = {}

    todo = []
    for it in items:
        v = it.get("video") or ""
        tr = TR_DIR / f"{v}.pl.json"
        if not v or not tr.is_file():
            continue
        prev = sync.get(v)
        if not args.force and isinstance(prev, dict):
            if "audio_offset" in prev and "audio_skala" in prev and not prev.get("blad"):
                continue
            if prev.get("blad") and not args.retry_failed:
                continue
        todo.append(it)
    if args.limit:
        todo = todo[: args.limit]
    print(f"do zrobienia: {len(todo)} (pominięte już zapisane: {len(items) - len(todo) if not only else 'n/d'})", flush=True)
    if not todo:
        return 0

    # import dopiero tutaj, żeby --help działało bez venv
    venv_py = Path("/workspace/schpulawska/whisper-venv/bin/python")
    if sys.executable != str(venv_py) and venv_py.is_file():
        os.execv(str(venv_py), [str(venv_py), str(Path(__file__).resolve()), *sys.argv[1:]])

    from faster_whisper import WhisperModel

    print(f"ładuję model {args.model}…", flush=True)
    model = WhisperModel(args.model, device="cpu", compute_type="int8", cpu_threads=max(1, min(4, os.cpu_count() or 2)))
    WORK.mkdir(parents=True, exist_ok=True)

    ok = fail = 0
    t0all = time.time()
    for i, it in enumerate(todo, 1):
        v = it["video"]
        url = it["audio"]
        title = it.get("title") or v
        t_item = time.time()
        try:
            yt_words, vdur = transcript_words(TR_DIR / f"{v}.pl.json")
            if len(yt_words) < 30:
                raise RuntimeError("za krótka transkrypcja")
            adur = probe_duration(url)
            try:
                clen = http_len(url)
            except Exception:
                clen = None
            pairs = []
            okno_n = {}
            names = ["start", "srodek", "koniec"]
            for k, (st, wd) in enumerate(windows_for(adur)):
                wav = WORK / f"{v}-{k}.wav"
                try:
                    cut_window(url, st, wd, wav, total_dur=adur, content_len=clen)
                    aw = asr_words(model, wav, st)
                    got = collect_pairs(aw, yt_words)
                    okno_n[names[k] if k < 3 else f"o{k}"] = len(got)
                    pairs.extend(got)
                finally:
                    try:
                        wav.unlink(missing_ok=True)
                    except Exception:
                        pass
            # unikalne (zaokrąglone) pary
            uniq = {}
            for y, a, r in pairs:
                key = (round(y, 1), round(a, 1))
                if key not in uniq or r > uniq[key][2]:
                    uniq[key] = (y, a, r)
            pairs = list(uniq.values())
            fitted = fit(pairs)
            if not fitted:
                raise RuntimeError(f"za mało pewnych dopasowań ({len(pairs)})")
            offset, scale, rmse, nfit = fitted
            rec = {
                "audio_offset": round(offset, 3),
                "audio_skala": round(scale, 5),
                "audio_dlugosc": round(adur, 3),
                "wideo_dlugosc": round(vdur, 3),
                "pary": nfit,
                "rmse": round(rmse, 3),
                "model": args.model,
                "okna": okno_n,
                "gdy": datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ"),
            }
            sync[v] = rec
            ok += 1
            print(
                f"[{i}/{len(todo)}] OK {v}  offset={offset:+.2f}s  skala={scale:.4f}  rmse={rmse:.2f}s  "
                f"pary={nfit}  {title[:60]}  ({time.time()-t_item:.0f}s)",
                flush=True,
            )
        except subprocess.TimeoutExpired:
            fail += 1
            sync[v] = {"blad": "timeout", "gdy": datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")}
            print(f"[{i}/{len(todo)}] BŁĄD {v} timeout  {title[:60]}", flush=True)
        except Exception as e:
            fail += 1
            sync[v] = {"blad": str(e)[:300], "gdy": datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")}
            print(f"[{i}/{len(todo)}] BŁĄD {v} {e}  {title[:60]}", flush=True)
        if i % 1 == 0:
            save_json(OUT, sync)
    save_json(OUT, sync)
    print(f"koniec: ok={ok} błędów={fail} łącznie w pliku={sum(1 for x in sync.values() if 'audio_offset' in x)}  czas={time.time()-t0all:.0f}s", flush=True)
    return 0 if ok or not fail else 1


if __name__ == "__main__":
    raise SystemExit(main())
