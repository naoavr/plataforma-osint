#!/usr/bin/env python3
"""
IDD Recon — runner do Holehe (GPL-3.0) para o worker PHP.

Corre os módulos do Holehe para um email e escreve um JSON por linha no stdout:
  {"type":"start","total":N}
  {"type":"result","name":...,"domain":...,"category":...,"method":...,"exists":bool,"rateLimit":bool,...}
  {"type":"done"}

Uso:
  python3 holehe_runner.py email@exemplo.pt [--timeout 10] [--concurrency 20]
                           [--no-password-recovery] [--skip m1,m2] [--proxy URL] [--list]
"""
import argparse
import json
import sys
import time

import httpx
import trio
from holehe.core import import_submodules, get_functions

# módulos que usam recuperação de password (o próprio Holehe exclui-os com -NP)
PASSWORD_RECOVERY = {"adobe", "mail_ru", "odnoklassniki", "samsung"}


def emit(obj):
    sys.stdout.write(json.dumps(obj, ensure_ascii=False, default=str) + "\n")
    sys.stdout.flush()


def load_modules(no_pr: bool, skip=frozenset()):
    modules = import_submodules("holehe.modules")
    out = []
    for fn in get_functions(modules):
        name = fn.__name__
        parts = fn.__module__.split(".")
        category = parts[2] if len(parts) > 3 else "other"
        if no_pr and name in PASSWORD_RECOVERY:
            continue
        if name in skip:  # módulos desativados na plataforma: nem sequer são executados
            continue
        out.append((fn, name, category))
    return out


async def run(email, timeout, concurrency, no_pr, proxy, skip):
    mods = load_modules(no_pr, skip)
    emit({"type": "start", "total": len(mods)})
    limiter = trio.CapacityLimiter(max(1, concurrency))
    kwargs = {"timeout": timeout}
    if proxy:
        kwargs["proxy"] = proxy

    async with httpx.AsyncClient(**kwargs) as client:

        async def one(fn, name, category):
            async with limiter:
                out = []
                t0 = time.monotonic()
                err = None
                with trio.move_on_after(timeout * 3) as cs:
                    try:
                        await fn(email, client, out)
                    except Exception as e:  # módulo partido / site mudou
                        err = f"{type(e).__name__}: {str(e)[:150]}"
                ms = int((time.monotonic() - t0) * 1000)
                if cs.cancelled_caught:
                    err = "Timeout"
                if not out:
                    out = [{"name": name, "domain": None, "exists": False, "rateLimit": True,
                            "error": err or "Sem resposta do módulo"}]
                for r in out:
                    r.setdefault("name", name)
                    r["category"] = category
                    r["ms"] = ms
                    if err and "error" not in r:
                        r["error"] = err
                    emit({"type": "result", **r})

        async with trio.open_nursery() as nursery:
            for fn, name, category in mods:
                nursery.start_soon(one, fn, name, category)
    emit({"type": "done"})


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("email", nargs="?")
    ap.add_argument("--timeout", type=float, default=10)
    ap.add_argument("--concurrency", type=int, default=20)
    ap.add_argument("--no-password-recovery", action="store_true")
    ap.add_argument("--proxy", default="")
    ap.add_argument("--skip", default="", help="módulos a não executar, separados por vírgula")
    ap.add_argument("--list", action="store_true", help="lista os módulos e sai")
    a = ap.parse_args()

    if a.list:
        emit({"type": "modules", "modules": [{"name": n, "category": c} for _, n, c in load_modules(a.no_password_recovery)]})
        return
    if not a.email or "@" not in a.email:
        emit({"type": "error", "message": "Email inválido"})
        sys.exit(2)
    try:
        skip = frozenset(x.strip() for x in a.skip.split(",") if x.strip())
        trio.run(run, a.email, a.timeout, a.concurrency, a.no_password_recovery, a.proxy, skip)
    except Exception as e:
        emit({"type": "error", "message": f"{type(e).__name__}: {e}"})
        sys.exit(1)


if __name__ == "__main__":
    main()
