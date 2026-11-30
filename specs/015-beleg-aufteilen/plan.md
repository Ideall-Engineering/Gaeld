# Beleg aufteilen (Träger je Buchungszeile) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Every purchase line of a receipt has its own carrier (job, person, everyone); «Wer trägt es?» lists, assigns, moves and controls lines instead of whole receipts, and an article can hang on one line.

**Architecture:** A nullable `transaction_line_id` on acquisitions, acquisition skips and purchase suggestions binds them to one purchase line; rows without it keep today's whole-receipt meaning, so all existing data counts as before. `PurchaseCarrierService` yields one row per purchase line and assigns per line. `GeneralCostsService` takes a line-bound article off its own line only. When a posted entry is amended and its lines are rebuilt, the links follow the line the same way allocations do, or the amendment is refused.

**Tech Stack:** Laravel 13, PHP 8.4, PostgreSQL, Inertia v3 with Vue 3, PHPUnit, `gaeld-wt`.

**Spec:** `specs/015-beleg-aufteilen/spec.md` (builds on `specs/014-wer-traegt-es/spec.md`)

## Global Constraints

- No vendor, customer or person names from the instance in code, tests or texts (public repository).
- Nothing is applied without a click; the API writes only what its caller states. No split is ever suggested by Gäld.
- `PurchaseCarrierService` never writes the ledger. Only the amend action (Task 5) and the API booking (Task 6) touch entries, as they do today.
- One migration: `transaction_line_id` on `acquisitions`, `acquisition_skips`, `purchase_suggestions`.
- Existing data unchanged: for receipts without line-bound rows every number (steering, blocks, people, control) is identical to before.
- All user facing text in `lang/{de,en,fr,it}/app.php`; `gaeld:check-translations` stays green. No dashes as punctuation in German texts.
- Commits with `--no-verify`, message ends with `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.
- Tests: `/home/gmk/bin/gaeld-wt test <files>`; never broad filters; at the end `gaeld-wt test -p` (whole suite) and `gaeld-wt pruefen`.

## Review Focus

1. An old receipt with several purchase lines and one article without line: its lines are locked as `legacy` (not movable one by one) and still count as before. Test in Task 3.
2. A receipt confirmed general as a whole (entry-level skip), then one line moved to a job: the other cost lines stay general (line skips materialised), the moved one goes to the job. Test in Task 4.
3. Amending an entry with two identical lines that carry different articles: the successor is unclear, the amendment is refused and nothing changes. Test in Task 5.
4. Two requests assigning lines of the same receipt at once: the entry lock serialises them, no second article. Covered by the existing lock; test in Task 4 assigns the same line twice in one batch (rejected as `distinct`).
5. A reversed receipt with a line-bound article: listed with the article until released, only «open» allowed (as spec 014). Test in Task 4.

---

### Task 1: Migration and models

**Files:**
- Create: `database/migrations/2026_11_30_090000_add_transaction_line_to_purchase_decisions.php`
- Modify: `app/Domains/Projects/Models/Acquisition.php`, `AcquisitionSkip.php`, `PurchaseSuggestion.php` (fillable, `line()` belongsTo `TransactionLine`)
- Test: `tests/Feature/Projects/PurchaseLineLinkSchemaTest.php`

**Interfaces:**
- Produces: columns `acquisitions.transaction_line_id` (bigint null, FK `transaction_lines` **nullOnDelete**, index), `acquisition_skips.transaction_line_id` (bigint null, FK **cascadeOnDelete**), `purchase_suggestions.transaction_line_id` (bigint null, FK **cascadeOnDelete**). On both skips and suggestions the unique on `journal_entry_id` is replaced by two partial unique indexes: `(journal_entry_id) where transaction_line_id is null` and `(transaction_line_id) where transaction_line_id is not null`.

- [ ] **Step 1: Write the failing test** `test_decisions_can_hang_on_a_line`: a skip with line A and a skip with line B of the same entry both save; a second skip with line A throws `UniqueConstraintViolationException`; an entry-level skip (null line) next to them saves once, a second one throws. Same pair of asserts for `PurchaseSuggestion`. `Acquisition::create([... 'transaction_line_id' => $lineA])` reads back the id; deleting line A leaves the acquisition with `transaction_line_id === null` and deletes the skip of line A.
- [ ] **Step 2: Run** `gaeld-wt test tests/Feature/Projects/PurchaseLineLinkSchemaTest.php`. Expected: FAIL (unknown column).
- [ ] **Step 3: Write the migration** (`down()` restores the old unique indexes after deleting line-bound skips and suggestions) **and the model changes.**
- [ ] **Step 4: Run the test.** Expected: PASS.
- [ ] **Step 5: Commit** `Purchases: decisions can hang on one line of a receipt`.

### Task 2: Steering takes a line-bound article off its own line

**Files:**
- Modify: `app/Domains/Projects/Services/GeneralCostsService.php`
- Test: `tests/Feature/Projects/GeneralCostsLineTest.php` (uses `BuildsPurchases`)

**Interfaces:**
- Consumes: Task 1 column.
- Produces: unchanged `forPeriod()` shape. New rules: an article with `transaction_line_id` on a cost line takes `min(net, left)` off that line as `at_acquisitions`; on an asset line it takes nothing off any block line. Articles without line keep today's pool: their net less the asset debits of lines **without** a line-bound article, taken off block lines in id order. A person allocation on a line is not charged when that line has a line-bound article, or when the receipt has an article without line (today's rule, now only for those).

- [ ] **Step 1: Write the failing tests**
  - `test_a_line_bound_article_relieves_only_its_line`: receipt with cost lines 6034 80.00 and 6500 20.00 (two blocks), article for person P 20.00 on the 6500 line. Expect `lines[6500]['at_acquisitions'] === '20.00'`, `lines[6034]['at_acquisitions'] === '0.00'`, `in_block` 80.00 and 0.00.
  - `test_an_asset_article_and_a_person_line_both_count`: asset line 1500 1200.00 with line-bound article for P, cost line 6034 50.00 allocated to person Q. Expect `people[Q] === '50.00'` and `AcquisitionService::chargesByPerson` gives P 1200.00.
  - `test_a_line_with_an_article_does_not_also_charge_the_person`: cost line with line-bound article for P and allocation to P: `people` has no P from the allocation.
  - `test_articles_without_line_count_as_before`: the receipt from the existing `PurchaseCarrierAssignTest` mixed case (article without line plus a person allocation on another line) gives the same `forPeriod()` array as on `deployment` (assert the literal values computed once on the old code and written into the test).
- [ ] **Step 2: Run** `gaeld-wt test tests/Feature/Projects/GeneralCostsLineTest.php`. Expected: the first three FAIL, the fourth PASS.
- [ ] **Step 3: Implement** in `forPeriod()`: load acquisitions with `transaction_line_id`; split into `$lineBound[lineId] => net` and the legacy pool; `$onAcquisition` per line = `isset($legacy[entry]) || isset($lineBound[line])`.
- [ ] **Step 4: Run** the new test plus `tests/Feature/Projects/SteeringTest.php tests/Feature/Projects/PlanActualTest.php tests/Feature/Projects/AcquisitionTest.php tests/Feature/Projects/PurchaseCarrierAssignTest.php`. Expected: all PASS.
- [ ] **Step 5: Commit** `Steering: an article on one line relieves only that line`.

### Task 3: One row per purchase line

**Files:**
- Modify: `app/Domains/Projects/Services/PurchaseCarrierService.php` (`purchases()`, `overview()`, `byAccount()`, carrier helpers)
- Modify: `tests/Feature/Projects/PurchaseCarrierTest.php`
- Test: `tests/Feature/Projects/PurchaseLinesTest.php`

**Interfaces:**
- Produces `purchases(string $organizationId, string $from, string $to, ?array $entryIds = null): list<array>`, one row per purchase line (debit on 15 to 17, 4, 6 of a paid receipt, rules of spec 014 for posted, reversed, paid), ordered by date, reference, line id. Row keys: `journal_entry_id`, `transaction_line_id` (int), `line_text` (?string), `date`, `reference`, `description`, `document_url`, `account` (code), `account_name`, `accounts` (`[account]`, kept for suggestions), `has_assets` (bool, asset line), `net` (line debit), `line_gross` (net times receipt gross over receipt net, rounded; the last line of the receipt takes the rest), `receipt_net`, `gross` (receipt gross), `lines` (int, purchase lines of the receipt), `vat_rate`, `carrier`, `lock` (`returned`, `articles`, `split`, `legacy` or null), `acquisition_id` (?int), `reversed`.
- Carrier of a line, first match:
  1. Receipt has articles without line and **one** purchase line: today's receipt logic on that line (articles, `atJob` gives split, locks `returned` and `articles`).
  2. Receipt has articles without line and several purchase lines: every line gets today's receipt carrier, lock `legacy` (or `returned`), `acquisition_id` of the single article if there is one.
  3. Line-bound articles: `carrierOfArticles()` of them; locks `returned`, `articles` (more than one); a job allocation on the same line gives `split`.
  4. Cost line: `carrierOfLines([line])`, else general when a skip exists for the line or for the entry (null line), else open.
  5. Asset line without article: open.
- `overview()` keeps its keys; `open` is a list of line rows; groups and control sum line nets; `byAccount()` uses the row's own account; each row carries `part` (= `net`) and `partial` (`lines > 1`).

- [ ] **Step 1: Write the failing tests** in `PurchaseLinesTest`:
  - `test_each_purchase_line_is_a_row`: receipt with lines 1500 1200.00, 4010 80.00, 6500 20.00, VAT 104.53, paid 1404.53 → three rows, `net` 1200.00 / 80.00 / 20.00, `line_gross` adds up to 1404.53, `lines` 3, all `open`.
  - `test_each_line_has_its_own_carrier`: article bound to the 1500 line for P, 4010 line allocated to job A, skip on the 6500 line → carriers `person:P`, `job:A`, `general`; the overview has three groups and the control difference is `0.00`.
  - `test_an_old_article_on_a_receipt_with_several_lines_locks_them`: article without line on that receipt → three rows with lock `legacy`, carrier from the article.
  - `test_a_receipt_confirmed_as_a_whole_is_general_on_every_cost_line`: entry-level skip, lines 4010 and 6500 → both `general`; an asset line on it stays `open`.
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement.** Adapt `PurchaseCarrierTest` to rows per line (single-line receipts keep their asserts; `test_each_carrier_lists_its_purchases_by_account` now lists the MIXED receipt as two line rows with `partial` true).
- [ ] **Step 4: Run** `PurchaseLinesTest`, `PurchaseCarrierTest`, `AcquisitionReceiptsTest`. Expected: PASS. (`PurchaseCarrierAssignTest` is adapted in Task 4.)
- [ ] **Step 5: Commit** `Purchases: one row per purchase line, each with its own carrier`.

### Task 4: Assign per line

**Files:**
- Modify: `app/Domains/Projects/Services/PurchaseCarrierService.php` (`assign`, `check`, `release`, `apply`, `acquire`)
- Modify: `app/Domains/Projects/Services/AcquisitionService.php` (`save()` stores `transaction_line_id`)
- Modify: `tests/Feature/Projects/PurchaseCarrierAssignTest.php`, `tests/Feature/Projects/PurchaseSuggestionTest.php` (call sites)
- Test: `tests/Feature/Projects/PurchaseLineAssignTest.php`

**Interfaces:**
- Produces `assign(string $organizationId, list<array{journal_entry_id: string, line_id: int|null, carrier: Carrier|null}> $targets, ?int $userId = null): list<array{journal_entry_id: string, line_id: int, carrier: string}>` (previous carriers of the lines that changed). `line_id` null means every **open** line of the receipt. Same transaction and `lockForUpdate` on the entries as today; all or nothing.
- Per line: `release` deletes the line's article (line-bound, or the single article of case 1 in Task 3), clears that line's allocations (`replaceForEntry($entry, [$lineId => []])`), deletes the line's skip; an entry-level skip is replaced by line skips on the receipt's other cost lines that were general only through it. `apply`: job → `[$lineId => [job 100 %]]`; person → `acquire()` with `transaction_line_id`, item `line_text` else description else reference, `net_amount` line net, `unit_price` `line_gross`; general → asset line: owners' article on the line, cost line: line skip. Stored suggestions of decided lines (line-bound or entry-level once no line is open) are deleted. Activity `purchase_carrier` with `line_id`.
- `check()` keys reused; new error `app.purchase_carrier_locked_legacy` for a `legacy` line.

- [ ] **Step 1: Write the failing tests** in `PurchaseLineAssignTest`:
  - `test_three_lines_three_carriers`: the receipt of Task 3; assign 1500 → person P, 4010 → job A, 6500 → general. One article for P on the 1500 line with net 1200.00 and the line text as item; allocation of the 4010 line to A at 100; a skip on the 6500 line. Steering: P drawn +1200.00, A minus 80.00, block 20.00; control difference 0.00.
  - `test_moving_one_line_leaves_the_others`: then move 1500 from P to general → the article now belongs to the owners in equal parts, 4010 and 6500 unchanged.
  - `test_null_line_assigns_every_open_line`: fresh receipt with 4010 and 6500 open, `line_id` null, job A → both allocated; returned previous has two items with their line ids.
  - `test_one_line_of_a_receipt_confirmed_as_a_whole`: entry-level skip, move 4010 to job A → 4010 at A, 6500 still general by its own line skip, entry-level skip gone.
  - `test_a_legacy_line_is_not_moved`: lock `legacy` → `ValidationException`, nothing changed.
  - `test_a_reversed_receipt_with_a_line_article`: only `open` allowed; open releases the article.
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement**, then adapt the call sites in `PurchaseCarrierAssignTest` and `PurchaseSuggestionTest` to the list form (`['journal_entry_id' => ..., 'line_id' => null, 'carrier' => ...]`).
- [ ] **Step 4: Run** `PurchaseLineAssignTest`, `PurchaseCarrierAssignTest`, `PurchaseCarrierTest`, `PurchaseSuggestionTest`, `GeneralCostsLineTest`. Expected: PASS.
- [ ] **Step 5: Commit** `Purchases: assign and move one line of a receipt`.

### Task 5: Links follow their line when an entry is amended

**Files:**
- Create: `app/Domains/Projects/Services/PurchaseLineLinks.php`
- Modify: `app/Domains/Projects/Services/LineAllocationService.php` (public `successorOf()`), `app/Domains/Accounting/Actions/AmendPostedJournalEntryAction.php`
- Test: `tests/Feature/Projects/PurchaseLineLinksTest.php`

**Interfaces:**
- `LineAllocationService::successorOf(array $before, int $oldIndex, array $lines): ?int`: the one new index whose `findPredecessor($before, $lines[$i], $lines)` is `$oldIndex`, null if none or several.
- `PurchaseLineLinks::capture(JournalEntry $entry): array` (per old line index in id order: acquisition ids, skip, suggestion columns) and `relink(JournalEntry $entry, array $captured, array $allocationsBefore, array $rebuilt): void`. Articles move to the successor line; without a unique successor it throws `ValidationException` (`lines` => `app.purchase_line_link_lost` naming the article), which rolls back the amendment. Skips and suggestions are recreated on the successor or dropped.
- In `AmendPostedJournalEntryAction`: `capture()` next to `captureLines()`, `relink()` right after `applyAfterRebuild()`, inside the same transaction.

- [ ] **Step 1: Write the failing tests:**
  - `test_an_article_follows_its_line`: three lines with an article on the 1500 line; amend the text and the date → the article hangs on the new 1500 line.
  - `test_a_skip_follows_its_line`: skip on the 6500 line, amend → skip on the new 6500 line.
  - `test_an_unclear_successor_refuses_the_amendment`: two identical 4010 lines with articles for P and Q; amend so both lines are rebuilt → `ValidationException`, revision and lines unchanged.
  - `test_amending_a_receipt_without_links_is_unchanged`: no line-bound rows → amendment works as before.
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the new test plus `tests/Feature/Accounting/AmendPostedJournalEntryTest.php` (or the amend tests `grep -l AmendPostedJournalEntryAction tests -r` finds). Expected: PASS.
- [ ] **Step 5: Commit** `Purchases: articles and decisions follow their line when an entry is amended`.

### Task 6: API: lines when booking, line on an article, suggestions per line

**Files:**
- Modify: `app/Domains/Api/Requests/StoreJournalEntryApiRequest.php`, `app/Domains/Api/Controllers/JournalEntryApiController.php`
- Modify: `app/Domains/Projects/Requests/AcquisitionRequest.php`, `app/Domains/Projects/Services/AcquisitionService.php` (check the line belongs to the article's receipt and is a purchase line)
- Modify: `app/Domains/Projects/Controllers/AcquisitionApiController.php` (`unassigned` from `PurchaseCarrierService::overview()['open']`, `suggest`/`forget` with optional `line_id`), `app/Domains/Projects/Services/PurchaseSuggestionService.php` (per line: keyed by `transaction_line_id`; stored line suggestion before entry suggestion; history key account plus `line_text` else description; name searched in `line_text` and description)
- Test: `tests/Feature/Api/JournalEntryLinesApiTest.php`, extend `tests/Feature/Projects/PurchaseSuggestionTest.php`

**Interfaces:**
- `acquisitions.*.line`: `integer|min:0`, prohibited in the short form (`gross` plus `vat_code`). The article hangs on the stored line with that request index; its net must equal the line's debit; the line must be a purchase line without a person allocation. `no_acquisition` may now stand with `acquisitions`: then every cost line without allocation and without article gets a line skip; alone it stays the entry-level skip of today.
- Article store/update (web and API): `transaction_line_id` nullable; must be a purchase line of `journal_entry_id`, else 422 `app.acquisition_line_invalid`.
- `PurchaseSuggestionService::forOpen(string $organizationId, int $year, array $openLines): array<int, array{carrier, label, source, reason, author}>` keyed by `transaction_line_id`.

- [ ] **Step 1: Write the failing tests:**
  - `test_a_split_receipt_is_booked_with_its_carriers`: POST with lines 1500 1200.00, 4010 80.00 (allocation job A), 6500 20.00, VAT, bank; `acquisitions` one item `line: 0` net 1200.00 for P; `no_acquisition: true` → 201; carriers of the three lines `person:P`, `job:A`, `general`.
  - `test_line_errors_book_nothing` (data provider): line index of the bank line, net 1199.00, `line` in the short form, article on a line allocated to a person → 422, no entry.
  - `test_an_article_is_hung_on_a_line`: PUT `/api/v1/acquisitions/{id}` with `transaction_line_id` of its receipt → 200, return date kept; a line of another receipt → 422.
  - In `PurchaseSuggestionTest`: `test_a_suggestion_for_one_line`: PUT suggestion with `line_id` → only that line shows it; the other line falls back to history or block.
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run** the new tests plus `PurchaseSuggestionTest`, `AcquisitionTest`, and the existing journal entry API tests that mention `acquisitions` (`grep -rl "no_acquisition" tests`). Expected: PASS.
- [ ] **Step 5: Commit** `API: book a split receipt with its carriers, hang an article on a line, suggest per line`.

### Task 7: Page: lines in «Wer trägt es?» and the article form

**Files:**
- Modify: `app/Domains/Projects/Controllers/PurchaseCarrierController.php` (`items.*.line_id` nullable integer; pairs `journal_entry_id`+`line_id` distinct; undo flash as list), `app/Domains/Projects/Controllers/AcquisitionController.php` (suggestions keyed by line)
- Modify: `resources/js/Components/Projects/PurchaseCarriers.vue`, `resources/js/Pages/Projects/Acquisitions.vue` (field «Zeile» when the linked receipt has more than one purchase line, options from the purchase rows of that receipt)
- Modify: `lang/{de,en,fr,it}/app.php`
- Test: `tests/Feature/Projects/PurchaseCarrierPageTest.php`

**Interfaces:**
- «Zu klären»: one row per open line; lines of a receipt with `lines > 1` sit under a receipt header (date, reference, text, «n Positionen», receipt gross, link to the document), collapsed by default; the header has its own carrier select that sends `line_id: null`. A line row shows `line_text` else description, account, net, suggestion, accept button, select (as today). «Allgemein, tragen alle» holds lines whose suggestion is general.
- «Zugewiesen»: rows per line; text `line_text` else description; `partial` shows «Teil von CHF {receipt_net}»; lock `legacy` shows its text with a link to the acquisitions list.
- New keys: `purchase_positions` («:count Positionen»), `purchase_carrier_locked_legacy`, `purchase_line_link_lost`, `acquisition_line`, `acquisition_line_invalid`.

- [ ] **Step 1: Write the failing test** in `PurchaseCarrierPageTest`: POST `/projects/purchases/carriers` with two items for two lines of one receipt (different carriers) → redirect, both applied, flash `purchase_undo` is a list with `line_id`; posting it back restores both lines.
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement** controller, Vue and texts.
- [ ] **Step 4: Run** the page test, then `gaeld-wt pruefen`, then `gaeld-wt ui --buchhalter /projects/acquisitions` with a UI_EXTRA receipt of three lines (open header collapsed and expanded via `SHOT_CLICK`). Expected: test PASS, checks green, screenshot shows the header with «3 Positionen» and three line rows.
- [ ] **Step 5: Commit** `Purchases: the page assigns and moves lines, an article can be hung on a line`.

### Task 8: Whole suite and the existing data

**Files:** none in the repository; scripts in the scratchpad.

- [ ] **Step 1: Run** `gaeld-wt test -p` into a log. Expected: everything green except the known date-bound `RevertInvoiceToDraftTest::test_a_settled_period...`; any other failure is fixed before going on.
- [ ] **Step 2: Existing data unchanged.** Restore the latest pre-rollout dump into a worktree database, run a read-only script printing `SteeringService` people and jobs, `GeneralCostsService::forPeriod` blocks and people, and the purchase control for 2026 once on `deployment` and once on this branch. Expected: the two outputs are identical except that the control now counts lines (same totals).
- [ ] **Step 3: Record** the result in the ledger.
