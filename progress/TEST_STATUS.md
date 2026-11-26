# Test status (2026-11-27)

| Check | Result |
|---|---|
| `php artisan test` (hr-backend) | 1912 passed, 5331 assertions (was 1905; +7 regression tests) |
| `flutter analyze` (hr-mobile) | No issues |
| `flutter test -j 1` (hr-mobile) | 418 passed |
| `flutter build appbundle --release` | Built (54.8 MB), debug-signed — no release key |
| Firefox role crawl | 190 pages, 0 errors, forbidden URLs refused |
| Phone (SM-A075F) | All roles + subscription flows; fixes re-checked on the device |

Details and the issue table: `TEST_RUN_2026-11-27.md`.
