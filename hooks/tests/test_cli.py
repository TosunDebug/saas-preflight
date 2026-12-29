import json
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[1]
SPEC = json.loads((ROOT / "example.json").read_text())
SAMPLE = json.loads((ROOT / "sample.json").read_text())


class ContractTest(unittest.TestCase):
    def run_cli(self, contract, status, sample=None):
        with tempfile.TemporaryDirectory() as tmp:
            args = [sys.executable, "-B", str(ROOT / "hook_check.py"), "spec"]
            if sample is not None:
                args.extend(["--sample", "payload"])
            for name, value in [("spec", contract), ("payload", sample)]:
                path = Path(tmp, name)
                path.write_bytes(value if isinstance(value, bytes) else json.dumps(value).encode())
            run = subprocess.run(args, cwd=tmp, capture_output=True, timeout=10)
            self.assertEqual(run.stderr, b"")
            self.assertEqual(run.returncode, status)
            self.assertNotIn(b"PRIVATE", run.stdout)
            self.assertFalse(Path(tmp, "unexpected").exists())
            result = json.loads(run.stdout)
            self.assertEqual(result["result"], ["pass", "mismatch", "invalid", "unknown"][status])
            return result["issues"]

    def test_common_fields(self):
        self.run_cli(SPEC, 0, dict(SAMPLE, tool_input={"command": "echo PRIVATE > unexpected"}))
        self.run_cli(dict(SPEC, event="SessionStart", required=["source"]), 0)
        self.run_cli(dict(SPEC, event="PreToolUse", required=["tool_use_id"]), 0)

    def test_nonzero(self):
        self.assertEqual(self.run_cli(dict(SPEC, success_only=True), 1),
                         [{"host": "claude", "reason": "managed_failure_also_fires"},
                          {"host": "codex", "reason": "bash_nonzero_also_fires"}])
        self.run_cli(dict(SPEC, hosts=["codex"]), 0, dict(SAMPLE, tool_input=None))

    def test_failure(self):
        spec = dict(SPEC, event="PostToolUseFailure", required=["error", "tool_use_id"])
        self.run_cli(spec, 1)
        self.run_cli(dict(spec, hosts=["claude"]), 0)

    def test_unknown(self):
        self.run_cli(dict(SPEC, event="FutureHook"), 3)
        self.run_cli(dict(SPEC, required=["turn_id"]), 3)
        self.run_cli(dict(SPEC, required=["PRIVATE"]), 3)

    def test_missing_or_mistyped(self):
        self.run_cli(SPEC, 1, {})
        self.run_cli(SPEC, 1, dict(SAMPLE, tool_input="PRIVATE"))
        self.run_cli(SPEC, 1, dict(SAMPLE, hook_event_name="PreToolUse"))
        self.run_cli(SPEC, 1, {"hook_event_name": "PostToolUse"})

    def test_invalid(self):
        for data in [b'{"event":"PRIVATE","event":"PreToolUse"}', b" "*262145,
                     b"\xff", b'{"bad":NaN}', [], {}, dict(SPEC, success_only=1),
                     dict(SPEC, hosts=[{}]), dict(SPEC, required=["cwd", "cwd"]),
                     dict(SPEC, command="PRIVATE"), dict(SPEC, required=["tool_input.path"])]:
            self.run_cli(data, 2)
        self.run_cli(SPEC, 2, b'{"tool_input":{"a":0,"a":1}}')
