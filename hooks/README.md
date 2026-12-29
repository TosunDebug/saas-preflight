# Hook contract preflight

[ Türkçe ](README.tr.md)

From the repository root with Python 3.10 or later, run

```sh
python hooks/hook_check.py hooks/example.json --sample hooks/sample.json
python -m unittest discover -s hooks/tests
```

Declare one event, the target hosts and the top-level fields your code needs. Use a synthetic sample to catch a missing or mistyped field. A zero-based issue index points into `required`. Input files are UTF-8 JSON objects up to 256 KiB each. Commands in payloads are never run. Output omits input values. Keep real transcripts private.

Profile 1 covers a subset of SessionStart, PreToolUse and PostToolUse on both clients, plus PostToolUseFailure on Claude Code. Add `"success_only": true` for PostToolUse to flag a portability issue. Codex also sends the event after a nonzero Bash exit. Managed Claude Code hooks can also run on some failed calls in the main conversation. Check the tool result before recording success. Claude tool success does not promise business success.

Exit 0 means the declared fields fit this subset. Exit 1 indicates a mismatch, 2 invalid input, and 3 an unverified field or event. A mismatch takes precedence over unknowns. This check cannot establish event delivery, nested tool-specific schemas, host versions or whether a model saw a message. See the [Codex](https://developers.openai.com/codex/hooks/) and [Claude Code](https://code.claude.com/docs/en/hooks) hook references.
