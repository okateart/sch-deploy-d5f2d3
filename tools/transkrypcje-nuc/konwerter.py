"""Zamiana napisów YouTube (json3) albo segmentów Whisper na format transkrypcji strony.

Format pliku user/data/transkrypcje/<idFilmu>.pl.json:
  {"v", "jezyk": "pl", "zrodlo", "automatyczna": true, "dlugosc", "wideo_dlugosc",
   "akapity": [[[sekunda, "zdanie"], ...], ...]}

Podział na zdania i akapity jest ten sam, którego użyto dla GH2IYnIf39U.pl.json:
zdanie kończy się na . ? ! … ; nowy akapit po co najmniej 6 zdaniach albo gdy od początku
akapitu minęło co najmniej 40 s.
"""
from __future__ import annotations

import json
import re

ZRODLO_YT = "YouTube – napisy automatyczne"
ZRODLO_WHISPER = "Whisper – transkrypcja automatyczna"

_KONIEC_ZDANIA = re.compile(r'[.?!…]["”’)]?$')


def slowa_z_json3(dane: dict) -> list[tuple[float, str]]:
    """Lista (sekunda, słowo) z napisów YouTube w formacie json3."""
    slowa: list[tuple[float, str]] = []
    for e in dane.get("events", []):
        if "segs" not in e or e.get("aAppend"):
            continue
        for s in e["segs"]:
            t = s.get("utf8", "")
            if not t.strip():
                continue
            slowa.append(((e.get("tStartMs", 0) + s.get("tOffsetMs", 0)) / 1000.0, t.strip()))
    return slowa


def slowa_z_whisper(segmenty) -> list[tuple[float, str]]:
    """Lista (sekunda, słowo) z segmentów faster-whisper (najlepiej z word_timestamps=True)."""
    slowa: list[tuple[float, str]] = []
    for seg in segmenty:
        slowa_seg = getattr(seg, "words", None)
        if slowa_seg:
            for w in slowa_seg:
                if w.word and w.word.strip():
                    slowa.append((float(w.start), w.word.strip()))
        else:
            tekst = (seg.text or "").strip()
            if not tekst:
                continue
            czesci = tekst.split()
            dl = max(0.0, float(seg.end) - float(seg.start))
            for i, c in enumerate(czesci):
                slowa.append((float(seg.start) + dl * i / max(1, len(czesci)), c))
    return slowa


def zdania(slowa: list[tuple[float, str]]) -> list[list]:
    wynik: list[list] = []
    biezace: list[str] = []
    start = None
    for t, w in slowa:
        if start is None:
            start = t
        biezace.append(w)
        if _KONIEC_ZDANIA.search(w):
            wynik.append([round(start, 1), " ".join(biezace)])
            biezace, start = [], None
    if biezace:
        wynik.append([round(start, 1), " ".join(biezace)])
    return wynik


def akapity(lista_zdan: list[list]) -> list[list]:
    wynik: list[list] = []
    p: list[list] = []
    for z in lista_zdan:
        if p and (len(p) >= 6 or z[0] - p[0][0] >= 40):
            wynik.append(p)
            p = []
        p.append(z)
    if p:
        wynik.append(p)
    return wynik


def zbuduj(vid: str, slowa: list[tuple[float, str]], dlugosc_wideo: float, zrodlo: str) -> dict:
    dl = float(dlugosc_wideo or 0)
    return {
        "v": vid,
        "jezyk": "pl",
        "zrodlo": zrodlo,
        "automatyczna": True,
        "dlugosc": dl,
        "wideo_dlugosc": dl,
        "akapity": akapity(zdania(slowa)),
    }


def zapisz(dane: dict, sciezka: str) -> None:
    with open(sciezka, "w", encoding="utf-8") as f:
        json.dump(dane, f, ensure_ascii=False, separators=(",", ":"))


def liczba_zdan(dane: dict) -> int:
    return sum(len(a) for a in dane.get("akapity", []))
