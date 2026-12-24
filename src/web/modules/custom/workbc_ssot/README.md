# WorkBC SSoT module (`workbc_ssot`)

Drupal 11 module that lets authorised editors upload Excel spreadsheets which are
parsed, validated, converted to one or more datasets, written to the **SSoT** (Single
Source of Truth) PostgREST database, and — asynchronously — committed to the
[`bcgov/workbc-ssot`](https://github.com/bcgov/workbc-ssot) GitHub repository where a
workflow regenerates the SSoT snapshot.

## Contents

- [Overview](#overview)
- [End-to-end flow](#end-to-end-flow)
- [Progressive validation](#progressive-validation)
- [Upload forms](#upload-forms)
  - [Labour Market Monthly Update (LMMU)](#labour-market-monthly-update-lmmu)
  - [Industry Profile Yearly Update](#industry-profile-yearly-update)
  - [Labour Force Survey Yearly Update](#labour-force-survey-yearly-update)
- [`SsotUploadFormBase`: the TOC-driven engine](#ssotuploadformbase-the-toc-driven-engine)
  - [Form-level declarations](#form-level-declarations)
  - [TOC entry schema](#toc-entry-schema)
  - [Shapes: `record` vs `table`](#shapes-record-vs-table)
  - [Period handling](#period-handling)
  - [Write modes and `sources`](#write-modes-and-sources)
- [Validation rules (`SsotUploadValidation`)](#validation-rules-ssotuploadvalidation)
- [Background job (`SsotUploader` queue worker)](#background-job-ssotuploader-queue-worker)
- [Configuration](#configuration)
- [Database: `workbc_ssot_log`](#database-workbc_ssot_log)
- [Adding a new upload form](#adding-a-new-upload-form)
- [Tests](#tests)
- [Known issues / TODO](#known-issues--todo)

## Overview

| Path | Purpose |
|------|---------|
| [`src/Form/SsotUploadFormBase.php`](./src/Form/SsotUploadFormBase.php) | Abstract base: two-step confirm flow, workbook reading, validation, SSoT writes, `sources`, log, queue. |
| [`src/Form/SsotUploadValidation.php`](./src/Form/SsotUploadValidation.php) | Trait: SSoT HTTP helper, name→key lookups, and the declarative cell validation engine. |
| [`src/SsotUploadForms.php`](./src/SsotUploadForms.php) | Upload form registry and generated routes, menu links and sheet permissions. |
| [`src/Form/SsotUploadLmmuForm.php`](./src/Form/SsotUploadLmmuForm.php) | Monthly LMMU spreadsheet → `monthly_labour_market_updates`. |
| [`src/Form/SsotUploadIndustryProfileForm.php`](./src/Form/SsotUploadIndustryProfileForm.php) | Yearly Industry Profile spreadsheet → `industry_outlook`. |
| [`src/Form/SsotUploadLabourForceSurveyForm.php`](./src/Form/SsotUploadLabourForceSurveyForm.php) | Yearly LFS datasheet (2 tabs) → 4 `labour_force_survey_*` datasets. |
| [`src/Form/SsotUploadCareerProfileForm.php`](./src/Form/SsotUploadCareerProfileForm.php) | Yearly Career Profile spreadsheet → `career_provincial`, `career_regional`. |
| [`src/Form/SsotUploadCareerTransitionOpportunitiesForm.php`](./src/Form/SsotUploadCareerTransitionOpportunitiesForm.php) | Career Transition Opportunities spreadsheet → `career_transition_opportunities`. |
| [`src/Form/SsotUploadHighOpportunityOccupationsForm.php`](./src/Form/SsotUploadHighOpportunityOccupationsForm.php) | High Opportunity Occupations spreadsheet → `high_opportunity_occupations`. |
| [`src/Form/SsotUploadOpeningsCareersForm.php`](./src/Form/SsotUploadOpeningsCareersForm.php) | Job Openings by Industry spreadsheet → `openings_careers`. |
| [`src/Form/SsotUploadOpeningsIndustryForm.php`](./src/Form/SsotUploadOpeningsIndustryForm.php) | Top 10 Careers by Aggregate Industry spreadsheet → `openings_industry`. |
| [`src/Form/SsotUploadRegionalProfileForm.php`](./src/Form/SsotUploadRegionalProfileForm.php) | Regional Profile spreadsheet → `regional_labour_market_outlook`, `regional_top_occupations`. |
| [`src/Form/SsotUploadSkillsCareerProfileForm.php`](./src/Form/SsotUploadSkillsCareerProfileForm.php) | Skills Data for Career Profiles spreadsheet → `skills`. |
| [`src/Form/SsotUploadWagesForm.php`](./src/Form/SsotUploadWagesForm.php) | Wage Data spreadsheet → `wages`. |
| [`src/Plugin/QueueWorker/SsotUploader.php`](./src/Plugin/QueueWorker/SsotUploader.php) | Cron queue worker that pushes the uploaded file to GitHub and dispatches a workflow. |
| [`src/Plugin/views/filter/SsotDatasetFilter.php`](./src/Plugin/views/filter/SsotDatasetFilter.php) | Views exposed datasheet filter, using the form registry. |
| [`src/SsotUploadLog.php`](./src/SsotUploadLog.php) | Shared display of saved validation results. |
| [`src/SsotUploadBatch.php`](./src/SsotUploadBatch.php) | Batch API coordinator for preparation, chunked row validation, aggregates and saved results. |
| [`src/Controller/SsotLogController.php`](./src/Controller/SsotLogController.php) | Upload-attempt details and resubmission. |
| [`workbc_ssot.install`](./workbc_ssot.install) | Defines the `workbc_ssot_log` operations-log table. |
| [`workbc_ssot.routing.yml`](./workbc_ssot.routing.yml) | Admin routes under `/admin/config/workbc/ssot/*`. |

Routes:

| Route | Path | Page / Form |
|-------|------|------|
| `view.ssot_log.page_1` | `/admin/config/workbc/ssot/log` | Upload log (main SSoT menu page) |
| `workbc_ssot.log_view` | `/admin/config/workbc/ssot/log/{oid}` | Upload-attempt details |
| `workbc_ssot.log_resubmit` | `/admin/config/workbc/ssot/log/{oid}/resubmit` | Revalidate a logged upload attempt |
| `workbc_ssot.uploads` | `/admin/config/workbc/ssot/upload` | Links to the upload forms, using Drupal's standard admin menu listing |
| `workbc_ssot.monthly_labour_market_updates` | `/admin/config/workbc/ssot/upload/monthly-labour-market-updates` | `SsotUploadLmmuForm` |
| `workbc_ssot.industry_outlook` | `/admin/config/workbc/ssot/upload/industry-outlook` | `SsotUploadIndustryProfileForm` |
| `workbc_ssot.labour_force_survey` | `/admin/config/workbc/ssot/upload/labour-force-survey` | `SsotUploadLabourForceSurveyForm` |
| `workbc_ssot.high_opportunity_occupations` | `/admin/config/workbc/ssot/upload/high-opportunity-occupations` | `SsotUploadHighOpportunityOccupationsForm` |
| `workbc_ssot.career_profile` | `/admin/config/workbc/ssot/upload/career-profile` | `SsotUploadCareerProfileForm` |
| `workbc_ssot.career_transition_opportunities` | `/admin/config/workbc/ssot/upload/career-transition-opportunities` | `SsotUploadCareerTransitionOpportunitiesForm` |
| `workbc_ssot.openings_careers` | `/admin/config/workbc/ssot/upload/openings-careers` | `SsotUploadOpeningsCareersForm` |
| `workbc_ssot.openings_industry` | `/admin/config/workbc/ssot/upload/openings-industry` | `SsotUploadOpeningsIndustryForm` |
| `workbc_ssot.regional_profile` | `/admin/config/workbc/ssot/upload/regional-profile` | `SsotUploadRegionalProfileForm` |
| `workbc_ssot.skills` | `/admin/config/workbc/ssot/upload/skills` | `SsotUploadSkillsCareerProfileForm` |
| `workbc_ssot.wages` | `/admin/config/workbc/ssot/upload/wages` | `SsotUploadWagesForm` |
| `workbc_ssot.refresh` | `/admin/config/workbc/ssot/refresh` | `SsotRefreshForm` (Refresh local version of SSoT datasets) |

The **Configuration > WorkBC > SSoT** menu opens the upload log. Its primary
tabs are **Upload Log**, **Upload Datasets**, and **Refresh Datasets**. A separate
**SSoT: Upload Datasets** menu under WorkBC gives users without log access a
route to the upload forms. Its landing page lists the permitted forms and their
descriptions. Import the view configuration and rebuild caches after changing
navigation.

Each upload form has an `upload ssot datasheet <id>` permission, labelled with
its `$title`. Users with `administer ssot settings` can use all forms and access
the upload log and refresh page; a sheet-specific permission grants only that
form and the Upload Datasets landing page. The landing page discovers sheet
permissions from Drupal's registered permissions, so its route does not need
updating for each new sheet. Users also need Drupal's `access
administration pages` permission to navigate the administrative menu. Rebuild
caches after adding a form or changing its ID, title or menu details. Changing an
ID also changes its path, route name and permission ID; existing links and role
grants must be migrated.

## End-to-end flow

```
┌──────────────┐  1. upload .xlsx   ┌─────────────────────────────┐
│   Editor     │ ─────────────────► │ Step 1: input form          │
│ (browser)    │                    │  year[/month], file,        │
└──────────────┘                    │  timestamp, notes, flags    │
                                    └──────────────┬──────────────┘
                                                   │ validateForm()
                                                   ▼
                                    ┌─────────────────────────────┐
                                    │ PhpSpreadsheet: load file   │
                                    │ check all TOC tabs exist    │
                                    │ optional period check cell  │
                                    │ for each TOC dataset:       │
                                    │   read → rows               │
                                    │   fetch crosscheck (opt.)   │
                                    │   validateRules() per row   │
                                    └──────────────┬──────────────┘
                         rule errors → results     │ no errors (or warn_only)
                                                   ▼
                                    ┌─────────────────────────────┐
                                    │ Step 2: confirmation screen │
                                    │  collapsible results list   │
                                    │  "Update SSoT repo" option  │
                                    │  "Are you sure?"            │
                                    └──────────────┬──────────────┘
                                                   │ submitForm()
                                                   ▼
            ┌──────────────────────────────────────────────────────────────┐
            │ a. one apply_ssot_upload RPC: all datasets and sources        │
            │ b. separate assess_ssot_upload RPC: compare intended data     │
            │ c. mark the validation attempt submitted and latest          │
            │ d. if "Update SSoT repo": queue `ssot_uploader` item         │
            │ e. invalidate log caches                                     │
            └──────────────────────────────┬───────────────────────────────┘
                                           │ cron
                                           ▼
            ┌──────────────────────────────────────────────────────────────┐
            │ SsotUploader::processItem()                                   │
            │  1. Read existing workbook SHA, if present                   │
            │  2. Upload workbook through the Contents API                 │
            │  3. Dispatch ssot_update with workbook SHA and metadata       │
            └──────────────────────────────┬───────────────────────────────┘
                                           ▼
            ┌──────────────────────────────────────────────────────────────┐
            │ workbc-ssot/.github/workflows/ssot-update.yml                 │
            │  checkout → verify workbook → register metadata              │
            │  run migrator → pg_dump → commit metadata + snapshot          │
            └──────────────────────────────────────────────────────────────┘
```

Validation happens **entirely before any write**. One PostgREST RPC transaction
updates all datasets and source records; a database error rolls back all of them.
A separate read-only assessment always follows the write attempt, including
permission errors, connection failures and malformed responses. Success requires
both a valid write acknowledgement and an assessment matching every affected
dataset and its source metadata. An assessment proves only the state at its read
snapshot: another upload may change that state, and a timed-out transaction may
still be running.

Writes are never automatically retried. Unconfirmed writes, mismatches and failed
assessments display the attempt number and an exact error-log search phrase to
report to the system administrator. Error logs retain the complete PostgREST
`code`, `message`, `details` and `hint` fields rather than Guzzle's truncated
response summary. Administrators should check API
permissions, connectivity, responses and current SSoT contents before resubmission.
These cases do not mark the attempt submitted or queue a repository update,
even if the SSoT transaction actually committed. Administrators must reconcile
that outcome; Drupal's log and GitHub queue are outside the SSoT transaction.
Reference reads reject malformed/empty lookup lists and invalid crosscheck data;
these infrastructure failures cannot be bypassed with *Ignore validation errors*.
Every validation submission first creates an unsubmitted log entry, including
input errors and invalid spreadsheets. Uploaded files are retained and registered
as used by the log, including on failure. Ordinary form errors remain on the
input form. Rule errors open a separate results step with no confirmation action
and no repository option; otherwise confirmation displays the same saved results
without rerunning the validators, together with the *Update SSoT repo* option. Each dataset groups errors, warnings and successes and reports the
number of checks applied. For table-shaped datasets, each row appears once under
its most severe result, with an expandable list of its validations (including
normally silent successes). Confirmation and log pages show at most 50 row
summaries per severity group initially. **Next rows** appends the next 50 without
removing earlier rows or their expanded checks. Expanding a row loads
its checks on demand; failed requests show an error and can be retried. Without
JavaScript, the links open the corresponding results page. These read-only
endpoints allow administrators or the attempt's owner with permission for that
datasheet, and do not cache private results.
Snapshots are still stored and decoded as a single JSON value.
Older snapshots without row metadata retain their
flat display; dataset-wide results appear in expandable *Aggregate validation*
sections above the row results within their respective severity groups.
Snapshots without check counts show the number of recorded results.

## Progressive validation

Browser uploads and backend resubmissions use Drupal's Batch API by default.
The progress page reports the current dataset and completed/total row counts,
then returns to the existing results/confirmation form. Row rules run in chunks
of 100; the browser updates between processing requests, not after every row.
Dataset-wide validators run once after that dataset's row checks. All warning
overrides, spreadsheet row numbers, validation counts and confirmation behavior
are shared with the direct validation path.

`WORKBC_SSOT_BATCH_VALIDATION`, defined in
[`workbc_ssot.module`](./workbc_ssot.module), switches this behavior on (`TRUE`)
or off (`FALSE`). Setting it to `FALSE` keeps both uploads and resubmissions
on the direct path without a progress page. A site may instead define the
constant in `settings.php` before the module loads. Programmed Form API
submissions remain direct in either mode.

Preparation still loads the workbook, extracts its datasets and fetches any
crosscheck data in one operation. This and each dataset-wide check must still
fit within a request's memory/time limits. The final confirmation's SSoT writes
remain synchronous; this batch performs validation only.

The uploader records an INFO-level `SSoT upload memory` entry in the `workbc`
log for workbook preparation, each dataset aggregate check, validation snapshot
finalization, SSoT payload assembly and the synchronous SSoT write/assessment.
Entries include the datasheet, attempt ID when available, endpoint and row
count, PHP used/allocated baseline and peak bytes, peak increase, configured
PHP `memory_limit`, and elapsed milliseconds. Batch preparation includes
chunking and temporary-store writes; aggregate measurements include restoring
the full dataset rows. Use representative uploads to collect measurements for
capacity planning; each stage is measured within its PHP request.

Normalized input and validation output are stored as private temporary chunks
in `workbc_ssot_validation`, with reference lookups reused between requests.
Table extraction yields one worksheet row at a time, avoiding a second full
range array while retaining formula calculation and normalization behavior.
The Batch API state contains only a random key and progress metadata, not the
growing result list. Completion retains detailed failures, warnings and
aggregate results while summarizing successful checks; it updates the pending
log entry and keeps normalized row chunks for the confirmation step. The rows
are restored only when assembling the SSoT payload, then deleted after
confirmation, cancellation, or replacement validation. Resubmissions retain
only the original attempt's metadata, never its old validation snapshot, so
each chunk's overhead is independent of that snapshot's size. The private
completed form state is removed after confirmation, cancelling error results or retrying
validation; abandoned temporary state expires according to Drupal's private tempstore lifetime
(one week by default). Completion remains restricted to the uploader and the
same datasheet; resubmission also continues to require administrator access.

While running, an attempt is unsubmitted with an unknown validation status.
Handled interruptions and missing chunks produce a failed attempt and never
allow confirmation. Abandoning the progress page can leave the pending entry
unknown; no SSoT data is written.

## Upload forms

Every form is a thin declaration on top of `SsotUploadFormBase`. Common fields on
the input form:

The complete registered-form inventory is generated from
[`SsotUploadForms::FORMS`](./src/SsotUploadForms.php). One datasheet may write more
than one endpoint:

| Datasheet | Form class | Dataset endpoint(s) |
|---|---|---|
| Labour Market Monthly Update | `SsotUploadLmmuForm` | `monthly_labour_market_updates` |
| Industry Profile | `SsotUploadIndustryProfileForm` | `industry_outlook` |
| Labour Force Survey | `SsotUploadLabourForceSurveyForm` | `labour_force_survey_industry`, `labour_force_survey_regional_employment`, `labour_force_survey_regional_industry_region`, `labour_force_survey_regional_industry_province` |
| Career Profile | `SsotUploadCareerProfileForm` | `career_provincial`, `career_regional` |
| Career Transition Opportunities | `SsotUploadCareerTransitionOpportunitiesForm` | `career_transition_opportunities` |
| High Opportunity Occupations | `SsotUploadHighOpportunityOccupationsForm` | `high_opportunity_occupations` |
| Job Openings by Industry | `SsotUploadOpeningsCareersForm` | `openings_careers` |
| Top 10 Careers by Aggregate Industry | `SsotUploadOpeningsIndustryForm` | `openings_industry` |
| Regional Profile | `SsotUploadRegionalProfileForm` | `regional_labour_market_outlook`, `regional_top_occupations` |
| Skills Data for Career Profiles | `SsotUploadSkillsCareerProfileForm` | `skills` |
| Wage Data | `SsotUploadWagesForm` | `wages` |

Each form's `$toc` declaration below defines its worksheet, ranges, field order,
normalization and validation. The entries link to the form classes above; the
route and permission inventory appears in the Routes table.

| Field | Type | Notes |
|-------|------|-------|
| `year` (+ `month` when granularity is `month`) | number / select | Period of the data. Optionally checked against a cell in the sheet. |
| `source_file` | `managed_file` | `.xlsx` only, stored in `private://ssot/`. |
| `timestamp` | datetime | File-system timestamp of the sheet; cannot be in the future. Stored in `sources.date` and `workbc_ssot_log.file_timestamp`. |
| `notes` | textarea (≤250) | Becomes the GitHub commit message and `workbc_ssot_log.notes`. |
| `warn_only` | checkbox | *Ignore validation errors* — every rule error is reported and counted as a warning on the confirmation screen, so nothing blocks submission. The attempt is logged as `overridden` if any error was ignored. |

The confirmation screen adds one field, shown only when the upload can be confirmed:

| Field | Type | Notes |
|-------|------|-------|
| `repo` | checkbox | *Update SSoT repo* — uncheck to skip the GitHub queue job. Checked by default only in production and test (`PROJECT_ENVIRONMENT` is `aws-prod` or `aws-test`); unchecked everywhere else. |

### Labour Market Monthly Update (LMMU)

- Granularity `month`; period check: `Sheet3!A3` as an Excel serial date.
- One `record`-shaped dataset `monthly_labour_market_updates` (≈90 scattered cells on
  `Sheet3`, plus `month`/`year` injected via `value` placeholders).
- Write: `upsert` matched on `year=eq.{year}&month=eq.{month}`.
- Crosscheck: previous month's row is fetched from SSoT so `crosscheck_*` rules can
  compare "previous" columns against the prior upload.

### Industry Profile Yearly Update

- Granularity `year`; period check: `Sheet1!C2` as a plain year.
- One `table`-shaped dataset `industry_outlook`, range `Sheet1!A3:H20` (18 industries ×
  8 columns). `industry` is a lookup column resolved to the SSoT industry key.
- Write: `replace` (the table is a snapshot with no year column).

### Labour Force Survey Yearly Update

- Granularity `year`; **no period check** — the workbook has no reliable date cell, so
  the form's year is trusted. `repo` defaults to **off**; when enabled, the generic
  workflow ingests all four registered datasets from this workbook.
- Four `table` datasets across two tabs, ranges copied from `sources.range`:

  | Dataset | Tab | Range | Key column |
  |---|---|---|---|
  | `labour_force_survey_industry` | Industry Profiles | `A5:BC23` | `industry` (exception: `Total, All Industries`) |
  | `labour_force_survey_regional_employment` | Regional Profiles | `A6:V13` | `region` |
  | `labour_force_survey_regional_industry_region` | Regional Profiles | `A21:AK28` | `region` |
  | `labour_force_survey_regional_industry_province` | Regional Profiles | `A35:U42` | `region` |

- Cell-backed field lists mirror the CSV column lists in the corresponding
  `workbc-ssot/migration/load/*.load` files. Types were inferred from column names
  (`_num`→`abs`, `_pct`/rates/shares→`pct`, `yoy_*`→`chg_*`, `earnings_*`→`num`).
- Regional employment also computes `total_employment_num`,
  `part_time_employment_pct` and `part_time_employment_num` from the full-time
  count and percentage, matching the loader's post-load formulas. Missing
  operands propagate NULL; a zero full-time percentage with a provided count,
  or a nonnumeric operand, stops the upload before writing. PHP floating-point
  results can differ slightly from PostgreSQL `numeric`.
- `fill_down` replicates `csv_refill.php` for the vertically merged "B.C. average"
  columns on the Industry Profiles tab.
- In `regional_industry_province`, `Regional Profiles!B35:S35` is expected to be
  blank for British Columbia. These cells pass via the `validateBlankIf` custom validator; populated values
  are errors. Columns T-U (`goods`, `services`) retain ordinary percentage validation.
- Write: `replace` for all four; `sources` rows are matched by endpoint.

## `SsotUploadFormBase`: the TOC-driven engine

### Form-level declarations

```php
class SsotUploadFooForm extends SsotUploadFormBase {
  protected string  $id            = 'foo';                  // form id ssot_foo_form
  protected string  $title         = 'Foo Update';           // UI messages
  protected string  $label         = '{year} Foo Survey';    // sources.label (placeholders allowed)
  protected ?string $author        = 'BC LMIO';              // sources.author (optional)
  protected ?string $frontend_path = '/some/page';           // success message link (optional)
  protected array   $period        = [...];                  // see "Period handling"
  protected array   $toc           = [...];                  // see "TOC entry schema"

  protected function getRouteName(): string { return 'workbc_ssot.foo'; }
}
```

### TOC entry schema

```php
'<endpoint>' => [
  'sheet'      => 'Sheet3',                        // tab title, case-insensitive
  'shape'      => 'record' | 'table',
  'range'      => 'A5:BC23' | 'A5:BC',             // table only; open end uses the last non-empty row
  'write'      => 'replace'                        // DELETE all rows, then POST
               |  ['mode' => 'upsert', 'match' => 'year=eq.{year}&month=eq.{month}'],
  'sources'    => 'endpoint' | 'period',           // optional; default 'period' for upsert, 'endpoint' for replace
  'crosscheck' => 'endpoint?year=eq.{prev_year}&month=eq.{prev_month}',  // record only, optional
  'fill_down'  => ['field', ...],                  // table only, optional
  'fields'     => [
    '<field>' => ['cell' => 'B3', 'type' => 'abs', ...rules],   // record: absolute cell
    '<field>' => ['type' => 'pct', ...rules],                   // table: column derived from range + position
    '<field>' => ['type' => 'abs', 'validators' => ['checkField']], // form method or PHP callable
    '<field>' => ['value' => '{year}'],                         // literal/interpolated, consumes no column
    '<field>' => ['type' => 'synthetic', 'callback' => 'methodName'], // computed, consumes no column
    '<placeholder>' => ['type' => 'ignore'],                    // table only: skip one column
  ],
],
```

Placeholders available everywhere a string is interpolated: `{year}`, `{month}`,
`{prev_year}`, `{prev_month}`.

### Shapes: `record` vs `table`

| | `record` | `table` |
|---|---|---|
| Source | scattered absolute cells (`B18`, `C41`, …) | rectangular `range`, read with `rangeToArray()` |
| Output | exactly 1 row | 1 row per sheet row in the range |
| `fields` order | irrelevant | **must match the column order**; the base throws a `LogicException` if the count of cell fields ≠ range width |
| Cell address in messages | `B18` | column + row, e.g. `Industry Profiles!F9` |
| Crosscheck | supported | not yet |
| `fill_down` | n/a | blank cell → previous row's value (merged cells) |

Both shapes normalise "not available" markers (`-`, `..`, `x`, `n/a`, `not available`,
empty) to `NULL`; formulas are evaluated (`getCalculatedValue()`).

An open table range such as `A5:H` ends at the last non-empty row within
columns A–H, starting at row 5. A cell is empty if its calculated value is
`NULL`, an empty string, or whitespace; `0` and markers such as `-` and `x`
count as content, including in ignored columns. Formatting alone does not count.
Interior empty rows are retained. The upload fails if no data is found.
Footers or stray values within the declared columns extend the range.
The resolved closed range is shown at confirmation and stored in source metadata
and sent to backend ingestion, so `sources.csv` continues to use closed ranges.

For tables, an `ignore` field consumes one column in the range but does not
appear in the row, validation results, synthetic callback input, or API payload.
Give each ignored column a distinct placeholder key. Its rule accepts only
`type` and cannot be used in `fill_down`. Do not reference it from other fields.

### Synthetic fields

A synthetic field names a callable method on the form. After all source and
literal values are read and normalized (and table `fill_down` is applied), the
engine passes the complete source row to each callback. Callbacks return a
scalar or `NULL`; non-finite floats and non-scalar results fail explicitly.
They do not receive other synthetic values, so their order does not affect the
result. Synthetic fields consume no worksheet columns and are included in the
prepared API payload. They can optionally declare custom validators.

The rule accepts `type`, `callback`, `validators`, `aggregate_validators` and
`warn_only`. Missing or inaccessible methods,
additional rule keys, and callback failures stop the upload before confirmation
or writing, even when validation errors are ignored. Callback failures identify
the field and table row in the logs. Validate source inputs in callbacks when
needed and keep calculations consistent with the corresponding SSoT loader.

### Period handling

```php
protected array $period = [
  'granularity' => 'month' | 'year',
  'check' => ['sheet' => 'Sheet3', 'cell' => 'A3', 'format' => 'excel_date' | 'year'],  // optional
];
```

One period per upload. `granularity` decides whether the month selector is shown and
how `sources.period` (`Y/MM/01 08:00`, month `01` for yearly), `workbc_ssot_log.dataset_period`
and the success message are formatted. When `check` is present the cell must agree with
the form selection, otherwise validation fails pointing at that cell.

### Write modes and `sources`

- `replace`: the upload RPC replaces all rows of the allowlisted snapshot table.
- `upsert`: the monthly upload RPC uses `ON CONFLICT (year, month) DO UPDATE`,
  leaving other months untouched. Rows must include every table column, using
  explicit NULLs where applicable; missing columns are rejected.
- `sources` upsert per dataset: `{period, date, filename, endpoint, sheet, range, label[, author]}`,
  matched by endpoint for snapshot tables, or endpoint and period for monthly data.
  All row and source changes share a transaction. The database enforces the
  supported endpoints and modes; adding a new form also requires updating the
  RPC allowlist. No arbitrary table names, filters or SQL are accepted.

Before writing, `prepareRows()` resolves lookup columns (`industry`, `region`) to SSoT
keys using the same normalisation as the SQL functions `normalize_industry_name()` /
`normalize_region_name()` in `workbc-ssot`, and casts numeric strings to numbers.

## Validation rules (`SsotUploadValidation`)

`validateRules(array $rules, array $row, ?array $crosscheck, ?int $rowNumber, string $sheet)`
returns `[['result' => 'error'|'warning'|'success', 'message' => …], …]`. With the
trailing `$ignore_errors` argument, every error is returned as a warning carrying
`'overridden' => true`. A passing
cell produces a **success** entry so the confirmation screen can list what was checked
(hidden behind the *Show successful validations* toggle).

### Per-cell `type` rules

| Type | Passes when |
|------|-------------|
| `abs` | numeric, ≥ 0, integer |
| `num` | numeric, ≥ 0 (e.g. hourly earnings) |
| `pct` | numeric, 0 ≤ v ≤ 100, ≤ 1 decimal place |
| `chg_abs` | numeric, integer (sign allowed) |
| `chg_pct` | numeric, \|v\| ≤ 50, ≤ 1 decimal place |
| `industry` | resolves to an SSoT industry key; `'exceptions' => [...]` keeps listed names verbatim |
| `region` | resolves to an SSoT region key (`ssotRegions()` names + migrator aliases) |
| `skill` | a term name in the `skills` vocabulary, ignoring case |
| `interest` | comma-separated term names in the `occupational_interests` vocabulary, ignoring case |
| `teer` | a TEER category listed by `ssotTEERValues()` (0–5) |
| `similarity` | `high` or `medium`, ignoring case |
| `importance` | `Not required`, `Less important`, `Important`, `Very Important` or `Extremely Important`, ignoring case |
| `proficiency` | `Not required`, `Basic proficiency`, `Medium proficiency` or `High proficiency`, ignoring case |
| `noc` | a `noc_2021` code listed by the SSoT `nocs_nocs` endpoint, after removing a leading `#` |

A blank/non-numeric value for a numeric type is a **warning** ("will be shown as Not
available"). A blank or unknown lookup value is an **error** (it is the primary key)
unless its type is listed in the field's `warn_only`. A known `noc` reports nothing;
if the `nocs_nocs` list cannot be loaded, the dataset fails validation as a whole
instead of reporting every code as unknown.

### Inter-cell rules

| Rule | Meaning |
|------|---------|
| `'same_sign' => 'other'` | both values share the sign |
| `'equal' => 'other'` | values are equal |
| `'sum' => [['a','b'], ['c','d']]` | each group sums to this cell (±100) |
| `'crosscheck_value' => 'other'` | equals the prior period's `other` |
| `'crosscheck_change_abs' => 'other'` | equals `other_now − other_prev` |
| `'crosscheck_change_pct' => 'other'` | equals `round((now−prev)·100/now, 1)` |
| `'validators' => ['checkField']` | run custom validation callbacks against the complete row |
| `'aggregate_validators' => ['checkField']` | run callbacks against all values of the field |
| `'warn_only' => ['sum', …]` | downgrade the listed rules from error to warning |

Every rule defaults to `error`. In `validateForm()` only errors block submission. When
*Ignore validation errors* is checked there are none: all errors become warnings. A
field's `warn_only` list does the same for the rules it names, including a blank or
unknown lookup value when the lookup type is listed.

### Custom validators

Declare form method names or PHP callables in a field's `validators` array.
Methods can be protected, as with synthetic callbacks. Each callback receives
the field key and the complete normalized row keyed by field name, including
synthetic values. Callbacks accepting the row by reference are supported, but
receive a copy: validators must not modify the upload data or each other's input.
Callbacks declaring a fourth argument (or a variadic argument) also receive the
complete field-rule map keyed by field name, including derived table columns.
The third argument is the declared options array, or an empty array when none is
declared. Field rules are passed as a copy. Existing two- and three-argument
callbacks continue to receive their original arguments.
They run during upload validation, so they should be deterministic and free of
side effects.

```php
'employment' => [
  'type' => 'abs',
  'validators' => ['checkEmployment'],
  'warn_only' => ['checkEmployment'],
],

// On the form:
protected function checkEmployment(string $field, array &$row): array {
  return [
    'success' => $row[$field] <= $row['total'],
    'explanation' => 'Employment must not exceed the total.',
    'suggestion' => 'Check the total and employment values.',
  ];
}
```

For additional parameters, use a descriptor with a `callback` and an `options`
array. The callback receives the options array as its third argument:

```php
'validators' => [
  'withinLimit' => [
    'callback' => 'checkLimit',
    'options' => ['field' => 'total'],
  ],
],
'warn_only' => ['withinLimit'],

// On the form:
protected function checkLimit(string $field, array &$row, array $options): array {
  return [
    'success' => $row[$field] <= $row[$options['field']],
    'explanation' => 'The value must not exceed the limit.',
    'action' => 'continue',
  ];
}
```

`success` must be a boolean. `explanation` and `suggestion` are optional strings;
a success without an explanation produces no message, while a failure without
one reports "No explanation given." `suggestion` is shown only on failure.
`action` can be `continue` (the default) or `skip`; `skip` stops all remaining
custom and core validations for that field, regardless of success or warning
severity. Other fields are still validated.

Custom validators run in declaration order before core validation rules,
including for blank cells and synthetic fields. Failures are errors by default.
`warn_only => ['validators']` downgrades all custom failures; listing a method
name or an associative validator key downgrades only that validator. The global
*Ignore validation errors* option bypasses validation failures as usual.
Invalid callbacks or options, malformed results, and callback exceptions stop
the upload even with that option enabled.

### Aggregate field validators

Declare `aggregate_validators` on a field using the same method names, callables,
and optional `callback`/`options` descriptors as row validators. Each runs once
after all rows of that dataset have been read and row validation has run. It
receives the field name, an array of its values in row order, and the options
array. Values include nulls and duplicates, with read-time normalization,
fill-down, and synthetic fields applied, but before API payload normalization.
For a record the array has one value. Ignored fields cannot have validators.

```php
'noc' => [
  'type' => 'noc',
  'aggregate_validators' => [
    'coverage' => ['callback' => 'checkCoverage', 'options' => []],
  ],
  'warn_only' => ['coverage'],
],
```

The callback returns `['success' => bool]` with optional string `explanation`
and `suggestion`. Row-control `action` is not supported. Each invocation counts
as one validation, including a success without an explanation. Failures block
submission unless downgraded: `warn_only => ['aggregate_validators']` applies to
all aggregate validators, while a key or method name applies to that validator.
Names shared with row validators downgrade both. Global error override records
overridden aggregate failures as warnings; local warnings are not overrides.
Invalid declarations or results and callback exceptions stop validation even
when errors are ignored.

The reusable `validateNocCoverage` checks that every NOC from the same cached
`nocs_nocs` list used by the `noc` type appears in the field. It removes the
same optional `#` prefix and reports missing codes. The expected set follows
the reference list, rather than a fixed count. `career_provincial` enables
this check; `career_regional` does not.

The reusable `validateRegionCoverage` checks that every region from the list
used by the `region` type, including British Columbia, appears in the field.
Values are resolved the same way as the `region` type, so accepted spellings
count, and missing regions are reported by name. No form enables it yet.

The reusable `validateBlankIf` validator requires a cell to be blank when a
referenced row field equals a value:

```php
'validators' => [
  'blank_if' => [
    'callback' => 'validateBlankIf',
    'options' => ['field' => 'region', 'value' => 'british_columbia'],
  ],
],
// Optional: 'warn_only' => ['blank_if'],
```

Comparison is strict. The validator uses the referenced field's type and
exceptions to resolve lookups; non-lookup types and unknown lookup values fall
back to the raw normalized value.
If the condition matches, a normalized `NULL` passes; any nonblank value
(including zero) fails. Either result skips the field's remaining validations.
If it does not match, validation continues without a message. The validator
does not modify data. Invalid options or missing row fields or descriptors stop the upload.

## Background job (`SsotUploader` queue worker)

Plugin id `ssot_uploader`, runs on cron (`cron = {"time" = 60}`). Each item is:

```php
[
  'file_id'    => <fid>,
  'month'      => <int>,              // 1 for yearly uploads
  'year'       => <int>,
  'notes'      => <string>,           // commit message
  'uid'        => <uid>,              // commit author
  'date'       => 'Y/m/d H:i',        // spreadsheet timestamp
  'label'      => <string>,           // interpolated source label
  'author'     => <string|null>,      // optional source author
  'datasets'   => [['endpoint' => …, 'sheet' => …, 'range' => …, 'match' => 'endpoint'|'period'], …],
]
```

`processItem()` uses the GitHub REST API (`X-GitHub-Api-Version: 2022-11-28`):

1. Read the workbook's current SHA using the Contents API. Only a 404 means a new
   file; other errors propagate for queue retry.
2. Upload the workbook using the Contents API (`message` = notes), passing its
   current SHA when replacing it. The client does not read or edit the manifest.
3. `POST /repos/{name}/dispatches` — `repository_dispatch` with `event_type=ssot_update` and
   `client_payload = { branch, filename, workbook_sha, year, month, date, notes,
   metadata: { label, author, datasets } }`. The SHA identifies the uploaded Git
   blob, not a commit. Upload failures prevent dispatch.

On the `workbc-ssot` side, `.github/workflows/ssot-update.yml` reads the dispatch
JSON through `GITHUB_EVENT_PATH`. Its `register_sources.php` command verifies the
workbook SHA, updates `migration/load/sources.csv`, then the workflow invokes
`php src/ssot_ingest.php --file "$SOURCE_FILENAME"`. Metadata registration and replacement
rules belong entirely to that repository. After successful ingestion, the
manifest, generated CSVs and snapshots are committed together with a non-forced
push. A stale workbook or concurrent publication fails the workflow and requires
an explicit retry; accepting the dispatch does not mean ingestion has succeeded.
Deploy the backend registration command/workflow before enabling this worker.
Run the queue manually with `drush queue:run ssot_uploader`.

## Configuration

```php
$config['workbc']['ssot_url'] = 'https://<postgrest-host>/';

$config['workbc']['ssot_repo'] = [
  'name'      => 'bcgov/workbc-ssot',
  'path'      => 'migration/data',
  'branch'    => 'ams',
  'token'     => getenv('GITHUB_API_TOKEN'),
  'committer' => 'WorkBC SSoT Uploader',
];
```

Requirements: `phpoffice/phpspreadsheet`, the Drupal `file` module with a configured
private file system (`private://ssot/`), a working cron, and the
`apply_ssot_upload(jsonb)` / `assess_ssot_upload(jsonb)` functions from
`workbc-ssot/postgres-init/init.sql`. Deploy these functions and reload PostgREST's
schema before deploying the Drupal changes; there is no non-atomic CRUD fallback.
Older database snapshots, including those restored after the main project's
bootstrap, require reinstalling the RPCs. API requests have a 10-second connection
timeout and a 120-second total timeout; database administrators should configure
an appropriate server-side statement timeout as well.

## Database: `workbc_ssot_log`

One row per validation attempt (not per dataset), including attempts that fail
or are never confirmed. After all SSoT writes succeed, that row becomes submitted
and latest, and other submitted rows for the same datasheet and period cease to
be latest. This log update is serialized and transactional, but is separate from
the atomic SSoT upload transaction. Submission requires a successful post-write
read assessment.

| Column | Meaning |
|--------|---------|
| `oid` | PK |
| `timestamp` | request time of the validation attempt |
| `uid` | uploader |
| `dataset_name` | upload form's datasheet ID, even when it produces multiple datasets |
| `dataset_period` | Unix timestamp of the 1st of the period (month or year), or 0 if unavailable |
| `file_id` | retained `file_managed.fid`, or 0 if unavailable |
| `file_timestamp` | user-supplied spreadsheet timestamp, or 0 if unavailable |
| `notes` | free text |
| `valid` | `success` (including warnings), `failure`, `overridden` (errors ignored on request), or NULL for a pending batch or historical unknown |
| `validation_results` | versioned JSON snapshot of rule results and form errors, or NULL for pending batches and historical rows. Ignored errors are stored as warnings flagged `overridden`; snapshots saved before this was introduced keep them as errors |
| `submitted` | 1 after all SSoT dataset and source writes succeed; independent of repository queue processing |
| `override_errors` | *Ignore validation errors* choice; NULL when not recorded historically |
| `update_repo` | *Update SSoT repo* choice, recorded on confirmation; NULL for unsubmitted attempts or when not recorded historically |
| `latest` | 1 if this is the latest submitted upload for the period |

`workbc_ssot.views.inc` exposes the table to Views. The **SSoT upload log** view
displays registered datasheet titles (or the ID for unknown historical entries),
uses the registered form's period granularity, and offers datasheet and validity
filters. The **Valid?** filter prefixes each status with the same icon shown in
the log: ✅ Valid, ❌ Invalid, ⚠️ Errors overridden, or ❓ Unknown.
Operations provide a detail page with a linked user, datasheet title, visible
status explanation, and the saved, collapsible validation list, plus
resubmission for successful, invalid or overridden entries belonging to registered
datasheets, whether submitted or not. Historical submitted entries with unknown
validation status can also be resubmitted. For invalid entries, **Resubmit and
ignore errors** enables **Ignore validation errors** during revalidation; it does
not bypass form or file errors.
Resubmission revalidates the retained file and stops at confirmation, or at
the results step if validation fails; it creates a new attempt and does not write to SSoT
until confirmed. It restores the original options where available. The repository
option is always off outside production and test; there it is on unless the original
attempt was confirmed with it off. For historical rows, the override option defaults
to off. If manual correction is needed for an invalid entry, the ignore-errors
checkbox is preselected and can be changed. The CSRF-protected operation revalidates on the backend
and temporarily stores the results for the confirmation form; no auto-submit
JavaScript is required. Because the operation is a GET link, prefetching it may
start validation. If the file is unavailable, or the period or timestamp is
unavailable or invalid, the prefilled form remains open for manual correction.
After confirmation, the upload form is reopened without the resubmission state,
including if an SSoT write fails.

Run Drupal database updates, import the updated view configuration and rebuild
caches when deploying. The update marks historical rows as submitted, but cannot
reconstruct validation results or checkbox choices. It also registers file usage
for historical log entries so retained files can be resubmitted when Drupal
automatically marks unused files temporary; missing file records are logged.
Historical datasheet IDs
must match the form registry; older comma-separated values must be corrected
manually.

## Adding a new upload form

1. Create `src/Form/SsotUpload<Name>Form.php` extending `SsotUploadFormBase`.
2. Set static `$id` and `$title`, plus `$label`, `$period`, optionally `$author`,
   `$frontend_path`.
3. Write the `$toc`: one entry per SSoT endpoint. For tables, copy the CSV column list
   from the matching `workbc-ssot/migration/load/<endpoint>.load` file in order and take
   `range`/`sheet` from `migration/load/sources.csv`. Add `fill_down` for any columns the
   migrator runs through `csv_refill.php`.
4. Register the form class, menu description and weight in
   `SsotUploadForms::FORMS`. Drupal generates the route, menu link and
   `upload ssot datasheet <id>` permission from the form's static ID and title.
   The route path is `/admin/config/workbc/ssot/upload/<id>` with underscores
   replaced by hyphens. The base class grants route access to that permission or
   `administer ssot settings`. Rebuild caches; no new tab is needed.
5. Add the workbook and migrator CSVs to `tests/fixtures/` and extend the
   [tests](#tests); the payload must match `load/<endpoint>.csv` cell-by-cell.
6. In `workbc-ssot`, provide the endpoint's loader and any source-specific recipe.
   The existing generic dispatch handles the workbook; no new workflow job or
   dataset-specific conversion step is required.

## Tests

`tests/src/Unit/` holds a PHPUnit suite (no database or Drupal bootstrap needed):

| Test class | What it covers |
|---|---|
| `SsotUploadAccessTest` | upload permission isolation, administrator access, landing page and route declarations |
| `SsotUploadValidationTest` | every `type` rule (pass/fail/blank), `warn_only`, `same_sign`, `equal`, `sum` tolerance, the three `crosscheck_*` rules, cell/row/sheet addressing in messages, industry/region name normalisation and lookup rules, skill/interest/TEER/similarity/importance/proficiency string rules, NOC codes checked against the SSoT list |
| `SsotUploadFormBaseTest` | `buildContext` (month wrap, periods), `interpolate`, case-insensitive tab lookup, column derivation for tables (incl. `value` fields), range/field width mismatch, `fill_down`, N/A normalisation, formula evaluation, `prepareRows` casting and key resolution, and a declaration-consistency check of every shipped form's TOC |
| `SsotUploadApiReadTest` | direct and Batch permission, connection, malformed-response and missing-reference failures remain blocking even with errors ignored |
| `SsotUploadBatchTest` | direct/batch snapshot equivalence across row chunks, reference reuse, aggregates, empty datasets, ignored errors, interruptions, expired chunks and cleanup |
| `SsotUploadMemoryTest` | stage metrics are logged with operation results and when a measured operation throws |
| `SsotDatasetFilterTest` | datasheet options from the upload-form registry |
| `SsotUploadWorkbookTest` | end-to-end regression against real workbooks in `tests/fixtures/`: LFS (4 datasets), Industry Profile and LMMU payloads are compared cell-by-cell with the CSVs the `workbc-ssot` migrator produced from the same files; also fault injection (unknown region/industry, bad numbers) |
| `SsotUploaderTest` | Contents API upload/create, generic dispatch with dataset metadata and workbook identity, and failure propagation without network calls |

Fixtures are the real published workbooks and the migrator's `load/*.csv` output copied
from `workbc-ssot/migration`. Lookups are fed from `tests/fixtures/industries.csv` and
static region, NOC, skill, interest and TEER lists via the `EngineAccess` test trait, which also
exposes the protected engine methods on `Test*Form` doubles.

The module ships its own [`phpunit.xml.dist`](./phpunit.xml.dist) (bootstrapped from
Drupal core, no DB/site required) and a Composer script. PHPUnit 11 needs PHP ≥ 8.3, so
run inside the docker-compose `php` service from the repository root:

```bash
docker compose exec php composer test:ssot                       # unit suite
docker compose exec php vendor/bin/phpunit -c web/modules/custom/workbc_ssot --filter Workbook
docker compose exec php vendor/bin/phpunit -c web/core web/modules/custom/workbc_ssot   # via core config
```

(`docker compose run --rm --no-deps php composer test:ssot` works when the stack is
down.) On a host with PHP ≥ 8.3, the same commands run directly from `src/`.

When adding a form, drop its workbook and the migrator CSVs into `tests/fixtures/` and
add a case to `SsotUploadWorkbookTest` plus an entry in `shippedFormProvider()`.

### Logged-in permission tests

[`SsotUploadPermissionsTest`](./tests/src/Functional/SsotUploadPermissionsTest.php)
uses Drupal's `BrowserTestBase` and real logins, not mocked accounts. Each
sheet-only user has exactly one permission and can open the upload landing page,
see and follow only their sheet link, and open that upload form. Other sheets,
the upload log, refresh page, and WorkBC administration page return HTTP 403.
The suite also covers logged-in users without upload permissions and users with
`administer ssot settings`. It imports the actual log view and tests local tabs;
cached dataset options keep the tests independent of the external SSoT API.

These functional tests run separately from the database-free unit suite. No
separate database server or Drupal installation is needed: SQLite stores the
temporary test databases in files shared with the web server.

For this repository's Compose stack, prepare the test directory from the
repository root:

```bash
docker compose exec php sh -c '
  mkdir -p web/sites/simpletest
  chgrp www-data web/sites/simpletest
  chmod 2775 web/sites/simpletest
  touch web/sites/simpletest/ssot-tests.sqlite
  chgrp www-data web/sites/simpletest/ssot-tests.sqlite
  chmod 0664 web/sites/simpletest/ssot-tests.sqlite
'
```

Run PHPUnit as the PHP-FPM worker account (`www-data`), not the container's
default CLI account (`wodby`):

```bash
docker compose exec --user www-data \
  -e SIMPLETEST_BASE_URL=http://nginx \
  -e SIMPLETEST_DB='sqlite://localhost//var/www/html/web/sites/simpletest/ssot-tests.sqlite' \
  -e BROWSERTEST_OUTPUT_DIRECTORY=/tmp \
  php vendor/bin/phpunit -c web/core \
  web/modules/custom/workbc_ssot/tests/src/Functional
```

CLI and HTTP requests must run as the same OS user so both can write the generated
SQLite databases, journals and test-site files. Otherwise the login page can
fail with a database error, reported by the test as a missing "Log in" button.
If previous runs created HTML logs under another user, their directory and
counter file must also be writable by `www-data`; alternatively pass
`-e BROWSERTEST_OUTPUT_DIRECTORY=` to disable HTML logging.

Outside Compose, use PHP 8.3 or newer, a reachable web server, and a shared,
absolute SQLite path in `SIMPLETEST_DB`. Never point these tests at the site's
production database. Drupal creates temporary test sites and cleans them up.
The existing log view's schema gaps are excluded from schema checking for these
access tests; unrelated Drupal/module deprecation notices may still be reported.

## Known issues / TODO

- Crosschecks against the previous period are only implemented for `record` datasets.
- Validation results are one message per cell; for large tables (LFS ≈ 1,700 checks)
  the expanded validation list can be long.
