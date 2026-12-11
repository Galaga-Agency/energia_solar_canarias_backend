# TEST-BATCHES.md — how tests are run on this computer

## Tests run in batches — never a whole suite at once

- **Never run a test suite all at once.** Not `npx vitest run`, not `npm test`, not the whole
  Playwright suite. Run it in batches: a few test files or one folder per command, one worker
  (`--maxWorkers=1`), low priority (`nice -n 15`), one batch after the other.
- **No headless browsers, screenshot loops or background servers on your own initiative**: only
  when Thomas asks for that case. Delete screenshots as soon as they have been looked at.
- **Check the machine first** (`uptime`, `df -h`). High load or a nearly full disk: edits and
  typecheck only, and say what is unverified.
- Thomas, 10 Dec 2026: a full unit run plus background browsers froze his Mac. "never run a
  test suite all at once. run it in batches". Applies to sub-agents too: put it in their brief.
