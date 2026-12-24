# Staff leave portal

The existing cPanel deployment copies leave.php, leave.css and leave.js into public_html. Serve over HTTPS. Use PHP 8.2+ with PDO SQLite enabled for both web and CLI. The portal uses Brunei time.

## First sign-in

After deploying, open cPanel Terminal as the hosting account. Run these Bash commands, replacing the example name and username. Use a unique password with at least 8 characters and at most 72 bytes.

```bash
cd /home/majul764/public_html
read -rs -p 'New HR password: ' secret
printf '%s\n' "$secret" | php leave.php 'HR Manager' hr.manager
unset secret
```

This creates the database in /home/majul764/leave-private outside the web root. Keep that directory private and include it in protected backups. If hosting elsewhere, configure MAJU_LEAVE_DIR to the same absolute private path for PHP CLI and web requests.

Open /leave.php and sign in. Use **Add staff account** for each employee. Give each person a unique initial password privately and have them use **Change password**. Only the terminal command creates managers. A manager who applies for leave needs a second authorized HR manager to review it.

## Scheduling

Dates are inclusive. Monday through Saturday count as working days. Sundays and company public holidays are excluded from leave totals and department conflicts. All staff share one calendar. Coworkers can apply for overlapping dates and HR can approve both. The HR dashboard flags same-department clashes with pending or approved requests and shows the employees and working dates in Review requests. Employees cannot duplicate their own pending or approved days. HR should check **Review requests** in the portal. No email notifications are sent. Staff can check **My requests** for decisions.

There is no cancellation or account removal screen in this version. Confirm company rules and a process for corrections and staff departures before rollout.

## Departments and balances

Existing staff start in General and managers in HR. Under Team balances & departments, assign each person a department and annual allowance for the calendar year displayed. Use consistent department names. Department changes apply across years and to existing bookings. The portal blocks changes that create current or future approved conflicts.

On 1 January each employee receives the full amount last allocated by HR. The portal looks up the most recent allocation on or before the displayed year, including zero. A later allocation replaces it from that year onward. No scheduled reset is needed. Balances show Not set until the first allocation takes effect. Approved annual days reduce the balance, which may go negative. Unpaid totals include pending and approved days only. Cross-year leave counts toward each year according to its dates. Unused days do not carry over automatically.

## Public holidays

HR can save a date and name under Public holidays. Saving the same date updates its name. Enter the original date. Only Sundays move to Monday. Two holidays sharing a Monday count as one day off, with no Tuesday substitution. Holidays apply to every department and recalculate existing requests immediately. A request must include at least one working day to submit or approve. A holiday cannot be removed if doing so would cause approved leave to overlap within a department.

The first web request after upgrade imports Brunei's 16 observed public holiday dates from [PMO Circular 4/2026](https://www.pmo.gov.bn/wp-content/uploads/2026/11/jpmsk04-2026.pdf). Existing names take priority. The import runs once. HR can adjust dates marked * following official updates. The company observes Friday 1 January and Friday 12 March instead of Saturday 2 January and Saturday 13 March.


Deploy api/leave-projections.php with leave.php. The upgrade populates 2026 through 2099 once, keeping existing entries and previous 2027 edits. HR changes then persist. The 2026 dates use [PMO Circular 4/2025](https://www.jpm.gov.bn/wp-content/uploads/2025/10/jpmsk04-2025.pdf) adjusted for the company workweek.

From 2028 onward fixed holidays repeat annually. The starred dates are projections using the Chinese and Umm al-Qura calendars generated with Node 24 by tools/project-holidays.cjs. They affect balances and availability immediately. The portal imports new official schedules automatically when they appear in the holiday feed. Regenerating the projection file alone does not overwrite an existing installation.


## Automatic announcement checks

A scheduled Codex check on the project computer monitors Brunei government announcements and publishes verified changes to api/brunei-holidays.json on main. Keep Codex available with network and Git access. This monitor is separate from the PHP application.

Deploy the entire api directory with leave.php. Enable PHP HTTPS streams (OpenSSL, a trusted CA bundle, allow_url_fopen) to reach raw.githubusercontent.com. Signed-in visits check for new revisions up to once an hour. Only the public holiday feed is retrieved. No employee information is sent. The HR panel displays the last successful feed fetch and any failure. Feed fetch time is distinct from announcement review time. If offline, the last imported schedule and local feed remain available.

Each year in the JSON contains the original dates before substitution, government source URLs and a positive integer revision. Increment the revision on changes. The portal moves only Sundays to Mondays, keeps HR edits and rolls back updates that create overlapping approved absences. Run php tools/test-holidays.php with PDO SQLite to validate changes.

## Half days

Choose Morning (AM) or Afternoon (PM) for one working date. Each approved annual half day deducts 0.5 days. Unpaid half days count as 0.5 toward unpaid totals only. Opposite halves may be requested separately without a clash. Full days overlap both halves. Existing requests remain full days, even when their free-text reason mentions half days. Use separate applications for mixed durations.
