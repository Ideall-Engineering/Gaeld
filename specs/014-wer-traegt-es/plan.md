# Wer trägt es? Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Every purchase of a year has one carrier (a job, a person or everyone), suggested by Gäld or from outside, set with one click, listed in an overview where it can be moved, with a control sum.

**Architecture:** One service classifies each purchase entry into a carrier (open, job, person, general, split) from what already exists (line allocations, acquisitions, acquisition skips). A second part of the same service moves an entry from its carrier to another in one transaction. A suggestion service ranks stored suggestions, history, a name in the text and cost blocks. The page block on Acquisitions is replaced by one Vue component that reads the overview.

**Tech Stack:** Laravel 13, PHP 8.4, PostgreSQL, Inertia v3 with Vue 3, PHPUnit, `gaeld-wt` for tests and checks.

**Spec:** `specs/014-wer-traegt-es/spec.md`

## Global Constraints

- No vendor, customer or person names from the instance in code, tests or texts (public repository).
- Nothing is applied without a click; the API only writes suggestions.
- The ledger is never written: no journal entry or transaction line changes.
- One migration only: the table of stored suggestions.
- All user facing text in `lang/{de,en,fr,it}/app.php`; `gaeld:check-translations` stays green.
- Commits with `--no-verify`, message ends with `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.
- Tests: `/home/gmk/bin/gaeld-wt test <files>`; never broad filters; at the end `gaeld-wt test -p` and `gaeld-wt pruefen`.

## Review Focus

1. A purchase that was reversed (an entry with `reversal_of_entry_id` pointing at it) and its reversal: neither is a purchase, neither appears in the list or the control. Test in Task 1.
2. A batch where one entry is locked or invalid: nothing of the batch changes. Test in Task 2.
3. The same carrier chosen twice (double click, stale page): no second acquisition, no change, no log entry. Test in Task 2.
4. A receipt without description: the acquisition item falls back to the reference. Test in Task 2.
5. General on an asset receipt with three owners: shares are 33.3333, 33.3333, 33.3334 and the charges sum to the net. Test in Task 2.

---

### Task 1: Classify purchases by carrier, with overview and control

**Files:**
- Create: `app/Domains/Projects/Support/Carrier.php`
- Create: `app/Domains/Projects/Services/PurchaseCarrierService.php`
- Modify: `app/Domains/Projects/Services/AcquisitionReceiptCheckService.php` (make `isMoney`, `isAsset`, `isCost`, `linesOf` public; exclude reversed entries in `unassigned()`)
- Test: `tests/Feature/Projects/PurchaseCarrierTest.php`

**Interfaces:**
- Produces `final class Carrier` (readonly): `type` one of `open|job|person|general|split`, `id` (`int` for job, `string` uuid for person, else `null`). `Carrier::parse(string $value): ?self` reads `open`, `general`, `split`, `job:<int>`, `person:<uuid>`; `->value(): string` writes the same; `->equals(self $other): bool`; named constructors `open()`, `general()`, `split()`, `job(int)`, `person(string)`.
- Produces `PurchaseCarrierService::purchases(string $organizationId, string $from, string $to): list<array>` with per row: `journal_entry_id, date, reference, description, document_url, accounts (list<string>), cost_lines (list<int>), has_assets (bool), net, gross, vat_rate, carrier (string), lock (null|'returned'|'articles'), acquisition_id (?int)`.
- Produces `PurchaseCarrierService::overview(string $organizationId, int $year): array{open: list<row>, groups: list<array{carrier: string, label: string, count: int, total: string, rows: list<row>}>, control: array{total: string, job: string, person: string, general: string, open: string, split: string, difference: string}}`; groups sorted jobs (by code), people (by name), general, split last.
- Produces `PurchaseCarrierService::owners(string $organizationId): list<string>`: employees named in any `project_shares` of the organization, else all active employees; sorted by id.

Purchase entry: posted, date in range, `reversal_of_entry_id` null, not reversed by another entry, with a credit on a money account and at least one debit on an asset (15 to 17) or cost (4, 6) account; `net` = sum of those debits (same as `unassigned()` today).

Carrier rules, first match wins:
1. Linked acquisitions (`acquisitions.journal_entry_id`): lock `returned` if any is returned, else `articles` if more than one. Carrier `person:<id>` if every non-returned one charges the same single person at 100 %; `general` if they all charge exactly `owners()` in equal shares (difference ≤ 0.0001 per share) and there are at least two owners; else `split`.
2. No asset line and every cost line has allocations: `job:<id>` if each line has exactly one allocation, share 100, the same cost center that is not ALLG, no employee; `general` if the same with ALLG; `person:<id>` if each has one allocation with the same employee and no cost center or ALLG; else `split`.
3. Some cost lines allocated, some not: `split`.
4. An `acquisition_skips` row and no asset line: `general`.
5. Otherwise `open` (also a skipped receipt with asset lines: nobody bears it yet).

Labels: job `"<code> <name>"`, person `"<first> <last>"`, general `__('app.purchase_carrier_general')`, split `__('app.purchase_carrier_split')`.

- [ ] **Step 1: Write the failing tests** in `PurchaseCarrierTest` (fixtures as in `AcquisitionReceiptsTest`: accounts 1500, 1170, 6034, bank; one budget group holding 6034):
  - `test_each_purchase_has_one_carrier`: six receipts booked as open, job (allocation to `P26-01`), person (acquisition 100 % Anna), general (skip), general asset (acquisition Anna 50 / Ben 50 with both as owners via a project share each), split (two lines on two jobs); assert the `carrier` of each row: `open`, `job:<id>`, `person:<anna>`, `general`, `general`, `split`.
  - `test_a_reversed_purchase_is_no_purchase`: book a receipt and its reversal (`reversal_of_entry_id`); `purchases()` returns neither; `unassigned()` returns neither.
  - `test_a_skipped_receipt_on_an_asset_account_is_open`: skip a 1500 receipt; carrier `open`.
  - `test_locks`: an acquisition partly returned (`AcquisitionService::returnPart` 1 of 2) gives lock `returned`; two acquisitions on one receipt give lock `articles`.
  - `test_the_control_adds_up`: with the six receipts, `control.total` equals the sum of the nets, each bucket equals the sum of its rows, `difference` is `'0.00'`; groups carry counts and totals.
- [ ] **Step 2: Run** `/home/gmk/bin/gaeld-wt test tests/Feature/Projects/PurchaseCarrierTest.php`. Expected: FAIL, class not found.
- [ ] **Step 3: Implement `Carrier` and `PurchaseCarrierService`** per the interfaces; `control.total` is summed by its own query over the purchase lines, not from the classified rows, so a row that lands in no bucket shows as difference.
- [ ] **Step 4: Run** the new test and `tests/Feature/Projects/AcquisitionReceiptsTest.php`. Expected: PASS.
- [ ] **Step 5: Commit** `Purchases: one carrier per purchase, with overview and control sum`.

### Task 2: Assign and move a carrier, with undo and log

**Files:**
- Modify: `app/Domains/Projects/Services/PurchaseCarrierService.php` (add `assign`)
- Create: `app/Domains/Projects/Controllers/PurchaseCarrierController.php`
- Modify: `routes/web/projects.php` (`POST /projects/purchases/carriers`, name `projects.purchases.carriers`)
- Modify: `app/Http/Middleware/HandleInertiaRequests.php` (flash key `purchase_undo`)
- Test: `tests/Feature/Projects/PurchaseCarrierAssignTest.php`

**Interfaces:**
- Consumes Task 1.
- Produces `PurchaseCarrierService::assign(string $organizationId, array $targets, ?int $userId = null): array<string, string>`; `$targets` maps journal entry id to `Carrier` (`open`, `job`, `person`, `general`); returns entry id to previous carrier value for every entry that changed. Throws `Illuminate\Validation\ValidationException` (key `carriers`) when any entry is not a purchase of the organization, its current carrier is `split` or locked, the target is `split`, a job target meets an entry with asset lines, or the job or person is not active in the organization. All or nothing: one transaction for the batch.
- Controller `store(Request)`: validates `items` (1 to 500) of `{journal_entry_id: uuid, carrier: string}`; authorizes `allocate` on `Project`, and also `create` on `Project` when a target is `person`, the entry has asset lines, or its current carrier comes from an acquisition; redirects back with `success` (`__('app.purchase_carriers_done', ['count' => n])`) and `purchase_undo` (the returned map).

Moving: release the current carrier (delete the one linked acquisition; clear the allocations of the cost lines through `LineAllocationService::replaceForEntry($entry, [lineId => []], AllocationSource::Bulk, $userId)`; delete the skip), then apply the target:
- `job`: `replaceForEntry` with one `LineAllocationData(projectId: id)` per cost line.
- `person`: `AcquisitionService::save(null, …)` with item = description or else reference (max 255), `purchased_on` = entry date, quantity 1, `unit_price` = gross, `vat_rate` = row rate, `net_amount` = row net, `journal_entry_id`, `notes` = `__('app.purchase_carrier_note')`, people `[[id, 100]]`.
- `general` without asset lines: `AcquisitionSkip::firstOrCreate`.
- `general` with asset lines: the same acquisition as for a person, people = `owners()` in equal shares of 4 decimals, the last one taking the rest to 100.
- `open`: nothing.
A target equal to the current carrier is skipped (no change, not in the result). Deleting the stored suggestion of a decided entry is added in Task 3. Per changed entry one activity: `activity()->performedOn($entry)->event('purchase_carrier')->withProperties(['organization_id' => …, 'old' => prev, 'attributes' => new])->log('Purchase carrier changed')`.

- [ ] **Step 1: Write the failing tests**:
  - `test_a_purchase_goes_to_a_job_a_person_or_everyone`: open cost receipt to job (allocations at the job, block line in `GeneralCostsService` at_jobs), then to person (allocations gone, one acquisition 100 % with the receipt's net, `chargesByPerson` holds it), then to general (acquisition gone, skip there), then to open (skip gone, listed in `unassigned()`).
  - `test_general_on_an_asset_receipt_is_shared_by_the_owners`: three owners; shares `33.3333, 33.3333, 33.3334`; `AcquisitionService::charges()` sums to the net.
  - `test_a_job_is_refused_for_an_asset_receipt` and `test_a_locked_or_split_purchase_is_refused`: `ValidationException`, nothing changed.
  - `test_a_batch_is_all_or_nothing`: two entries, the second locked; the first keeps its carrier.
  - `test_the_same_carrier_twice_changes_nothing`: assign person twice; one acquisition; result of the second call `[]`; one activity row with event `purchase_carrier`.
  - `test_an_empty_description_names_the_item_after_the_reference`.
  - `test_the_result_undoes_the_change`: assign two entries, assign back the returned map; carriers equal the start.
  - `test_the_page_route_needs_the_rights`: a member without `projects.allocate` gets 403; owner gets a redirect with `purchase_undo` in the session.
  - `test_the_ledger_is_untouched`: count and sums of `transaction_lines` and `journal_entries` before and after a series of moves are equal; the steering result (`YearResultService` booked result) is unchanged.
- [ ] **Step 2: Run** the test file. Expected: FAIL.
- [ ] **Step 3: Implement `assign`, the controller, route and flash key.**
- [ ] **Step 4: Run** this file, `PurchaseCarrierTest`, `AcquisitionReceiptsTest`, `SteeringTest`, `YearResultTest`. Expected: PASS.
- [ ] **Step 5: Commit** `Purchases: assign or move the carrier in one step, with undo`.

### Task 3: Suggestions, stored and derived, and the API to write them

**Files:**
- Create: migration `create_purchase_suggestions_table` (`id`, `organization_id` uuid fk cascade, `journal_entry_id` uuid fk `journal_entries` cascade and unique, `cost_center_id` nullable fk `cost_centers` cascade, `employee_id` nullable uuid fk `employees` cascade, `is_general` boolean default false, `reason` string 200, `author` string 80 nullable, timestamps)
- Create: `app/Domains/Projects/Models/PurchaseSuggestion.php` (`Auditable`, `BelongsToOrganization`, `carrier(): Carrier`)
- Create: `app/Domains/Projects/Services/PurchaseSuggestionService.php`
- Modify: `app/Domains/Projects/Services/AllocationSuggestionService.php` (extract `public static function textKey(string $prefix, string $description): string`; `key()` uses it)
- Modify: `PurchaseCarrierService::assign` (delete the stored suggestion when the target is not `open`)
- Modify: `app/Domains/Projects/Controllers/AcquisitionApiController.php` (`unassigned` rows gain `suggestion`; new `suggest`, `forget`)
- Modify: `routes/api.php` (`PUT` and `DELETE /acquisitions/unassigned/{journalEntry}/suggestion`, names `api.acquisitions.suggestion.update`, `api.acquisitions.suggestion.destroy`)
- Test: `tests/Feature/Projects/PurchaseSuggestionTest.php`

**Interfaces:**
- Consumes Tasks 1 and 2.
- Produces `PurchaseSuggestionService::forOpen(string $organizationId, int $year, list<row> $open): array<string, array{carrier: string, label: string, source: 'stored'|'history'|'name'|'block', reason: ?string}>` keyed by entry id; entries without suggestion are absent.

Order, first valid wins: stored row; history (latest decided purchase of this or the previous year with the same `textKey(implode('+', accounts), description)` and carrier job, person or general); name (first or last name of 3+ letters of exactly one active employee without past exit date, as a whole word, case-insensitive, Unicode); block (no asset lines and every account in a cost block of the year: general). Invalid and skipped: job inactive or not of the organization, job on an entry with asset lines, person inactive or exited.

API: body `{carrier: 'general'|'job:<id>'|'person:<uuid>', reason: string, 1 to 200}`; 422 when the entry is not an open purchase of its year or the carrier is invalid; `author` = token name or else user name; authorize `allocate` on `Project`. `DELETE` answers 200 also when nothing was stored.

- [ ] **Step 1: Write the failing tests**:
  - `test_the_order_of_suggestions`: one entry each for stored, history, name and block; assert `source` and `carrier`; a stored suggestion beats a matching history.
  - `test_a_name_needs_exactly_one_person`: text with both first names gives no name suggestion; a three-letter last name inside another word does not match.
  - `test_invalid_suggestions_are_not_shown`: stored suggestion for an inactive job and for an exited person: absent, the next source applies.
  - `test_the_api_writes_and_removes_a_suggestion`: PUT with token (`TokenType` as in `AcquisitionReceiptsTest`), GET unassigned shows it with `source` `stored` and the reason, DELETE removes it; PUT on a decided entry gives 422; PUT changes no allocation, acquisition or skip.
  - `test_a_decision_removes_the_stored_suggestion`.
- [ ] **Step 2: Run** the test file. Expected: FAIL.
- [ ] **Step 3: Implement migration, model, service, API, route.**
- [ ] **Step 4: Run** this file and the files of Tasks 1 and 2. Expected: PASS.
- [ ] **Step 5: Commit** `Purchases: suggestions from stored ones, history, names and cost blocks; API to store them`.

### Task 4: The page block "Wer trägt es?"

**Files:**
- Create: `resources/js/Components/Projects/PurchaseCarriers.vue`
- Modify: `resources/js/Pages/Projects/Acquisitions.vue` (remove the block "Belege ohne Entscheid" and its script: `picked`, `skipReceipts`, `assignReceipts`, `recordFrom`, `bulkJob`, `assignTo`; render `PurchaseCarriers`)
- Modify: `app/Domains/Projects/Controllers/AcquisitionController.php` (`unassigned` prop replaced by `purchases`: the overview with `suggestion` on each open row)
- Modify: `lang/{de,en,fr,it}/app.php`
- Test: `tests/Feature/Projects/PurchaseCarrierPageTest.php`

**Interfaces:**
- Consumes `overview()` (Task 1), `forOpen()` (Task 3), route `projects.purchases.carriers` (Task 2), flash `purchase_undo`.
- Props of `PurchaseCarriers.vue`: `purchases`, `projects`, `employees`, `can` (`allocate`, `manage`), `year`.

Behaviour:
- Header "Wer trägt es?" with count of open purchases.
- "Zu klären": open rows without suggestion or with a job or person suggestion. Row: checkbox, date, text with reference, accounts and receipt link, net, suggestion (label plus one line source and reason) with ✓, and the carrier select.
- "Allgemein, tragen alle (n · sum)" collapsed: open rows with a general suggestion; button "Alle bestätigen" opens `ConfirmDialog` naming count and sum, then sends `general` for exactly those rows.
- Multi-select: "Vorschläge der Ausgewählten übernehmen" and "Ausgewählte zuweisen …".
- Carrier select (`SearchableSelect`, grouped): "Allgemein"; group "Personen" (`person:<id>`); the job groups as `projectOptions` today (`job:<id>`); jobs hidden for rows with `has_assets`; in the overview also "Wieder offen" (`open`). Rows with `lock` or carrier `split` show no select but a link: to the acquisition list filtered to the receipt for a lock, to the journal entry for split, with `__('app.purchase_carrier_locked_*')`.
- After a send, when `flash.purchase_undo` is set: a line "n zugewiesen · Rückgängig"; Rückgängig posts the map back.
- "Zugewiesen <year>": control line `Einkäufe X = Aufträge + Personen + Allgemein + offen + aufgeteilt`, ✔ or the difference in red; groups collapsible with count and sum; a search field filters rows by text, reference or amount.
- German copy: "Wer trägt es?", "Zu klären", "Allgemein, tragen alle", "Alle bestätigen", "Vorschlag", "kein Vorschlag", "Vorschläge der Ausgewählten übernehmen", "Ausgewählte zuweisen …", "Zugewiesen :year", "Wieder offen", "Rückgängig", "aufgeteilt", "Kontrolle", sources "wie früher", "Name im Text", "Kostenblock"; a stored suggestion shows its `author` and reason.

- [ ] **Step 1: Write the failing test** `PurchaseCarrierPageTest::test_the_page_carries_the_purchases`: `/projects/acquisitions?year=2026` has `purchases.open`, `purchases.groups`, `purchases.control.difference` `'0.00'`, and an open row with `suggestion.source`; no prop `unassigned`.
- [ ] **Step 2: Run** it. Expected: FAIL.
- [ ] **Step 3: Implement controller prop, component, page change, translations.**
- [ ] **Step 4: Run** the page test, the files of Tasks 1 to 3, `AcquisitionTest`, `AcquisitionReceiptsTest`; then `/home/gmk/bin/gaeld-wt pruefen` (Pint, PHPStan, translations, build). Expected: all green.
- [ ] **Step 5: Screens** with `UI_EXTRA` data (open, suggested, assigned, locked, split receipts): `/home/gmk/bin/gaeld-wt ui --varianten 1400:light,390:dark /projects/acquisitions`; check no console errors, no horizontal scroll.
- [ ] **Step 6: Commit** `Purchases: the block "who bears it" with suggestions, overview, control and undo`.

### Task 5: Whole branch and handover

- [ ] **Step 1:** `/home/gmk/bin/gaeld-wt test -p`; only the known date bound `RevertInvoiceToDraftTest` may fail.
- [ ] **Step 2:** Read-only check against production data in a copy: `PurchaseCarrierService::overview` for 2026 has `difference` `0.00`, and the open count is close to today's list (108 less reversed ones).
- [ ] **Step 3:** Show the screenshots to the user; rollout only after their yes (`gaeld-ausrollen feature/wer-traegt-es`, migration adds one table).
- [ ] **Step 4:** After the rollout, write suggestions for the open purchases through the API with a reason each; update master guide section 2.1 and 9, and memory.
