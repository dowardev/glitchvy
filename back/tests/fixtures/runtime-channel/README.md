<!--
SPDX-FileCopyrightText: 2026 DowarDev
SPDX-License-Identifier: AGPL-3.0-only
-->

# The captures of the runtime channel

These files are the payloads that the writer of the backend produces
(`back/bootstrap/env-runtime.php`). They live in the package of the writer,
because the writer owns the protocol of the file: a capture that drifts away
from it is a second implementation of the same protocol.

The frontend reads the publication of the backend and never writes it, so
its tests read these captures instead of writing the file by hand. The test
of the backend (`back/tests/Unit/DevRuntimeTest.php`) pins their shape
against the writer, so a capture cannot drift away from the publication it
stands for.

| Capture | What it stands for |
|---|---|
| `live/` | a publication of a server that is running: the readers honor it |
| `stale/` | a publication of a server that died: the readers ignore it |
| `invalid-port/` | a publication whose port is not a port: the readers ignore it |
| `without-mode/` | a publication without a mode: the readers ignore it |

The `live` capture names the process `1` (the init of the system), which is
alive in every POSIX system, so the readers of both sides honor it in every
run. The `stale` capture names a process that cannot exist, so it is always
ignored.

A capture is written by the writer of the backend, never by hand:

```bash
php -r 'require "back/bootstrap/env-runtime.php";
glitchvy_runtime_write("back/tests/fixtures/runtime-channel/live/backend.json", [
    "mode" => "development",
    "port" => 8321,
    "pid" => 1,
    "startedAt" => "2026-12-07T00:00:00+00:00",
]);'
```
