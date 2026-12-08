# Mobo Core 10.34.99

Owner request 2026-12-08: manual data health decisions («با تأیید مدیر») must be
possible from the Backend. Store admins rarely open the data health tab, and the
owner cannot log in to every store (seen on ZEMZ.IR and NICEGARD.IR).

## Backend routes (machine credential `xsec`, `check_security`)

| Route | Method | What |
|---|---|---|
| `/mobo-core/v1/portal/data-health` | GET | Overview: scan id/status/progress, blocked reason, job, per-detector rows (label, fix, class, count, groups, report-only part, open decisions, error), last 15 batches (undoable flag). |
| `/portal/data-health/findings?detector=&after=&limit=` | GET | One page (max 100) of findings of the last complete scan with object and canonical title/type/status/edit URL, Persian reason, class, status. |
| `/portal/data-health/apply` | POST `{detector, scanId, actor}` | Apply one detector. |
| `/portal/data-health/undo` | POST `{batchId, actor}` | Undo one batch. |
| `/portal/data-health/scan` | POST `{actor}` | Fresh read-only scan («بررسی دوباره»). |
| `/portal/data-health/step` | POST | One bounded slice (6 s) while the Backend page is open, like the local page's own stepping. |

Envelope: `{success:true, status:"ok", data}`; refusals `{success:false, code, message}`
with HTTP 200 (the Backend client turns any non-2xx answer into a transport code and
would lose the Persian message).

## Safety (`Mobo_Core_Data_Health_Remote::apply_gate`)

- Only class (b) detectors with an action; report-only (c) never; automatic (a)
  repairs are not started from the Backend (they run by themselves).
- Refused while a scan runs, before any complete scan, and when `scanId` is not
  the site's last complete scan (the operator must review the new list).
- The existing engine re-checks every item and backs it up; undo is the same
  compare-and-swap undo as the local page.
- Actor `backend:<name>` (plain text, 60 chars); batch type `backend`; the store's
  history shows «پشتیبانی منبع‌یار: <name>». Each action is logged.

## Health report

`dataHealth` gains `pendingDecision` (open class-b findings of the last complete
scan; one indexed COUNT, 0 while a scan runs), `scanId` and `remoteDecisions: true`
(the Backend shows the apply buttons only for sites that report it).

## Local page

Dry-run list: reason and row status in Persian (shared label map).

## Tests

- New `tests-dev/data-health-remote-test.php` (49 checks: gate, actor, labels,
  routes and credentials).
- `tests-dev/data-health-test.php` new section [13]: runtime overview, findings,
  stale/class refusals, apply, batch actor, pendingDecision, undo, rescan, step.
- All suites: 133/133 on PHP 7.4.33 and 8.3.14.
