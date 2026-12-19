Headless Chromium 159.0.8154.6 on Linux, 100 synthetic files of 1666667 bytes, simulated upload link 200 MB/s shared by 2 files, 3 runs. No network. Not phone results.
Median (min–max) across runs.

| Budget | Attempted writes (MB) | Peak kept (MB) | Peak staged, counter (MB) | Peak usage rise (MB) | Usage after cleanup (MB) | First upload starts (ms) | First file kept (ms) | Last file kept (ms) | Frame stalls > 50 ms | Longest frame (ms) | Timer late, max (ms) | All uploaded (s) |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| off | 0.0 | 0.0 | 0.0 | 0.0 | 0.0 | 48 (45–57) | n/a | n/a | 0 (0–1) | 33 (17–67) | 26 (11–66) | 1.8 (1.7–2.1) |
| 25 MiB | 25.0 | 25.0 | 25.0 | 25.5 (25.4–25.5) | 0.6 | 42 (38–52) | 205 (152–464) | 952 (764–981) | 0 | 17 (17–33) | 13 (10–22) | 1.8 (1.7–1.8) |
| 50 MiB | 46.7 (18.3–50.0) | 46.7 (18.3–50.0) | 46.7 (18.3–50.0) | 47.2 (18.7–50.5) | 0.8 (0.6–0.8) | 38 (36–53) | 210 (140–539) | 1182 (1088–1649) | 0 | 17 (17–17) | 13 (10–15) | 1.7 (1.7–1.9) |
| 100 MiB | 38.3 (20.0–45.0) | 38.3 (20.0–45.0) | 38.3 (20.0–45.0) | 38.8 (20.4–45.5) | 0.7 (0.6–0.8) | 50 (46–58) | 286 (175–301) | 1399 (1291–1662) | 0 | 17 (17–17) | 13 (9–19) | 1.8 (1.7–1.9) |

