# Database Cleaner - Safe Cleanup, Backup & Scheduler — Release notes

_Only customer-relevant changes are listed. Internal refactoring, tests and housekeeping are omitted._

## 3.7.0

### New
- Monthly store-health e-mail (off by default). Tick "E-mail me the store health score once a month" under Scheduled maintenance & backups and the module mails the health score, the change since the last report and what was found - to the shop's e-mail address or to one you enter. It only reads the database and never deletes anything, and it is sent even when scheduled cleaning is off. The e-mail leaves with the first call of the cron address or the first back-office visit of a month, at most once a month. "Send a test health report now" sends one at once without counting as the month's report
- The cron address answers with `health_report_sent` so a cron log shows when a report went out

### Fixed
- The cron address works with backups switched on. The backups folder was looked up through a constant that only exists inside the back office, so a run started by the cron address could not open its backup file: on PHP 8 the run ended with "Scheduled cleanup failed", on PHP 7 a folder named `_PS_ADMIN_DIR_` could appear. The module now finds the back-office folder itself, and it never writes a backup anywhere else. Runs started from the back office were not affected

## 3.6.1

### New
- The configuration page links to the free MEG Venture Updates module, which installs updates for this module in one click. The line is hidden once that module is installed

## 3.6.0

### New
- Orphaned cart data — a new panel between "Clean & optimize" and the reset actions. It finds two kinds of cart rows that cart quantities still add up although no valid cart line stands behind them:
- Customizations still marked as in a cart whose product has no customization field left — on cores that only flag deleted fields, a product whose fields are all flagged counts as having none;
- Cart lines saved under cart id 0, which no real cart can have
- Every cart behind a found customization is checked against the shop's orders. A cart with an order is never touched; it is listed as "Skipped: cart #X has a linked order, review manually" in the preview, after Apply, and in the log
- The preview lists the rows themselves (cart, product, customization, date added; first 200 per kind, with full totals). Apply deletes the customization values, then the customizations, then the cart lines holding those exact customizations, then the cart-id-0 lines — all in one transaction, rolled back on any database error. Lines of the same product without that customization stay in the cart
- Backs up the affected rows first (on by default, its own setting under Scheduled maintenance & backups), into the same compressed SQL backup files as every other action
- Each run that removes or skips something is written to Advanced Parameters › Logs with the counts per kind and the backup file name; a run that only repeats the same skipped carts is not logged again
- Can join the scheduled run (cron URL and back-office fallback) through a new "Also remove "Orphaned cart data" on each scheduled run" checkbox — off by default. The cron response and the stored last-run summary gain an orphaned-cart-rows count
