"""Check a small, documented hook contract without executing the hook."""
import argparse
import json
import re
from pathlib import Path

COMMON = {"hook_event_name", "session_id", "cwd"}
TOOL = {"tool_name", "tool_input", "tool_use_id"}
PROFILES = {
    "codex": {
        "SessionStart": {"source"},
        "PreToolUse": TOOL | {"turn_id"},
        "PostToolUse": TOOL | {"turn_id", "tool_response"},
    },
    "claude": {
        "SessionStart": {"source"},
        "PreToolUse": TOOL,
        "PostToolUse": TOOL | {"tool_response"},
        "PostToolUseFailure": TOOL | {"error"},
    },
}
STRINGS = COMMON | {"tool_name", "tool_use_id", "source", "turn_id", "error"}


def unique(pairs):
    result = dict(pairs)
    if len(pairs) != len(result):
        raise ValueError
    return result


def reject(_):
    raise ValueError


def load(path):
    with Path(path).open("rb") as stream:
        raw = stream.read(262145)
    if len(raw) > 262144:
        raise ValueError
    data = json.loads(raw.decode("utf-8"), object_pairs_hook=unique, parse_constant=reject)
    if not isinstance(data, dict):
        raise ValueError
    return data


def identifier(name):
    return isinstance(name, str) and re.fullmatch(r"[a-zA-Z_][a-zA-Z_0-9]{0,79}", name)


def check(spec, sample=None):
    hosts, event, required = spec["hosts"], spec["event"], spec["required"]
    success = spec.get("success_only", False)
    if (spec.keys() - {"hosts", "event", "required", "success_only"}
            or not isinstance(hosts, list) or not hosts or len(hosts) > len(PROFILES)
            or not all(h in PROFILES for h in hosts) or len(set(hosts)) != len(hosts)
            or not identifier(event) or not isinstance(success, bool)
            or (success and event != "PostToolUse")
            or not isinstance(required, list) or len(required) > 64
            or not all(identifier(x) for x in required) or len(set(required)) != len(required)):
        raise ValueError
    issues = []
    for host in sorted(hosts):
        if event not in PROFILES[host]:
            reason = ("unsupported_event" if host == "codex" and event == "PostToolUseFailure"
                      else "unknown_event")
            issues.append({"host": host, "reason": reason})
            continue
        allowed = COMMON | PROFILES[host][event]
        for index, name in enumerate(required):
            if name not in allowed:
                issues.append({"host": host, "reason": "unverified_field", "index": index})
        if success and host == "claude":
            issues.append({"host": host, "reason": "managed_failure_also_fires"})
        if success and host == "codex":
            issues.append({"host": host, "reason": "bash_nonzero_also_fires"})
    if sample is not None:
        if sample.get("hook_event_name") != event:
            issues.append({"reason": "sample_event_mismatch"})
        for index, key in enumerate(required):
            if key not in sample:
                issues.append({"reason": "sample_missing", "index": index})
            elif ((key in STRINGS and not isinstance(sample[key], str))
                  or (key == "tool_input" and "claude" in hosts and not isinstance(sample[key], dict))):
                issues.append({"reason": "sample_type", "index": index})
    if any(i["reason"] not in {"unknown_event", "unverified_field"} for i in issues):
        return 1, issues
    return (3 if issues else 0), issues


def main():
    parser = argparse.ArgumentParser(description=__doc__, allow_abbrev=False)
    parser.add_argument("contract")
    parser.add_argument("--sample")
    args = parser.parse_args()
    try:
        code, issues = check(load(args.contract), load(args.sample) if args.sample is not None else None)
    except (OSError, ValueError, TypeError, KeyError, RecursionError, OverflowError):
        code, issues = 2, [{"reason": "invalid_input"}]
    print(json.dumps({"profile": 1, "result": ["pass", "mismatch", "invalid", "unknown"][code],
                      "issues": issues}, sort_keys=True))
    return code


if __name__ == "__main__":
    raise SystemExit(main())
