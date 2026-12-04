#!/usr/bin/env python3
"""Minimal TRMNL transform runner for LaraPaper's HTTP transform provider.

Runs plugins' data-shaping scripts (TRMNL "serverless" transforms) in Python or Node:
  GET  /manifest -> {"language_capabilities": ["python", "node"]}
  POST /run      {"language", "code", "input", "timeout"} -> {"output": ...}

Each run is a fresh subprocess. Only meant for this GitHub Actions job (listens on localhost).
"""
import json
import os
import subprocess
import sys
import tempfile
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

PY_HARNESS = r'''
import json, sys, types, asyncio, inspect
code = open(sys.argv[1], encoding="utf-8").read()
data = json.load(sys.stdin)
mod = types.ModuleType("transform")
exec(compile(code, "transform.py", "exec"), mod.__dict__)
fn = getattr(mod, "run", None) or getattr(mod, "transform", None)
if fn is None:
    raise SystemExit("transform script defines no run() or transform()")
out = fn(data)
if inspect.isawaitable(out):
    out = asyncio.run(out)
sys.stdout.write("\n__TRMNL_OUTPUT__" + json.dumps(out, default=str))
'''

NODE_HARNESS = r'''
const fs = require("fs");
let code = fs.readFileSync(process.argv[2], "utf8");
code = code.replace(/^([ \t]*)export\s+default\s+/gm, "$1module.exports.default = ")
           .replace(/^([ \t]*)export\s+(?=(?:async\s+)?function\b|const\b|let\b|var\b|class\b)/gm, "$1");
const wrapped = code + "\n;module.exports.__fn = (typeof run === 'function' ? run : (typeof transform === 'function' ? transform : module.exports.default));";
const m = { exports: {} };
new Function("module", "exports", "require", wrapped)(m, m.exports, require);
const input = JSON.parse(fs.readFileSync(0, "utf8"));
Promise.resolve(m.exports.__fn(input)).then((out) => {
  process.stdout.write("\n__TRMNL_OUTPUT__" + JSON.stringify(out));
}).catch((e) => { console.error(String(e && e.stack || e)); process.exit(1); });
'''


def execute(language, code, data, timeout):
    suffix = ".py" if language == "python" else ".js"
    with tempfile.TemporaryDirectory() as d:
        script = os.path.join(d, "transform" + suffix)
        harness = os.path.join(d, "harness" + suffix)
        open(script, "w", encoding="utf-8").write(code)
        open(harness, "w", encoding="utf-8").write(PY_HARNESS if language == "python" else NODE_HARNESS)
        cmd = [sys.executable, harness, script] if language == "python" else ["node", harness, script]
        p = subprocess.run(cmd, input=json.dumps(data), capture_output=True, text=True, timeout=timeout, cwd=d)
        marker = p.stdout.rfind("__TRMNL_OUTPUT__")
        if p.returncode != 0 or marker < 0:
            raise RuntimeError((p.stderr or p.stdout or "transform failed").strip()[-800:])
        return json.loads(p.stdout[marker + len("__TRMNL_OUTPUT__"):])


class Handler(BaseHTTPRequestHandler):
    def _send(self, code, obj):
        body = json.dumps(obj).encode()
        self.send_response(code)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def do_GET(self):
        if self.path.rstrip("/") == "/manifest":
            self._send(200, {"language_capabilities": ["python", "node"]})
        else:
            self._send(404, {"error": "not found"})

    def do_POST(self):
        if self.path.rstrip("/") != "/run":
            return self._send(404, {"error": "not found"})
        try:
            req = json.loads(self.rfile.read(int(self.headers.get("Content-Length", "0"))))
            language = req.get("language")
            if language not in ("python", "node"):
                return self._send(400, {"error": f"unsupported language {language}"})
            timeout = max(5, int(req.get("timeout") or 20))
            out = execute(language, req.get("code", ""), req.get("input", {}), timeout)
            if not isinstance(out, (dict, list)):
                return self._send(422, {"error": "transform must return an object or array"})
            self._send(200, {"output": out})
        except subprocess.TimeoutExpired:
            self._send(504, {"error": "transform timed out"})
        except Exception as e:  # noqa: BLE001
            sys.stderr.write(f"transform error: {e}\n")
            self._send(422, {"error": str(e)[:800]})

    def log_message(self, *args):
        pass


if __name__ == "__main__":
    port = int(os.environ.get("TRANSFORM_PORT", "8787"))
    ThreadingHTTPServer(("127.0.0.1", port), Handler).serve_forever()
