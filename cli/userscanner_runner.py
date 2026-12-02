#!/usr/bin/env python3
"""
IDD Recon — runner do user-scanner (MIT, github.com/kaifcodec/user-scanner) para o worker PHP.

Corre os módulos de email do user-scanner e escreve um JSON por linha no stdout, no mesmo
formato do holehe_runner.py:
  {"type":"start","total":N}
  {"type":"result","name":"us:github","site":"Github","category":"dev","exists":bool,"rateLimit":bool,...}
  {"type":"done"}

Os módulos «loud» (que podem enviar um email ao dono do endereço, ex.: recuperação de password)
NUNCA são executados.

Uso:
  python3 userscanner_runner.py [--timeout 15] [--concurrency 20] [--nsfw] [--skip us:a,us:b]
                                [--proxy URL] [--list] -- email@exemplo.pt
"""
import argparse
import asyncio
import inspect
import json
import sys
import time

from user_scanner.core.helpers import (
    get_scan_func, get_site_name, is_loud, load_categories, load_modules,
    set_global_timeout, set_proxy_manager,
)
from user_scanner.core.result import Status

PREFIX = "us:"


def emit(obj):
    sys.stdout.write(json.dumps(obj, ensure_ascii=False, default=str) + "\n")
    sys.stdout.flush()


def modules(nsfw: bool, skip=frozenset()):
    out = []
    for cat, path in sorted(load_categories(True, not nsfw).items()):
        for m in load_modules(path):
            stem = m.__name__.split(".")[-1].lower()
            site = get_site_name(m)
            if is_loud(site, is_email=True):
                continue  # pode notificar o alvo: nunca corre
            name = PREFIX + stem
            if name in skip or not get_scan_func(m):
                continue
            out.append((m, name, site, cat))
    return out


async def run(email, timeout, concurrency, nsfw, skip):
    mods = modules(nsfw, skip)
    emit({"type": "start", "total": len(mods)})
    sem = asyncio.Semaphore(max(1, concurrency))

    async def one(m, name, site, cat):
        async with sem:
            t0 = time.monotonic()
            func = get_scan_func(m)
            try:
                kwargs = {}
                if "allow_loud" in inspect.signature(func).parameters:
                    kwargs["allow_loud"] = False
                if inspect.iscoroutinefunction(func):
                    res = await asyncio.wait_for(func(email, **kwargs), timeout=timeout + 10)
                else:
                    res = await asyncio.wait_for(asyncio.to_thread(func, email, **kwargs), timeout=timeout + 10)
                status = res.status
                reason = res.get_reason() if hasattr(res, "get_reason") else str(res.reason or "")
                extra = res.extra if isinstance(getattr(res, "extra", None), dict) else {}
                media = res.media if isinstance(getattr(res, "media", None), dict) else {}
                url = getattr(res, "url", None)
            except asyncio.TimeoutError:
                status, reason, extra, media, url = Status.ERROR, "Timeout", {}, {}, None
            except Exception as e:  # módulo partido / site mudou
                status, reason, extra, media, url = Status.ERROR, f"{type(e).__name__}: {str(e)[:150]}", {}, {}, None
            if status == Status.SKIPPED:
                return
            r = {
                "type": "result", "name": name, "site": site, "category": cat,
                "domain": None, "url": url,
                "exists": status == Status.TAKEN,
                "rateLimit": status == Status.ERROR,
                "ms": int((time.monotonic() - t0) * 1000),
            }
            if status == Status.ERROR:
                r["error"] = reason or "Erro"
            if extra:
                r["others"] = extra
            if media.get("avatar"):
                r["avatar"] = media["avatar"]
            emit(r)

    await asyncio.gather(*(one(*x) for x in mods))
    emit({"type": "done"})


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("email", nargs="?")
    ap.add_argument("--timeout", type=float, default=15)
    ap.add_argument("--concurrency", type=int, default=20)
    ap.add_argument("--nsfw", action="store_true")
    ap.add_argument("--skip", default="")
    ap.add_argument("--proxy", default="")
    ap.add_argument("--list", action="store_true")
    a = ap.parse_args()

    if a.list:
        emit({"type": "modules", "modules": [{"name": n, "site": s, "category": c} for _, n, s, c in modules(True)]})
        return
    if not a.email or "@" not in a.email:
        emit({"type": "error", "message": "Email inválido"})
        sys.exit(2)
    set_global_timeout(a.timeout)
    if a.proxy:
        set_proxy_manager(proxies=[a.proxy])
    skip = frozenset(x.strip() for x in a.skip.split(",") if x.strip())
    try:
        asyncio.run(run(a.email, a.timeout, a.concurrency, a.nsfw, skip))
    except Exception as e:
        emit({"type": "error", "message": f"{type(e).__name__}: {e}"})
        sys.exit(1)


if __name__ == "__main__":
    main()
