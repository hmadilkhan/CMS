# CLAUDE.md

Guidance for working in this repository. Read this first; it captures what is not obvious from a single file.

## What this project is

A **Laravel 10 CRM for a solar-energy installation company** (PHP 8.1+). It manages
solar installation projects end-to-end: customers, projects moving through department
"lanes", tasks, service tickets, site surveys, finance/profitability, sub-contractors
and sales partners, an equipment catalogue (inverters/modules/batteries), an email/IMAP
module, and reporting.

Stack & key packages:
- Laravel 10, **Livewire 3** (dashboards, reports, charts), Blade + **Tailwind/Alpine** (Vite).
- **spatie/laravel-permission** (roles/permissions), **spatie/laravel-activitylog** (audit/`activity_log`).
- `barryvdh/laravel-dompdf` + `setasign/fpdf` (PDFs), `maatwebsite/excel` (exports),
  `webklex/laravel-imap` (email fetch), `spatie/laravel-google-calendar`, `lab404/laravel-impersonate`.
- Frontend build: `npm run dev` / `npm run build` (Vite). Tests: PHPUnit (`phpunit.xml`), Dusk for browser.

Conventions: PSR-4 `App\` → `app/`. Service classes in `app/Services`, Livewire in
`app/Livewire`, Eloquent models in `app/Models`. Match surrounding code style; run
`./vendor/bin/pint` before finishing PHP changes.

---

## ⭐ The AI Chatbot — "SolenAssist"

This is the centerpiece feature and the most intricate subsystem. It is a **read-only,
role-aware natural-language assistant** over the CRM database. Users ask questions in
English or Roman-Urdu (or mixed) and get back text, tables, cards, or counts. It speaks
the solar domain (NTP, PTO, HOA, AHJ, MPU, COC, meter spot, lanes, etc.).

**Hard security invariants (never violate):**
- **Read-only.** No INSERT/UPDATE/DELETE/DDL ever. Write-intent questions are rejected up front.
- **OpenAI never executes SQL.** The model returns *structured JSON plans* or *candidate SQL strings*; Laravel validates, scopes, and executes them. Generated SQL is always SELECT-only, passed through validators, and `LIMIT`-capped (≤100).
- **Everything is allowlisted** in `config/ai_schema.php` (59 tables) — tables, columns, searchable columns, relationships, sensitive columns, access rules. The model can only see/use what is listed.
- **Role-based row + column scoping** is applied server-side before execution. Never widen a scoped user's visibility.
- Secrets (password, remember_token, api_token, tokens, etc.) must never be added to `allowed_columns`.

### Request flow (entry points)

- Routes: `routes/web.php` lines ~77–84, gated by `can:SolenAssist` + `throttle:ai_chat`; `send`/`retry` also pass `ai.daily.limit` middleware (`App\Http\Middleware\AiDailyLimit`).
- Controller: `app/Http/Controllers/AiChatController.php` — `index/show/send/rename/destroy/retry/feedback`. Thin; delegates to `AiChatService`.
- Persistence: `ai_chats`, `ai_chat_messages`, `ai_query_logs`, `ai_query_feedback`, `ai_query_examples` (migrations `2026_05_26_*`, `2026_05_27_*`). Conversation continuity uses OpenAI's `previous_response_id` stored on the chat (`openai_response_id`).

### Orchestration — `app/Services/AiChatService.php` (the brain)

`send()` → `respondToMessage()` → optional **multi-intent decomposition** (`looksCompound`/`decompose` splits "X and also Y" into self-contained questions via the LLM) → `routeSingle()`.

`routeSingle()` tries cheap deterministic fast-paths first (no/low OpenAI cost), falling through if a gate can't confidently resolve:
1. **Help** request → static capabilities text.
2. **Bare project code** ("1048", "SS-001") → project-detail summary.
3. **Obvious greeting / social** → general chat (skip planner).
4. **Field/term explanation** ("what is PTO?", "meter_spot_result kya hai?") → `AiFieldDictionaryService` (deterministic, permission-aware, no OpenAI cost).
5. **Named project detail** ("summary of <project>") → `AiProjectLaneService::getProjectDetail` + per-department lane table.
6. **"Who moved project X" / move history** → answered from `activity_log` directly (correct `subject_type` + code→id, which AI SQL gets wrong).
7. Everything else → **`handleQueryPlan()`** (the full CRM pipeline).

### The hybrid query pipeline — `handleQueryPlan()`

```
User message
  → AiQueryPlannerService::plan()      (structured JSON plan via OpenAI sql_model)
  → branch on plan.intent / plan.mode:
       • project_lane_movement / _summary → AiProjectLaneService (named query, bypasses SQL pipeline)
       • intent=unknown & mode=unsupported → general chat fallback
       • mode != 'fixed_action' (data_explorer) → AI TEXT-TO-SQL first
       • mode = 'fixed_action' (curated report) → STRUCTURED builder first
  → AiAnswerFormatterService::format()  (LLM turns rows into a friendly answer)
  → persist assistant message + AiQueryLog + AiQueryExample
```

Two execution engines, chosen by plan mode, with **fallbacks between them**:

**A. Structured pipeline (curated / fixed_action reports):**
`AiPlanValidatorService::validate` → `AiEntityResolverService::resolve` (resolves
customer/project/department/user names; asks for clarification on multiple matches,
not-found on none) → `AiSafeQueryBuilderService::build` (wraps `AiSqlBuilderService`)
→ `AiSqlValidatorService::validate` (SELECT-only, blocked keywords) →
`AiQueryExecutorService::execute` (runs on read-only connection).

**B. Text-to-SQL (open-ended / data_explorer):** `AiTextToSqlService::generate` asks the
strong model to write SQL constrained to the per-user allowed schema, then **one
self-correcting retry** feeds the real DB error back (`regenerate`). Server enforces:
soft-delete `deleted_at IS NULL`, `LIMIT`, SELECT-only, table/column allowlist, finance guard.

**Cross-fallbacks (important for "why did it still answer" reasoning):**
- data_explorer tries Text-to-SQL first; if it fails, falls to the structured builder.
- structured pipeline falls to Text-to-SQL when: plan can't validate, entity resolution needs clarification, execution fails, **or** a curated query returns empty/`count=0` *for a full-access user* (likely a mis-route — gated to unscoped users so scoped roles never gain visibility).
- If everything fails → graceful **general chat** (`handleGeneralChat`) using OpenAI with assistant instructions.

### The planner — `app/Services/AiQueryPlannerService.php`

- Big file (~2500 lines). Produces a **hybrid plan**: `mode` (`fixed_action | data_explorer | clarification_required | unsupported`), `confidence`, `intent`, `tables`, `columns`, `filters`, `group_by`, `requires_finance_access`, etc. JSON-schema-constrained (`jsonSchema()`).
- Pre-OpenAI shortcuts: `isWriteOperationQuestion` (block writes), `isFollowUpReference` + `buildFollowUpPlan` (resolve "those projects", "in me se" against previous context), `inferKnownPlan` (keyword router for lane queries, user+role lists, named project/acceptance summaries, finance/profitability/transaction reports, date-range extraction).
- `instructions()` holds the **domain prompt**: solar term→column mappings (e.g. "PTO" → `pto_submission_date`/`pto_approval_date`, "ghost" → Pre-Inspection Lane), module hints, activity-log rules, answer-type guide, security rules. If you change schema/columns, update these mappings too.
- `sanitizePlan()` re-checks every table/column/filter against `AiSchemaService` + `AiPermissionService` and returns a permission-denied plan on violation. Confidence < 0.65 → rejected/clarification.
- A second pass retries when the first plan is `unknown` but the question `looksLikeCrmDataQuestion`.

### OpenAI client — `app/Services/OpenAiService.php`

- Calls the **OpenAI Responses API** (`/v1/responses`), not chat completions.
- `createResponse()` = free-form assistant (uses `buildAssistantInstructions` — the SolenAssist persona + full solar domain knowledge + per-role capability description). `createJsonResponse()` = JSON-schema-constrained output for planner/Text-to-SQL, with a retry-on-invalid-JSON loop and a model-downgrade fallback.
- **Two models**: `services.openai.model` (default `gpt-4.1-mini`, cheap path) and `services.openai.sql_model` (`gpt-4.1`, used by planner + Text-to-SQL where accuracy matters). `sqlModel()` returns the latter.

### Row scoping & permissions (security core)

- `AiRowScopeService` — single source of truth for project row-access; **mirrors `App\Services\ProjectService::projectQuery()`** so the assistant scopes exactly like the rest of the CRM. `hasUnscopedAccess()` = Super Admin / Admin / finance-capable. Provides `applyProjectScope()` (lazy subqueries for the structured builder) and `projectScopeSql()`/`allowedProjectIds()` (inline IDs spliced into Text-to-SQL via the `__PROJECT_ACCESS_SCOPE__` token — scoped Text-to-SQL is refused if it isn't project-centric or omits the token).
- `AiPermissionService` / `AiAccessPolicyService` — table/column/finance/profitability access by role, delegating to the CRM permission service.
- Role tiers: **Super Admin/Admin** = all; **Finance** = finance + project/customer context; **Manager** (+ Sales/Sub-Contractor Manager) = department/team; **Employee/Sales Person/Sub-Contractor User** = own assigned projects/tickets/tasks.

### Supporting services (`app/Services/Ai*`)

- `AiSchemaService` — reads `config/ai_schema.php` (allowed tables/columns/relationships/access rules).
- `AiPlanValidatorService`, `AiSqlValidatorService`, `AiSqlParserService` — validation layers (modes, blocked keywords, SELECT-only, no UNION/subquery-in-FROM).
- `AiSafeQueryBuilderService` → `AiSqlBuilderService` / `AiGenericQueryBuilderService` / `AiDynamicSqlBuilderService` — build SQL from structured plans with scoping + soft-deletes.
- `AiEntityResolverService` — name → record resolution + clarification/not-found.
- `AiQueryExecutorService` — executes on the read-only connection, returns rows/row_count/errors.
- `AiAnswerFormatterService` — LLM formats result rows into the user-facing message (text/table/card).
- `AiFieldDictionaryService` — deterministic field/term explanations from `config/ai_field_dictionary.php`; also supplies `guidanceFor()`/`contextFor()` grounding.
- `AiProjectLaneService` — named queries for lane movement, per-department totals, project detail, and move/activity history.

### Config & env (AI)

- `config/ai.php` — write-block toggle, schema knobs (`archived_department_id`, `max_query_limit`), `project_detail.lane_delay_days`, security limits (daily/per-minute caps, query timeout, cache TTL).
- `config/ai_schema.php` — the table/column allowlist (security-critical; review on every migration).
- `config/ai_field_dictionary.php` — human explanations of fields/terms.
- `config/ai_eval.php` — evaluation cases.
- `config/services.php` → `openai` block. Env: `OPENAI_API_KEY`, `OPENAI_MODEL`, `OPENAI_SQL_MODEL`, `OPENAI_MAX_OUTPUT_TOKENS`, `OPENAI_TIMEOUT`, `AI_READONLY_DB_CONNECTION`, plus `AI_*` limits. Production should use a **SELECT-only DB user** for `database.connections.ai_readonly`.

### Tooling & docs

- `php artisan ai:eval [--user=ID] [--show] [--keep]` — regression/coverage suite (`AiEvalCommand`, cases in `config/ai_eval.php`). Supports multi-turn chains so follow-up context is tested. **Run this after changing AI routing/planning.**
- `php artisan ai:schema-audit [--json]` — audits `ai_schema` + `ai_field_dictionary` against the live DB (catches drift after migrations).
- `php artisan ai:profile-report [--days=7] [--json]` — aggregates the Phase-0 profiling data (latency split, OpenAI round-trips/question, engine mix, fallback rate, repeat-question rate) from `ai_query_logs`. `ai:eval --profile` prints per-case timing. Profiling is pure observability, gated by `AI_PROFILING` (default off) → `config('ai.profiling.enabled')`; collected by `App\Services\AiProfiler` (request-scoped), recorded in `OpenAiService` (OpenAI ms/tokens) + `AiQueryExecutorService` (DB ms) + stage labels in planner/text-to-sql/formatter, persisted to `ai_query_logs` (`openai_calls`, `openai_ms`, `db_ms`, `engine`, `fallbacks`, `stage_timings`, `question_hash`). See `docs/ai-profiling-plan.md`.
- Docs: `docs/ai-chat-configuration.md`, `docs/ai-query-planner.md`, `docs/ai-profiling-plan.md`. Frontend view: `resources/views/ai-chat/index.blade.php`.

### When modifying the AI subsystem

1. Adding a table/module → edit `config/ai_schema.php` (model, table, allowed/searchable columns, relationships, sensitive_columns, access_rule), then update planner `instructions()`/`moduleHints()` mappings, run `ai:schema-audit`, add an `ai_eval` case, run `ai:eval`.
   - ⚠️ **Low-privilege roles use a hardcoded table list.** `AiPermissionService::canAccessTable` grants Manager-tier roles by `access_rule`, but **Employee / Sales Person / Sub-Contractor User** are gated by an explicit `in_array($table, [...])` allowlist (the `projects/tasks/service_tickets/...` block). A new `project_access` table is auto-visible to Managers but **NOT** to these roles unless you also add it to that hardcoded list. Update both places.
2. Never add credential columns to `allowed_columns`; mark finance/profitability columns sensitive.
3. Preserve the two invariants: *OpenAI never executes SQL* and *scoping is applied server-side*. Any new SQL path must go through the validators + `AiRowScopeService`.
4. Keep English + Roman-Urdu handling — keyword lists and prompts are bilingual by design.

### Performance, profiling & ongoing optimization work

A **measure-first** optimization effort is underway. Read this before touching the AI latency path.

**Phase 0 — Profiling (DONE, keep it).** Pure observability, gated by `AI_PROFILING` (default off) → `config('ai.profiling.enabled')`.
- `App\Services\AiProfiler` (request-scoped, bound in `AppServiceProvider::register`) collects per-stage wall time, OpenAI round-trips/tokens, DB time, engine, fallbacks. No-op when the flag is off (≈ a boolean check).
- Recorded by `OpenAiService` (OpenAI ms/tokens + `attempts`/`duration_ms` in its return), `AiQueryExecutorService` (DB ms), and one-line `stage('…')` labels in planner / text-to-sql / formatter. `AiChatService::routeSingle` resets per question, tags engine/fallbacks, and persists via `profileColumns()`.
- Persisted to `ai_query_logs` columns: `openai_calls`, `openai_ms`, `db_ms`, `engine`, `fallbacks`, `stage_timings` (json), `question_hash`.
- Inspect: `php artisan ai:eval --profile` (per-case timing) and `php artisan ai:profile-report [--days=N] [--limit=N]` (aggregate: p50/p95 latency, avg round-trips, OpenAI/DB/PHP split, engine mix, fallback + repeat-question rate, per-stage p50/p95). See `docs/ai-profiling-plan.md`.

**Formatter fix + optimization (DONE).** Two linked changes — do not regress them:
1. `OpenAiService::createJsonResponse` now guarantees the literal word "json" appears in the **input** whenever it falls back to `text.format` = `json_object` (no `json_schema` given). The Responses API 400s otherwise, and the `instructions` field does not satisfy it. This bug had made the answer formatter throw on *every* call, silently returning canned fallback text (e.g. "Here are the matching CRM results.") instead of real summaries.
2. `AiAnswerFormatterService::format` is now **deterministic-first + trimmed**: rows/columns/cards always come from the executed query (`fallbackAnswer`, the same logic that passes eval); report intents (profitability/forecast/override/transaction) and empty results skip the LLM entirely; everything else gets ONE friendly sentence via `generateMessage`, which sends only `row_count` + ≤5 sample rows (never the full result set) under a strict `json_schema`. **Never send full result rows to the formatter again.** Removed dead methods: `instructions`, `normalizeAnswer`, `emptyAnswer`, `examples`.
3. **Count value extraction is alias-agnostic** (`AiAnswerFormatterService::extractCountValue`). Count answers previously read the fixed key `$rows[0]['aggregate']` — fine for the structured builder (which aliases counts `aggregate`) but Text-to-SQL aliases them arbitrarily (`project_count`, `total_projects`, …), so the value came back 0 and the assistant wrongly said "no projects" for a non-zero count. The helper now reads known aliases, then any `*count*/*total*` column, then the first numeric value. This surfaced when the routing fix sent count questions to Text-to-SQL; counts now work regardless of engine/alias.

**Measured baseline after the formatter optimization** (admin user, profiled eval, ~54 questions):
- Total latency p50 ≈ 5.6s, p95 ≈ 18s. Avg OpenAI calls ≈ 1.4 (max 3) — *low*, so "merge planner+text-to-sql" is NOT justified.
- Formatter p50 ≈ 2.0s / p95 ≈ 3.8s (was 9.3s / 81s before trimming). Reports skip it (0 calls).
- **The bottleneck is now the planner** (`AiQueryPlannerService::plan`, gpt-4.1): p50 ≈ 3.65s, **p95 ≈ 11.7s**, big variance. Repeat-question rate ≈ 9%.

**Guiding principle:** speed never at the cost of accuracy. Do NOT reintroduce brittle keyword→intent matching, keyword-based schema pruning, or a planner model downgrade unless `ai:eval` proves it safe. Every change: run `ai:eval` before/after.

**Planner latency (DONE).** Was the top bottleneck after the formatter work (gpt-4.1, p50 ≈ 3.65s, p95 ≈ 11.7s).
- **A — Plan cache (implemented):** `AiQueryPlannerService::plan` caches the sanitized plan for an identical normalized question, keyed by a permission signature (roles + finance + profitability access), gated to empty conversation memory and usable intents only. On a hit it skips the gpt-4.1 planner call and returns `syntheticOpenAiResponse()`. The plan holds no user-specific row data (scoping is applied downstream), so it never widens access. TTL: `config('ai.planner.cache_ttl')` (`AI_PLANNER_CACHE_TTL`, default 6h; 0 disables). Verified: repeated question planner ms ≈ 6000 → ≈ 10 (call skipped), 40/40 eval still pass.
- **B — Few-shot trim (minimal):** removed one exact-duplicate `employee_department_list` example. Aggressive trimming was **declined** — the few-shot examples are a minority of the planner prompt (the 59-table schema dominates) and they aid accuracy; trimming them is not worth the accuracy risk, and schema pruning is off-limits.

**Routing flake fix (DONE).** Root cause: for "details of all deal review department projects" the LLM planner returned `filters: []` (it never captured the department filter into the structured plan) AND non-deterministically set `mode` to `fixed_action` vs `data_explorer`. On `fixed_action` the question went structured-first, which only sees `plan['filters']` (empty) → returned all rows (100). On `data_explorer` it went Text-to-SQL first, which reads the raw question, writes the `WHERE departments.name='Deal Review'` itself → correct 4 rows.
- **Fix:** in `AiQueryPlannerService::legacyPlanFromHybrid` the LLM-planner success branch now forces `'mode' => 'data_explorer'` (was the LLM's own mode). Every free-form LLM-planned question runs Text-to-SQL first; the structured builder remains the fallback. Curated `inferKnownPlan` reports keep `fixed_action` (tagged separately in `withHybridMetadata`), so curated reports are unaffected. This removes the non-determinism at its source and matches the project's principle (Text-to-SQL for free-form, structured/keyword only for curated). Verified: 6/6 runs now return 4 rows via text_to_sql (was intermittently 100).

**Text-to-SQL domain grounding (DONE).** `AiTextToSqlService::domainGrounding()` injects real values for the CRM's two most ambiguous query terms (cached 30 min via `distinctColumn()`, non-sensitive reference data):
- **department vs sub_department** — text-to-sql looked for the "Deal Review" DEPARTMENT inside `sub_departments` → 0 (or ignored it → 372). Grounding lists `departments.name` / `sub_departments.name` values and says to match a named lane against whichever table contains it. "Deal Review" is a department. Verified: returns 4 consistently.
- **status** — "projects by status" was grouping by `departments.name` aliased as "status" (showing lanes, not statuses). Grounding states a project has no status column; its status is `tasks.status` (In-Progress/Hold/Completed/Cancelled) joined `tasks.project_id = projects.id AND tasks.department_id = projects.department_id` (current-department task = one per project), and to NEVER alias a department as status. Verified: "Projects by status" / "projects status wise" now return real statuses.

These groundings are needed because the routing fix sends free-form questions to Text-to-SQL, which must know domain nuances the structured planner examples used to encode. Add new grounding here when a domain term is consistently misread.

**UX + caching enhancements (DONE).** Four additive features, each verified:
1. **Text-to-SQL result caching** — `AiTextToSqlService::generate` caches generated SQL keyed by question_hash + permission signature, **only for unscoped (admin/finance) users** (scoped users splice user-specific project IDs into SQL → never cached), gated to empty conversation memory. `config('ai.text_to_sql.cache_ttl')` (`AI_TEXT_TO_SQL_CACHE_TTL`, 6h). Combined with the plan cache, a repeated admin question can run with 0 OpenAI calls. Verified.
2. **CSV / PDF export** — `AiChatController::export` (route `ai-chat.export`, `GET /ai-chat/messages/{message}/export/{format}` where format∈csv,pdf). Reads the already-stored, already-scoped answer rows from message metadata (no query re-run → can't leak more than the user saw). CSV via `streamDownload`+`fputcsv` (quoting safe), PDF via dompdf `ai-chat.export` view. Buttons in the assistant action bar (Blade + JS) when the answer is a table with rows.
3. **Follow-up chips** — `AiAnswerFormatterService::generateMessage` now returns `{message, suggestions[]}` from the SAME single LLM call (no extra round-trip); suggestions stored on `answer['suggestions']`, rendered as clickable `.followup-chip` buttons (Blade + JS, delegated click → fills input + submits). Only on non-empty, non-report answers.
4. **Inline charts** — grouped/aggregate table answers (one numeric + one label column, 2–30 rows, "Total" row excluded) render an ApexCharts bar chart. ApexCharts bundle added to `layouts.ai-chat`. Chart data passed via a nested `<script type="application/json">` (JSON_HEX_* flags) to avoid attribute-quoting bugs; `initCharts()` is fully defensive (removes the mount on any non-chartable/malformed/error case, never breaks the page). Works for both server-rendered (on load) and freshly-appended messages.

Note: the ai-chat view renders messages in BOTH Blade (initial load) and JS (`appendMessage`/`renderAnswer`, new messages) — any answer-rendering change must be made in both, kept consistent. No Tailwind rebuild needed (reused existing classes).

**All optimization + enhancement items are DONE** (profiling, formatter fix+optimize+count-extraction, planner plan-cache, routing flake, Text-to-SQL department grounding + result caching, CSV/PDF export, follow-up chips, inline charts). Deliberately NOT done (by choice): streaming responses, and planner schema-pruning / model-downgrade (accuracy risk). Targeted fixes were verified individually; run a full `php artisan ai:eval` after OpenAI quota resets to confirm 40/40. Re-run `ai:eval` after any AI change to confirm no regression.

### QA round — bug fixes & hardening (DONE, keep these)

A QA pass (scan + live probing as different roles) found and fixed the following. All verified with `php artisan ai:eval` → **40/40**, and individually re-probed.

**Security (the big one):**
- **Text-to-SQL column allowlist (was missing).** `AiTextToSqlService::run()` validated tables but NOT columns — the "everything is allowlisted: columns" invariant held only for the structured engine, yet Text-to-SQL is the *primary* engine after the routing flake fix. Added `AiTextToSqlService::validateColumns()`: every qualified `table.column` ref must pass `AiPermissionService::canAccessColumn` (blocks secrets + finance/profitability cols a user can't see), plus a `SECRET_COLUMN_DENYLIST` backstop for unqualified credential columns. Verified the existing schema keeps `id`/FK columns in `allowed_columns`, so the check never false-rejects valid joins.
- **No table aliases in Text-to-SQL** (`buildInstructions` rule). Aliases broke the server-side soft-delete + row-scope injection (which use real table names). Outer/main tables must use full names; aliases allowed ONLY inside correlated subqueries (needed for the latest-task pattern below). `AI_READONLY_DB_CONNECTION=ai_readonly` is already set in `.env` (write-protection is real, not just regex).

**Accuracy bugs (all rooted in project↔task one-to-many + count-vs-list routing):**
- **Status counts inflated** ("projects by status" summed 419 > 372 total). A project has many tasks, so a plain `JOIN tasks` over-counts. Fixed BOTH engines to pin to each project's LATEST task: structured `AiSqlBuilderService` (`project_status_count` + `project_status_summary`) adds `whereRaw('tasks.id = (select max(lt.id) from tasks as lt where lt.project_id = projects.id and lt.deleted_at is null)')`; Text-to-SQL `domainGrounding()` (status section, cache key bumped to `_v3`) instructs the same latest-task subquery. **Canonical rule: a project's status = the status of its latest (`MAX(id)`) task.**
- **Duplicate rows in stage lists** ("projects in permitting stage" showed each project twice). Model spuriously joined `tasks`. Grounding now says: to LIST/COUNT projects in a lane/stage, filter `projects.department_id → departments.name` directly, do NOT join `tasks` (use `DISTINCT`/`COUNT(DISTINCT projects.id)` if you must).
- **"Top N highest/lowest" ignored sort+limit** (curated `project_financing_summary` returned 100 unsorted). Added a ranking guard in `AiQueryPlannerService::inferKnownPlan`: finance questions containing a superlative (`highest|lowest|top|most|…`) skip the curated report and fall to Text-to-SQL (which writes `ORDER BY … LIMIT N`).
- **"How many <status> projects" returned a capped list framed as a count** (said "100" when real = 319). Added `project_status_filter_count` intent: a tightly-guarded `inferKnownPlan` branch (only fires on a bare "how many/kitne + project + task-status"; defers anything with a date/department/location/milestone qualifier to the LLM/TTS) → structured builder does `count(*)` with the latest-task pin + `tasks.status` filter.

**Multi-intent decompose (flaky → deterministic):** `AiChatService::decompose()` got NO conversation context, so split parts kept an unresolved "this project" and relied on probabilistic downstream resolution (≈50% flaky). Now `respondToMessage` passes `buildConversationMemory(...)` into `decompose()`, and the prompt resolves references to the concrete subject (real project name) up front → each sub-question is self-contained → deterministic.

**Sibling-project precision (named follow-up leaked siblings):** "financing details of this project" for "Yunjiao-Guan - 61st Ave" returned 3 rows — the customer "Yunjiao-Guan" has 3 projects (`… - 61st Ave`, `… - Burlwood`, `… - Amador St`) and the filter was a loose `project_name LIKE '%Yunjiao-Guan%'`. Two truncation points fixed: (1) `AiQueryPlannerService::extractProjectReferenceFilter` now also captures a trailing ` - <address/unit>` segment after the hyphenated name (so the filter targets the SPECIFIC project, not every sibling), trimming trailing punctuation; (2) `decompose()`'s prompt now keeps the EXACT, COMPLETE name including the address/unit suffix (never shortens "Yunjiao-Guan - 61st Ave" to "Yunjiao-Guan"). Verified: financing follow-up now returns the single asked project; 40/40 eval. (A bare customer name like just "Yunjiao-Guan" still legitimately matches all siblings — that's intended.)

**UI rendering (`resources/views/ai-chat/index.blade.php`):**
- **Multi-intent answers dropped in the UI.** The send (and retry) JS rendered only `data.messages[last]`, so a compound message's earlier reply (e.g. financing) was in the DB but never shown — only the last part (tasks). Added `appendNewAssistantMessages()` which renders EVERY assistant reply after the latest user message. (Blade initial-load already rendered all messages, so this only affected live append.)
- **Wide single-entity results made readable.** A 1–3 row × >5 column result (e.g. one project's financing) rendered as a horizontally-scrolling table. Now rendered as stacked label/value cards via `renderRecordCards()` (JS) + matching Blade branch; the auto-chart is suppressed for these. Kept JS + Blade consistent (per the note above).

**Gotchas / learnings (important):**
- **`php artisan view:cache` does NOT lint the compiled PHP** — it only does the Blade→PHP transform, so a structural bug that produces invalid PHP still reports "cached successfully". To actually validate a Blade change, compile then `php -l` the files in `storage/framework/views/*.php`.
- **Never use inline `@php($x = …)` in a view that also has `@php … @endphp`
  blocks** (e.g. `projects/show.blade.php`): Blade pairs the inline one with a
  later `@endphp`, and the compiled file fails with "unexpected end of file".
  Use a block. `view:cache` still reports success - `php -l` the compiled file.
- **Avoid `@php … @endphp` blocks containing a `//` comment** — it breaks Blade's `@php`→`<?php` conversion (opening `@php` stays literal), cascading into "unexpected endif". Prefer inline `@if(<expr>)` conditions and `{{-- --}}` Blade comments.
- **Role reality:** `Employee` (and other scoped roles) have NO finance access, so financing/contract-amount answers are correctly blocked for them — "only tasks showed" is by-design scoping, not a bug. Finance data needs Admin/Super Admin/Finance.
- **The eval asserts the LAST assistant message of a step**, so a multi-intent test's final clause must reference data that exists for the test project (Yunjiao-Guan has financing + tasks but no logs).
- Added **`php artisan ai:eval --filter="<text>"`** to run only cases whose label contains the text (fast iteration on one case).
- **phpMyAdmin shows ALL rows including soft-deleted ones** (`deleted_at IS NOT NULL`). The app always filters `deleted_at IS NULL`. When testing a "missing data" scenario by manually setting a value to NULL in phpMyAdmin, first confirm the row is not soft-deleted — otherwise the app correctly excludes it and returns 0 results, which looks like a bug but isn't.
- **0-row result ≠ query failure.** When all records have the requested field filled, a "missing X" query correctly returns 0 rows. Always verify actual DB data before assuming the SQL is wrong.

### Second QA pass — routing & filter bugs (DONE, keep these)

**Financing method grouping mis-routed (DONE):**
- `inferKnownPlan` in `AiQueryPlannerService` was too greedy: any question with both "project" + "financing" keywords was routed to the curated `project_financing_summary` flat-list report, even when the user asked for a *grouped* breakdown ("Show projects as per Financing methods").
- **Fix:** added `$wantsFinanceGrouping` detection — regex for `method(s)`, `option wise`, `method wise`, `finance/financing wise`, `finance/financing type`, or `per/by financing` skips the curated route and falls to Text-to-SQL, which writes the correct `GROUP BY finance_options.name` query.
- **Domain grounding added:** `AiTextToSqlService::domainGrounding()` now includes a "Financing method" section (cache key bumped to `_v4`): lists real `finance_options.name` values, the join path `projects → customers → customer_finances → finance_options`, and a canonical `GROUP BY` example with `COUNT(DISTINCT projects.id)`.

**NULL / missing-data filter bug (DONE) — affects ALL "where X is missing" questions:**
- `AiGenericQueryBuilderService::applyFilters` (handles `crm_list`, `crm_count`, `crm_group_summary` intents) had no null handling: `{operator:"=", value:null}` fell to the `default` match arm → `where('phone', '=', null)` → SQL `WHERE phone = NULL` (always false in MySQL). `AiSqlBuilderService` had the correct `whereNull` logic but it was never ported to the Generic builder.
- **Fix (3 files):**
  1. `AiGenericQueryBuilderService::applyFilters` — added explicit null guards BEFORE the match block: `is_null` operator or `= null` value → `whereNull`; `is_not_null` or `!= null` → `whereNotNull`.
  2. `AiSqlBuilderService::applyFilters` — same guards extended to also handle the new explicit `is_null`/`is_not_null` operators.
  3. `AiQueryPlannerService::jsonSchema()` — added `is_null` and `is_not_null` to the filter operator enum (was only `=, !=, >, >=, <, <=, like, in, between`). Added a **NULL / MISSING DATA FILTERS** instructions block with concrete examples so the LLM knows to use `operator:"is_null"` for "missing/empty/not filled" questions.

**0-row result showed misleading "Did you mean these fields?" guidance (DONE):**
- `AiChatService::handleQueryPlan` appended `AiFieldDictionaryService::guidanceFor()` to EVERY 0-row result. `guidanceFor()` scans the question for column names — so "Customers whose phone is missing" returned "Did you mean one of these fields? phone (Customers), phone (Employees)…" even though the query ran perfectly and correctly found 0 matches.
- `guidanceFor()` is for intent-unknown failures (line ~630), NOT for successful queries with no matching data.
- **Fix:** removed `guidanceFor()` from the 0-row branch (line ~639). A clean, honest message is shown instead: *"No records found matching your request. The data may not exist yet, or try adjusting your filters."*

**Eval suite now at 44 cases** (was 40 → 41 after financing fix → 43 after null fixes → 44 after short-prompt variant). Run with `php artisan ai:eval --filter="<text>"` for a single case.

---

### Third QA pass — security & correctness hardening (DONE, keep these)

A focused QA + verification pass (commit `a9fed1e`) over the chatbot's controller / middleware / parser layers. Each finding was confirmed against the live code before fixing; two reported issues were retracted on verification (see notes).

**Security:**
- **CSV / formula injection in export (`AiChatController::export`).** The CSV stream wrote raw DB values via `fputcsv` with no escaping, so a cell beginning `=`, `+`, `-`, `@`, tab or CR would execute as a formula when the file is opened in Excel/Sheets (data exfiltration / DDE). **Fix:** a `$sanitize` closure prefixes a single quote `'` to any such value (applied to headers and rows). The PDF path is unaffected (dompdf renders, doesn't evaluate formulas).
- **Daily-limit race condition (`AiDailyLimit`).** The cap was a read-then-write (`Cache::get` → check → `Cache::put`), a TOCTOU race: two concurrent requests both read the same count and slip past the limit. **Fix:** wrap the check-increment in an atomic per-user `Cache::lock(...)->block(3)`, released BEFORE `$next()` (so it never serialises the slow OpenAI call); fail-open on `LockTimeoutException`. Verified the `file` cache driver implements `LockProvider`, so locks are real here. NOTE: a plain `Cache::increment()` is NOT atomic on the file driver — the lock is required.
- **Text-to-SQL parser gaps (`AiSqlParserService`).** (1) `hasMultipleStatements` checked the RAW sql for `;`, so a legit value like `'Smith; Inc'` was wrongly rejected as multi-statement — now strips string literals first (matching the keyword-check above it). (2) Added `intersect` / `except` to `BLOCKED_KEYWORDS` (MySQL 8 set operators; low risk, completeness).

**Correctness / UX:**
- **`handleHelpRequest` had no transaction (`AiChatService`).** Its three writes (message + log update + chat update) weren't wrapped, unlike every sibling handler — a mid-way failure could leave the message stored while the query log stayed `pending`. Now wrapped in `DB::transaction`.
- **Field-dictionary guidance on entity clarification (`AiChatService::handleQueryPlan`).** When entity resolution asks the user to disambiguate (`clarification_required` / `not_found`, intent forced to `unknown`), `guidanceFor()` was still appending "Did you mean these fields?" noise. Now skipped for those two modes; still shown for genuinely unrecognised questions.
- **Cleanups:** removed the redundant `' and also '` compound cue (already a superset of `' also '` in `looksCompound`); removed the `exists:ai_chats,id` rule on `send` (it 422'd only when absent, leaking whether another user's chat id exists — `findUserChat` already 404s on missing OR unowned, so both cases are now a uniform 404).
- **Docs:** removed stray `</content>` / `</invoke>` tool-call tags accidentally committed at the end of this file; added the low-privilege hardcoded-table-list note under "When modifying the AI subsystem".

**Retracted on verification (NOT bugs):** (a) "`profit_margin` formatted as currency" — no bare `profit_margin` column exists; the only one is `profit_margin_percent`, correctly caught by `isPercentColumn` first. (b) The daily-limit fix was initially proposed as `Cache::increment()` — corrected to a lock after confirming the file driver's increment isn't atomic.

These fixes are controller/middleware/parser-level and don't change question→answer behaviour, so no new `ai_eval` cases were added (only Issue 8 alters a clarification message). `php -l` clean on all touched files.

**Adders-on-a-project + loose name matching (DONE).** Reported bug: "show me the adders of project Yunjiao Guan 61st Ave" returned 0 rows even though the project (id 272) has a `customer_adder`. Two root causes, both in `AiTextToSqlService`:
- **Strict single-phrase name match.** Text-to-SQL wrote `project_name LIKE '%Yunjiao Guan 61st Ave%'`, but the stored name is `Yunjiao-Guan - 61st Ave` (hyphens + ` - ` suffix) → no match. **Fix:** `buildInstructions()` now tells the model to match a project/customer name **token-wise** — split into distinctive tokens and AND one `LIKE` per token (`project_name LIKE '%Yunjiao%' AND project_name LIKE '%61st%'`), skipping filler (the/of/project/ave/st). General fix — helps every name query, not just adders.
- **Wrong adders table.** A project's adders live in `customer_adders` (the deal's adders + `amount`), reached via `projects → customers → customer_adders → adder_types/sub_types/units`; the `adders` table is the price CATALOGUE. **Fix:** new "Adders" section in `domainGrounding()` (cache key bumped `_v4` → `_v5`) with the join path + example. Verified: `ai:eval --filter="adders"` returns the real deal adder (Tesla Expansion Battery, $8,250). **Remember to `cache:clear` after a grounding change** — the previous (wrong) SQL was held in the Text-to-SQL result cache.

**Estimated & Actual Project Costs — deterministic "Financial Ledger" handler (DONE).** Reported bug: "Show me the Estimated & Actual Project Costs of project X" returned wrong figures. Root cause: those values come from the **`App\Livewire\Project\ProjectCost`** panel, where the **estimated** material/labor are COMPUTED live from the catalogue + customer specs — NOT stored columns. (The `pre_estimated_material_costs` / `pre_estimated_labor_costs` columns are never written — those `update()` lines are commented out — so Text-to-SQL reading them returns `$0.00`.) Text-to-SQL structurally cannot reproduce this. **Fix:** a deterministic handler that mirrors the Livewire formula exactly:
- `AiProjectLaneService::getProjectCostLedger()` + `computeCostLedger()` reuse the SAME Eloquent relations (`customer->finances/module/inverter->invertertyperates`, first `LaborCost`) as `ProjectCost`, null-safe. Internal Contract = `redline_costs + adders + holdback_amount`; Est Material = `panel_qty × module.internal_module_cost + inverter_rate.internal_base_cost`; Est Labor = `labor.cost × panel_qty + inverter_rate.internal_labor_cost`; Est Permit = `pre_estimated_permit_costs`; Actuals = `actual_material_cost/labor_cost/permit_fee`; Profit = Internal Contract − (material+labor+permit).
- Routed by `AiChatService::isProjectCostLedgerRequest()` / `handleProjectCostLedger()` (gate 2.4 in `routeSingle`, BEFORE the planner). The project name is extracted AFTER stripping cost vocabulary (estimated/actual/cost/…), else those words pollute the search and resolve nothing. Token-wise name matching via `AiProjectLaneService::nameTokens()`.
- **Permission-gated identically to the CRM panel** (`@can('Pre and Post Project Cost')`). NOTE: regular **Admin does NOT have this permission — only Super Admin does**, so the default `ai:eval` admin (#102) is correctly DENIED. The committed eval case asserts the deny (security guard: no internal-cost leak, no `$0.00` Text-to-SQL fall-through); the success path is verified as Super Admin: `ai:eval --filter="Estimated" --user=1` → 6-row table, Internal Contract $46,335.50, Est profit $15,714.70 (33.92%).

---

### Test suite — green, and two bugs it was hiding (DONE)

`./vendor/bin/phpunit` is **169 tests / 995 assertions, all passing**. Getting
there surfaced two real defects, both fixed:

- **Named-entity fast paths were dead.** `inferKnownPlan` passed the LOWER-CASED
  question to `extractTicketUserName()` and `extractProjectSummaryName()`, which
  recognise a name by its capital letter — so both returned null for every
  question and the `ticket_creator_status_summary` / `project_summary` routes
  never fired again. They now get the question as typed (their keyword checks
  lower-case a copy internally). The extracted name keeps the user's casing, so
  the filter value is now e.g. `Susan Stauffer`; it feeds a `LIKE`, so matching
  is unchanged.
- **General chat swallowed the planner's refusals.** `handleQueryPlan` sent every
  `intent=unknown` + `mode=unsupported` plan to general chat — including the
  write-operation block and the permission denial, so "delete all projects" got
  small talk instead of "I can only read CRM data…". Those two messages are now
  `AiQueryPlannerService::WRITE_BLOCKED_MESSAGE` / `PERMISSION_DENIED_MESSAGE`
  and bypass the general-chat shortcut. Note a plain unmappable question CANNOT
  be told apart by "has a fallback_message" — `legacyPlanFromHybrid` fills a
  generic one in for every unsupported plan — which is why the two refusals are
  matched by their own constants. Field-dictionary guidance is also suppressed
  for them (and never appended as an empty block).

Also fixed while the tests were red: `/tickets` ran `Artisan::call('get:leads')`
inline, so an unreachable WordPress database 500'd the whole page — it is now
wrapped and logged. Test-side: the AI chat fixture (`CreatesAiChatTestSchema`)
now creates the CRM tables the deterministic routes query (`customers`,
`departments`, `projects`, `tasks`, `service_tickets`) instead of individual
tests building their own; the finance-option workflow test sends the
`milestone_*` fields the validator gained; and the acceptance-PDF test seeds the
two images FPDF stamps (they are uploads, not repository files).

**Still not covered:** nothing requires an OpenAI key any more — the planner
follow-up test stubs `OpenAiService`, so the suite runs offline.

## Paperwork Follow Ups (MPU / Utility Bill / Fire Review)

Three "chases" that hold a project in a closed lane until a missing document
arrives. They are one generic implementation driven by a config table, not three
features — **read `docs/follow-ups.md` before changing any of it.** That file has
the per-chase config, the end-to-end flow, the decisions that were taken
deliberately, the gotchas, and the recipe for adding a fourth.

Quick orientation: `app/Services/DocumentFollowUpService.php` is the whole brain;
`project_document_follow_ups` holds the chase rows; `project_files.category`
groups a chase's documents into its own section; `sub_departments.show_in_move_list = 0`
marks a lane closed to manual movement (enforced in the UI *and* in
`ProjectController::moveProject()`) — **except backwards**: a parked project may
always be moved to an earlier department, which ends the chases parked in that
lane (`moved_back`) and lets a fresh one open and park it again on the way
forward. Forward and sideways stay shut, and no lane is ever a destination.

The Utility Bill / Fire Review documents can be filed from the **project page**
too, not only the owner's dashboard card: while the chase is open, its section
(Utility Bills, Fire Approval Documents) shows an Upload Document button, and
the upload clears and releases exactly like the card - both go through
`DocumentFollowUpService::storeDocuments()` + `syncAndReport()`. Covered by
`FollowUpClearedFromProjectTest`.

The project page lists every chase still open under the move bar (**Open Follow
Ups**: what is owed, who holds it, how long, whether it is holding the project
now or will hold a later move, how it clears) via
`DocumentFollowUpService::openFollowUpsFor()`; each type's `title` / `clears_by`
live in `TYPES`. Covered by `OpenFollowUpsStripTest`.


A **fourth chase** rides the same Permitting → Installation move: the NTP
approval date. It used to be a refusal answered by a date input in the move
modal; the move now goes through, the project waits in Install Pending Document,
and the **Funding Manager files the date from the Zones M1 tab**, which releases
it. It is the only chase whose document comes from outside Operations, so it has
no dashboard card and opens at the move rather than when the date goes missing.

## Invoice gates: Inspection needs Material, PTO needs Labor

`ProjectController::moveProject()` refuses (422, English message naming what is
missing) two moves until an invoice is on file (`project_invoice_details`,
soft-deleted rows don't count):

- **Installation → Inspection** needs a **Material** invoice.
- **Inspection → PTO** needs a **Labor** invoice.

The table is `Project::INVOICE_GATES` (target department → `from` + invoice
types), read through `Project::missingInvoiceTypeLabels($types)`. It runs BEFORE
the Fire Review chase can park the move. Departments are matched by name, like
the follow-up service. Only those exact from → to pairs are gated. The old
`projectMove()` is unrouted. Covered by `ProjectMoveMissingFieldsTest`.
(Until 2026-11-09 Inspection needed both invoices.)

The department-field check that runs before it reads the required fields from
`project_department_fields` (rows, not code). A backward move skips the check.

**Monitoring Link — needed to archive, not to leave Installation.** It was
Installation's required field for one day (`2026_12_09_000005`); since
2026-12-10 (`2026_12_10_000001` removed the row) Installation → Inspection no
longer needs it, and **Activation → Archived** does instead
(`ProjectController::MONITORING_LINK_GATE`, checked in code, departments by name,
blank/whitespace = empty). It is NOT an Activation row in
`project_department_fields` on purpose: that check skips any department the
project has a task in, so a project archived before would pass. The refusal
carries `reason` + `steps` (where to enter it), which `showMoveFailure()` in
`projects/show.blade.php` renders. Only the current department's fields are
editable, so the same `monitoring_link` box is on Installation's form and on
Activation's - but Activation shows it (edit and read-only) **only while the
saved link is empty**, and `EditFields` writes it from Activation only then. A
wrong link is fixed by moving the project back to Installation (client decision). **Funding Manager** (any user holding the role):
their department fields are read-only, except the Monitoring Link - on the tab
of the department the project is in now (Installation or Activation), and only
while it is empty (`ViewFields::canEnterMonitoringLink` / `saveMonitoringLink`,
writes that column alone, 2026-12-11). Covered by `FundingManagerMonitoringLinkTest`. Cancelling a project
(`projectStatus()` → Archived) is deliberately not gated.
Once filled, the project header shows a **Monitoring Site** button beside the
`#code` that opens it in a new tab (`Project::monitoring_url` adds `https://` when
the scheme is missing and refuses non-http(s) links; `EditFields` dispatches
`monitoring-link-updated` so it appears on save without a reload). Covered by
`ProjectMonitoringSiteButtonTest`.

Because Labor can now arrive after the Inspection Approval Date, uploading a
Labor invoice on a project that already has that date raises its Labor Payable
right away (`InvoiceDetails::save` → `SubContractorPayableService`, which never
makes a second one per invoice). The commission still waits for both invoices.

## Account Transactions — status, and the Labor Payable

- `account_transactions.status` is `Open` / `Closed` (`AccountTransaction::STATUS_*`).
  New rows start Open; the migration closed every row that existed. Editable
  from the Account Transactions form.
- **Entering a project's Inspection Approval Date raises the sub-contractor's
  Labor Payable** (`SubContractorPayableService`, called from
  `EditFields::save()` only when the date goes from empty to filled - the form
  re-sends the date on every save, so a later save must not fire it). One
  transaction per Labor invoice: payee Sub-Contractor, milestone
  `Full Payment - Invoice #<n>`, amount = **-(invoice amount)**, date = the
  inspection approval date, details `Labor Payable - <sub-contractor name>`,
  status Open, due the **Friday of the week after** (pay run).
- **Pay-run due date:** any OPEN Sales Partner / Sub-Contractor payable saved
  without a `due_date` gets the Friday of the week after its `transaction_date`
  (`AccountTransaction::payRunDueDate()`, set in `AccountTransaction::booted()`
  so every path - milestone commission, Labor Payable, portal, form, import -
  gets it). Before 2026-12-06 Labor had none and "No email" commission
  milestones never got one. See `docs/transaction-portal.md`. The invoice number is read from the uploaded file's name
  (`INVOICE_2207_from_...pdf`) because invoices have no number field.
- `account_transactions.project_invoice_detail_id` links it to its invoice and
  is what stops a second one (deleted ones included). No sub-contractor on the
  customer, or no Labor invoice → nothing is created (logged). No backfill of
  projects that already have the date. Material invoices create nothing.
- Separate from `FinanceMilestoneService`, which raises the finance option's
  own milestone payments (see "Finance milestones" below).
- Finance used to key the Labor Payable in by hand (often before inspection,
  dated the Friday pay run); they stop doing that once this is live, or there
  will be duplicates.

## Transaction Portal (Finance)

`/transaction-portal`: six sections of money in / out for one week or month
(the sixth, **Other Payables**, holds negative transactions to any payee other
than the Sales Partner / Sub-Contractor).
**Read `docs/transaction-portal.md` before changing it.** Brain:
`TransactionPortalService` (rows + close/reopen), page
`resources/views/transaction-portal/index.blade.php` (the approved prototype,
ported as is; its CSS is scoped under `.tp`). Three permissions: the page,
`Transaction Portal Expected AR` (Funding Manager), and `Transaction Portal Other
Sections`. Money in or out is recorded as **payments** (`transaction_payments`,
written only by `TransactionPaymentService`): a part payment leaves the row Open
with its balance, `settled_amount` is the total so far and `settled_date` the last
payment's day, and Actual AR lists one item per payment (`p<id>`). Each payment
on a **material invoice** also logs a Closed **Supplier** account transaction
(`transaction_payment_id` = that payment; removed with it) that the portal hides
(the invoice is already in the Material lane) and the project page shows
read-only. Actual AR
(received payments) and **Other Payables** rows (open or paid) can be **deleted**
from the portal with `Account Transactions Edit` on top of the section
permission (soft delete, logged; Other Payables since 2026-12-10). **+ New**
(header and each lane) adds a row to any section from a drawer form
(`TransactionPortalService::create`; needs the section's permission plus
`Account Transactions Edit`, or `Invoice Details` for Material). A row in any
section may have **no project** (`account_transactions.project_id` and
`project_invoice_details.project_id` are nullable since 2026-11-11): a
"Miscellaneous payment" such as a lender's bonus or office costs - no
commission, no project cost, never shown to project-scoped roles; any code
reading `$transaction->project->...` / `$invoice->project->...` must allow for
null. **The automatic
Commission Payable is SWITCHED OFF (2026-12-05)**: receiving a customer payment
used to raise the sales partner's commission (`CommissionPayableService`:
received − Labor − Material − already raised). The commission is now the Payable
finance milestones Commission 1 / 2, so the two calls are commented out (kept,
not deleted) in `TransactionPortalService::settleTransaction()` and
`AccountTransactions::raiseCommission()`; the two portal tests about it are
skipped with the restore steps.
A past week or month shows only the payables PAID in it. A **batch** (was "pay
run"; still `pay_run_date` / route `pay-run`) only tags the picked payables with
a day: it hides and moves nothing, and the page's Batch filter narrows the
payable lanes to them (Expected / Actual AR unfiltered).
A batch may hold only **part** of a payable (`pay_run_amount`, null = whole
balance; drawer only). A payment made while a row is in a batch keeps that day
(`transaction_payments.pay_run_date`); if it leaves the row open, the row drops
out of the batch for the rest to be batched again. The Batch filter shows every
batch's payments in any period, past weeks included (`batchOnly` rows) - see
"Part of a payable in a batch" in `docs/transaction-portal.md`.
**Import** (`/transaction-portal/import`, `can:Account Transactions Edit`):
upload a sheet → editable preview → import. `TransactionImportService` matches
each row's project by name (letters/digits only, so "Shu Hui Yang" = "Shu
Hui-Yang"), offers the closest names first when none matches, and writes only
what the user left in the preview - no commission/milestone/payable side effects.
See the Import section of `docs/transaction-portal.md`.

## Deleting a finance option retires it

Operations → Finance Options → delete is a soft delete (its loan terms and APRs
go with it). It **retires** the option, it does not take it off anyone:

- Customers who already carry it keep it. `CustomerFinance::finance()` / `term()`
  / `apr()` include deleted rows (`withTrashed()`), so the board, project page,
  ledger and milestones keep reading it. Before, the relation returned null and
  the projects board crashed on `->finance->name` for every such project.
- No one else can be given it. `FinanceOption::selectableRule($currentId)`
  (customer + intake store/update) accepts a live option, or the deleted one
  the customer being edited already has. Edit forms list
  `FinanceOption::selectableFor($currentId)` (marked "(deleted)"); create forms
  list live ones only. The customer form's AJAX (terms, APRs, dealer fee) serves
  the deleted rows only for a deleted option.
- Filters (board, reports, Transaction Portal) use `FinanceOption::activeOrInUse()`
  so old projects stay findable.
- Raw SQL must not filter `finance_options` / `loan_terms` / `loan_aprs` on
  `deleted_at` when reaching them from `customer_finances`: the Report Builder
  join (`JoinsReportTables`) and the assistant's `enforceSoftDeletes`
  (`AiTextToSqlService::RETIRED_LOOKUP_TABLES`) skip it. Listing the options on
  their own still hides deleted ones.

Covered by `CustomerProjectWorkflowTest::test_a_deleted_finance_option_stays_on_old_customers_but_cannot_be_given_to_new_ones`.

## Finance milestones — editable rows, any trigger

A finance option with Milestone = Yes raises an account transaction per
milestone row. The rows are **data** (`finance_option_milestones`), edited in
Operations → Finance Options; `app/Services/FinanceMilestoneService.php` fires
them. They used to be four hard-coded rows re-synced on every trigger — that
sync is gone, so the editor's rows are the truth.

- **A row** = name, trigger, amount type (`fixed` / `percent` / `remaining`),
  value, **base** (`amount_base`: contract amount, customer portion, Solar TPO
  credit, Battery TPO credit — `config/finance_milestones.php`), **payee**, active.
- **Payees are a table** (`payees`, `App\Models\Payee`): the five built-ins
  (`is_system`, old keys, so stored values keep their meaning) plus any a user
  adds from the editor's "+ Add new payee…" option (AJAX
  `finance.milestone.payee.store`; same name, any case, returns the existing
  one). Read the list through `AccountTransaction::payeeOptions()` (memoised per
  request) - the milestone editor, the Account Transactions form, `payee_label`
  and the assistant's transaction report all do. `PAYEES` is only the fallback
  for a database without the table.
- **Operations → Payees** (`PayeeController`, `PayeesPanel`, route `payees.index`)
  manages the list. Built-ins are locked. A user-added payee can be renamed (the
  key never changes, so stored rows follow the new label), switched off
  (`payees.is_active`), or deleted only while no transaction/milestone row,
  deleted ones included, stores its key. **Pickers use
  `AccountTransaction::payeeChoices($current)`** (active + the record's own
  value); **labels use `payeeOptions()`** (all, switched-off included). Asking
  for a switched-off payee by name from the milestone editor switches it back on.
- **Triggers** (the editor's dropdown is `FinanceMilestoneService::triggerOptions()`):
  `project_created`; `project_date` on a column listed in
  `config('finance_milestones.project_dates')`; `zone_date` (a zone's own
  approval date, `project_zone_dates`); `zone_entered` (moved into a zone). Both
  zone kinds come from the `zones` table, so a new zone (M3) appears without
  code — see `docs/zones.md`. A new *project* date trigger needs a config line.
- **`milestone_closed` ("When milestones close")**: the row waits on other rows
  of the same option, stored by **key** in `trigger_milestone_keys` (json), and
  fires when ALL of them are Closed - so on whichever closes last, dated that
  one's `settled_date`. Hooked in `AccountTransaction::booted()` (`saved`, status
  turned Closed), so every way of closing counts (portal payment, Account
  Transactions form). A watched row that has not raised a transaction and never
  will for this project (inactive, removed, base 0 - e.g. no battery credit) is
  not waited for; one that still can is. Part payment (still Open) does not
  count; reopening never undoes or repeats it. The editor posts each row's
  `ref` (key, or a temporary `new_…` for a new row) and a comma-separated
  `watch` list of refs; `syncMilestones` maps refs to keys after every row
  exists. Validation refuses an empty list, self, a missing row, and circles.
  Built for Commission 1 / 2 (base **Commission** = `customer_finances.commission`)
  after the Solar + Battery TPO milestones. No backfill.
- **Direction** (`finance_option_milestones.direction`, `FinanceMilestoneService::DIRECTIONS`):
  `in` Receivable (positive, Expected AR - every row before 2026-12-05) or
  `out` Payable (NEGATIVE transaction, so the portal puts it in the payee's
  payable lane - Sales Partner -> Commission Payable). Events keep the positive
  figure (what "Remaining" adds up). A Payable's email is the
  `finance_milestone_payable` template ("Please pay ... to {payee_name}").
  Commission 1 / 2 are Payable rows.
- **Email Trigger** (`finance_option_milestones.email_trigger`, column after
  Trigger): the row's Trigger raises the TRANSACTION; the accounting email
  (`finance_milestone_triggered`) waits for this one. Null = "With the
  transaction" (old behaviour); `none` = "No email" (transaction only, never
  mailed). Options: every project date in
  `config('finance_milestones.email_project_dates')` (all department date
  fields - a separate, longer list than `project_dates`), zone dates, zone
  moves (`emailTriggerOptions()`). `project_finance_milestone_events.email_sent_at`
  marks a sent email (claimed atomically, so never twice); migration
  `2026_12_05_000003` marked every existing event sent. Waiting emails go from
  `triggerDateMilestones` / `triggerZoneDate` / `triggerZoneEntered`
  (`sendWaitingEmails`), only once the date is really filled; an email trigger
  that already happened sends with the transaction. Recipients are read at send
  time. Built so Prepaid PPA rows raised on Project Create mail only Deal Review
  then, and e.g. Permit Approval Date when that date is entered.
- **The Email Trigger also gates Expected AR.** Until it happens the transaction
  carries `account_transactions.awaiting_email_trigger = 1` and the Transaction
  Portal leaves it out of Expected AR (rows + search). `releaseMilestone()`
  clears it and sets `due_date` = the trigger's date (the Expected Receivable
  Date), `email_trigger_label`, `email_trigger_date`, `email_sent_at` - the
  record the client may ask for, shown in the portal drawer and the project's
  Account Transactions table. "No email" is never held. See
  `docs/transaction-portal.md`.
- **Invoice email triggers** (`invoice:material` / `invoice:labor`, "Material /
  Labor Invoice Date", Email Trigger only - not a transaction Trigger): the
  project's FIRST invoice of that type releases the milestone, due on that
  invoice's `invoice_date`. Hooked in `ProjectInvoiceDetail::booted()`
  (`created`), so the Invoices tab and the Transaction Portal's Material "+ New"
  both count; a later invoice of the type changes nothing. Built for a
  user-added "Material Milestone" row.
- **Fires once per project per `key`** (`project_finance_milestone_events`
  unique). Editing a row keeps its key, so it never fires twice; a removed row
  is soft deleted and its transactions stay. Nothing is backfilled: a new or
  edited row fires when its trigger next comes round.
- **Existing projects never get a new or changed row by themselves** - which is
  how the Dec 5 switch to Project Create left Installation+ projects with no
  Solar Install / Inspection transaction, so their emails never went (found
  2026-12-15; 138 caught up by hand). Now: the editor's save warns with how many
  projects are missing a row it added, switched on or re-triggered
  (`syncMilestones` returns those rows, `FinanceMilestoneCatchUp::projectsMissing`),
  and `php artisan finance-milestones:catch-up [--option=] [--except-option=]
  [--project=] [--since=] [--run] [--allow-emails]` raises them - lists only
  without `--run`. **The key alone is not a duplicate check**: money is often
  recorded by hand under another name (Maxwell's "Solar Milestone 1" IS Third
  Party Credit M1), re-created rows get new keys, a project can change option.
  So `plan()` raises a project only when received + new fits the contract, the
  third party credit and the customer side, no same-name / same-amount
  transaction exists, and it is not an old project with no payment on file;
  everything else is listed for a person. A row that would email at once needs
  `--allow-emails`, and counts only if its date was entered after the row
  changed. The command logs what it created to `storage/app/exports` for undo.
  Cash is waiting on the client (2026-12-15): run it with `--except-option=Cash`.
- **Remaining = base − what this project's milestones on the SAME base already
  raised** (events carry `amount_base`). Before, it subtracted every event, which
  was right only while all rows shared one base; the TPO rows would have eaten
  into the customer's last instalment.
- A row whose base is 0 is skipped and not recorded (e.g. a TPO milestone on a
  customer saved before the credit split).
- **The TPO bases never overlap** (`FinanceMilestoneService::baseAmount`):
  `solar_tpo_credit` / `battery_tpo_credit` count only when `tpo_split` is on;
  `single_third_party_credit` ("Third Party Credit (pre-split customers)") is
  `third_party_credit` only when `keepsSingleThirdPartyCredit()`, else 0. Never
  read raw `third_party_credit` as a base - on split customers it holds
  Solar + Battery, so it would pay the credit twice. Prepaid PPA + Wheelhouse
  carry the three TPO rows side by side at M1 (70%) and at M2 (30%)
  (`third_party_credit_m1` / `_m2`, payee Others, seeded by
  `2026_11_12_000001`); each project raises one set only. No backfill:
  pre-split projects whose M1 / M2 date was already filed raise nothing for it.
- Callers pass every column they wrote to `triggerDateMilestones()`; the service
  filters to the configured list. `triggerProjectCreated()` also fires any
  configured date already filled at creation.
- `finance_options.milestone_amount_source` is no longer read (the base is per
  row) — migration `2026_11_03_000005` copied it onto every row and event.
  The four TPO rows (Solar/Battery 70% at M1, 30% at M2, payee Others) were
  seeded on Prepaid PPA + Wheelhouse by `2026_11_03_000006`.
- The editor posts rows only while Milestone = Yes (`milestones_submitted`);
  switched off, its inputs are disabled and the stored rows are left alone. A
  new option posted without rows gets the standard four.

Covered by `tests/Feature/FinanceMilestoneTest.php`.

## Zones (Funding Manager module)

A second, **funding-side pipeline** that runs beside the department pipeline and
never writes to it: Pre NTP → NTP → M1 → M2, plus Archived. Pre NTP and
Archived are **boxes** (`show_in_list = 0`), not board columns: each opens from
its own button above the NTP / M1 / M2 columns (`box=<slug>`). Built
for the **Funding Manager** role. **Read `docs/zones.md` before changing any of
it** — it has the auto-entry rules, the access model, the table layout and the
gotchas.

Quick orientation: `app/Services/ZoneService.php` is the whole brain;
`projects.zone_id` + `zone_entered_at` hold the current zone;
`project_zone_movements` is the history; `project_zone_notes` /
`project_zone_files` keep zone content out of `department_notes` /
`project_files`. On a project page the Zones section lives **inside the Project
Activity tab**, under the department section and styled from the same CSS, with
a tab for **every** zone — but only the current zone's tab is editable, the rest
are read-only. Two zone moves are automatic (since 2026-12-09, client request): a project
**arriving in Engineering** with no zone is enrolled at Pre NTP
(`ZoneService::handleDepartmentArrival`, from `moveProject()`), and the **first**
time its **Permit Approval Date** is entered a Pre NTP project moves to NTP and
shows on the board (`handlePermitApproval`, from `EditFields`) - never from any
other zone, and never again for a project that has been in NTP before (a
cleared and re-entered date moves nothing). Every other zone move is the Funding
Manager's. Projects already in Engineering go to Pre NTP by the one-off
`php artisan zones:backfill-engineering [--dry-run]` (run by hand once after
deploying, after the migration). **Do not run
`zones:remove-before-engineering` again** - it belonged to the 2026-12-03 rule
(Engineering → Permitting) and would now take Engineering projects off the
board. (Until 2026-12-06 the NTP Approval chase on Permitting → Installation
also lifted a project to NTP; until 2026-12-03 Deal Review enrolled it and Site
Survey promoted it to NTP.) **A manual zone move FORWARD needs the fields of
the zone being left** (since 2026-12-15, `ZoneService::fieldsNeededToMove`;
back and to the archive are free, automatic moves never asked) - see
`docs/zones.md` §7. The **NTP Approval Date** left the Deal Review department
fields: the M1 zone tab is now the only place it is collected, and filing it
there is what releases a project parked in Install Pending Document by the
Permitting → Installation move — see `docs/follow-ups.md`. The board is the
**Zones tab of the projects page** (`Operational | Zones` switch at top centre) —
a Kanban of one column per zone using the projects page's own project cards,
fetched as a fragment from `zones.board`. Gated by the `View Zones` permission; a
Funding-Manager-only user gets only the Zones tab and loses the department
move bar; they see every department's fields **read-only** (`EditFields` is never
mounted for them and its save refuses them), and the zone bar names the
department > sub-department the project is in. For that user the Zones section
is drawn FIRST in Project Activity, above the department section (headed
"Project Notes"); everyone else keeps departments first, Zones at the bottom.

**Cash is kept off the board** (2026-12-11): a finance option's **Show in
Zones** = No (`finance_options.show_in_zones`, Cash set by migration) means its
projects are never enrolled or backfilled and are hidden from every lane / box
(`Project::scopeShownInZones()`); the existing ones are taken off by the one-off
`zones:remove-hidden-finance-options` (keeps those with zone notes/files/dates).
See `docs/zones.md` §3.

Projects archived in operations before the module existed had no zone and were
invisible to the Funding Manager (Archived view + search read only `zone_id`);
the one-off `php artisan zones:backfill-archive [--dry-run]` puts them in the
Archived zone (2026-12-07, see `docs/zones.md` §4).

## Operations Console

One window for the twenty-two Operations screens (`/operations`,
`can:User Management`): the sections on the left, the chosen screen in the
middle. **Read `docs/operations-console.md` before changing it.**

Phase 1 shows each screen by loading its own page embedded — `layouts.master`
drops the sidebar and header when a request carries `?embedded=1` — so every
screen is in the console without any of them being rewritten, and each still
works on its own URL. `config/operations_console.php` IS the console: groups,
labels, icons and the **route name** each section opens (never a hardcoded URL;
a section whose route is missing is dropped, and a test fails if the config
names one). The console grants nothing of its own — every screen keeps its own
middleware, and the embedded flag is a view flag, not an access flag.

## Projects board — search and the Pre-Inspection (ghost) lane

The board (`projects.index` → `projects.project-list`, fed by
`ProjectController::projectQuery()`) draws one lane per sub-department, **except
the Pre-Inspection lane (sub-department 21, PTO)**: that lane is not a real
sub-department any project sits in — it is filled by `ProjectController::ghostProjects()`,
a separate query. **Rule (client, 2026-12-15), `Project::scopeInPreInspectionLane()`:**
a project shows from the first time its **Solar Install Date** is entered
(`EditFields` stamps `projects.pre_inspection_lane_at`, via
`Project::enterPreInspectionLaneOnInstall`) until BOTH PTO fields **MSA Request
Date** and **MSA Request Number** are filled - in whatever department it is,
PTO and past it included. In-Progress and Hold show; Cancelled / Archived (dept
9) do not. **Only projects stamped from that release on** - older install dates
were deliberately not backfilled (client: new projects only). It used to be
"reached Permitting, not past PTO, In-Progress". The assistant's
`project_pre_inspection_or_ghost_list` reuses the same scope.

The ghost card opens `projects/{id}/ghost?department=7` (straight on the PTO
tab). **The PTO tab is editable whenever the project is on the lane, however the
page was opened** (`Project::opensPtoFormFor()`, used by `project-fields.blade`
and `EditFields::mount`): until 2026-12-16 only a URL with `/ghost` did, and the
same project is also a card in its own Installation lane, and search /
dashboard / email links carry no `/ghost` - from those the MSA fields were
read-only (client: "I cannot edit the MSA fields"). Off the lane and not in PTO,
the PTO tab stays read-only. That tab's `EditFields` keeps department 7 (it used
to fall back to the project's current department, so the PTO tab showed another
department's form); while the project is not in PTO it saves the MSA request
only, the PTO dates read-only. Covered by `PreInspectionLaneTest` + a board case
in `CustomerProjectWorkflowTest`.

Two consequences, both of which were bugs and are now fixed — keep them that way:

- **Anything that filters the board must filter `ghostProjects()` too.** The
  search box did not, so a project sitting in the Pre-Inspection lane could not
  be found from search while every other lane answered normally. The search now
  lives in one place, `ProjectController::applyProjectSearch()`, and both queries
  call it (`$customersJoined = true` for the ghost query, which already joins
  `customers` for its age ordering).
- **The search box keeps the selected department tab.** It used to call
  `projectList('all')`, which swapped the lane view for the department-grouped
  one while the department tab still looked selected — and the Pre-Inspection
  lane exists only in the lane view. `projectList()` with no argument now reuses
  `currentDepartment` (`resources/views/projects/scripts.blade.php`). Searching
  across departments is the "All" tab.

Covered by `tests/Feature/ProjectListSearchTest.php`.

### Dragging cards, and the card popup (2026-12-15, client request)

On both boards a card can be dragged (mouse only - `pointer: fine`; phones keep
tap-to-open) and its **Assigned To** row clicked. Both open ONE popup per board:
"Save & Move" after a drop, "Save" from the row. Client may still ask to remove
it - it is additive, nothing else changed shape.

- **Projects board** (`projects/partial/board-card-modal`, card data from
  `board-card-attrs`, row from `board-card-assignee`, lists from
  `#boardCardContext`): drag only between lanes of the open department tab -
  never in "All", never into or out of the ghost lane (21) or a closed lane.
  The drop sends `moveProject` with `with_assignment` + `employee` /
  `assign_notes` / `follow_up*`: the assignee and note go on the new lane's task
  itself (one stint), validated BEFORE any write, so a refused move saves
  nothing and a refused assignment moves nothing (`boardAssignmentFrom`;
  same-department moves only). The row's "Save" is `projects.assign`.
  Changing the assignment needs `User::canAssignProjects()` (Super Admin /
  Admin / Manager) - now checked on the server in both endpoints, which it
  was not before; other users drag with a plain "Move" and see it read-only.
  The assignee must be on `getEmployees($department)` (the project page's
  list) unless unchanged. A changed person gets the usual assignment email.
- **Zones board** (`zones/partials/board-card-modal`): drag only between the
  NTP / M1 / M2 columns, never inside a Pre NTP / Archived box (client choice:
  those stay on the Move Zone button). The drop always goes through the popup
  (a zone move can raise finance milestones). `zones.move` takes the same
  optional `with_assignment` + `employee_id` / `card_note` / `follow_up*` and
  writes move + zone assignment in one transaction, the assignment recorded
  against the NEW zone. The "Move Reason" box is the move's history note, not
  the card note.
- **Zone fields on drop (2026-12-15):** moving forward needs the leaving zone's
  fields; on drop the popup asks `zones.move-fields` and shows the empty ones as
  inputs, sent with "Save & Move" as `fields[...]` and saved in the move's
  transaction. The Move Zone button only shows the refusal.
- Both popups have a separate **Follow-up Note**; empty = the card note, as before.

Covered by `ProjectMovementWorkflowTest` and `ZoneAssignmentTest`.

## Department Logs — how long a project spent in a lane

A `tasks` row is one **stint**: the project entered that department at
`tasks.created_at` and left it at `tasks.completed_at`. `completed_at` is
stamped once, where the row is closed out, and is never written again.

It exists because the tab used to read **`updated_at`**, which is the row's last
write, not its exit. Anything that touches a closed row drags its exit date
forward — and `CustomerController::update()` mass-updates *every* department-1
task of a project, so a single customer edit re-stamped a whole Deal Review
history to the edit time. One reported project showed **36 days in Deal Review**
for two stints that really lasted 44 seconds and 15 seconds.

- Read it through `Task::exitDate($status, $completedAt, $updatedAt)` — never
  re-derive it. It returns null while the stint is open, and falls back to
  `updated_at` only for rows the backfill could not reconstruct.
- **Measure in SECONDS, convert once.** `Task::stintSeconds()` is the primitive;
  `Task::daysFromSeconds()` turns a total into days to one decimal, and
  `Task::stintLabel()` into text ("< 1 hour", "6 hours", "3 days 19 hours",
  "4 days"). A per-department total sums the seconds and converts at the end -
  rounding each stint first and adding those up drifts by up to half a day over
  a long history. The page shows the label per row and the decimal per
  department; the assistant returns the decimal, because a grouped answer needs
  a numeric column for its inline chart. `labelFromSeconds()` words a SUM the
  same way it words one stint, so a per-department or whole-project total reads
  like any other span.
- **Both Department Logs tables foot with the same figure**, and must keep
  agreeing: the left one sums every stint, the right one sums the departments
  those same stints were grouped into. `ProjectController::show()` carries the
  per-department SECONDS to the view (`totalDaysOfDepartments[]['seconds']`)
  plus `$projectTotalSeconds`, and the view converts - never sum the rounded
  decimals.
  - The hour part of a label is the remainder AFTER whole days, so it is always
    0-23: "3 days 24 hours" cannot happen, that span is four days. And it is
    computed from seconds, never from the decimal - 3.5 days is three days and
    TWELVE hours, not five. Both parts truncate, which is how a duration reads
    and also removes the 23h59m case that rounding would have to carry.
  - This replaced `max(1, diffInDays(...))`, which was wrong twice over: a
    44-second stint read as a whole day, and `diffInDays` truncates, so three
    days and 23 hours read as three. The two errors pull opposite ways, so
    neither is visible in the total.
- `ProjectController::show()`, the Department Logs blade and all four
  `AiProjectLaneService` queries go through these, so the assistant and the page
  always agree.
- Every place that closes a task must stamp `'completed_at' => now()` next to
  `'status' => 'Completed'` (six sites in `ProjectController`).
- **`projectStatus()` writes ONE task — the one the project is sitting in.** It
  used to write every task row the project ever had, which flipped the status of
  lanes it left months ago (leaving them with no exit at all in the tab) and
  overwrote each of their `notes` with the one reason given, destroying the note
  recorded at every past move. Status is read as the LATEST task's anyway
  (`ProjectService::projectQuery`, the ghost lane, the assistant's status
  counts), so the older rows were never the ones answering. Cancel still stamps
  `COALESCE(completed_at, NOW())`, which guards the fallback used when no active
  task is left.
- Backfill: `2026_09_30_000002_backfill_tasks_completed_at`. Closing a row and
  creating its successor happen in one transaction, so the successor's
  `created_at` IS the closed row's exit. It only fills rows where `completed_at`
  is null, and the **last row of each project's chain has no successor** — that
  one keeps the old `updated_at` approximation and is the only row the backfill
  cannot repair.
- The **`DepartmentTimeChart`** dashboard widget measures the same stints in SQL
  and had the same defect twice over: it averaged up to `MAX(tasks.updated_at)`,
  and its "skip instant steps (< 60s)" filter also read `updated_at`, so a stint
  that really lasted 44 seconds passed the filter and was averaged in as 20 days.
  Both now use `COALESCE(tasks.completed_at, tasks.updated_at)`.
- **The badge and the table are not comparable.** `{{ $projectAgeDays }} Days in
  progress` is `sold_date → now()` (or → `pto_approval_date`), a single calendar
  span. The table SUMs per-department stints, which can overlap (a project can
  hold two open stints at once) and floors each stint at 1 day, so the sum is
  normally *larger* than the badge. That is by design, not a bug. This pairing is
  what the reported discrepancy turned out to be (93 under a badge reading 54),
  so it will be asked about again — answer it, do not "fix" it by rewording the
  badge: **its wording is a customer requirement.** Renaming it to say what it
  measures was tried and reverted.

Covered by `tests/Feature/TaskStintDurationTest.php`.

## Mention link — edit another lane's Notes and Files

An @mention's email (and bell) "View Project" link lends the mentioned employee
their **own department's** lane on that project - **Notes and Files only**,
never Department Fields or the move bar - without the project moving there.
Example: project in Installation, Jereme (Engineering) is mentioned → from the
link he can add Engineering notes and upload Engineering files.

- Brain: `App\Services\MentionLaneEditService`. Lane = the user's departments in
  `employee_departments` (not the note's lane - that is always the current one).
- The link is `projects.mention-link` (`ProjectMentionLinkController`), signed
  **relative** (so a proxy/scheme mismatch can't break it) and carries **no
  expiry**: the only clock is `notes_mentions.edit_expires_at`, set at the
  mention to `MENTION_EDIT_DAYS` (default 7, `config/mentions.php`) from now.
  Keep it that way - it is what lets an already-emailed link be ended or
  extended: `php artisan mentions:expiry end|extend [--days=N] [--user=ID]
  [--project=ID] [--include-expired] [--dry-run]`. Changing the env value
  affects new mentions only. Access starts when the user opens the link
  (`edit_link_opened_at`). Wrong user or altered link → 403. Expired → project
  opens read-only with a warning above the department tabs. The link redirects
  to `projects.show?mention=<id>` and the page words that notice from the
  mention's state (`MentionLaneEditService::noticeFor`), **not a session
  flash**: in the browser the projects list's `POST /project-list` was still
  running when the link was opened and saved its older session over the flash. A new mention starts a fresh window (editing a note
  re-sends its mentions, so it does too).
- `?department=<id>` on `projects.show` opens that department tab.
- **Adding** a note/file is now checked on the server too
  (`App\Livewire\Concerns\ChecksLaneEditAccess`): current lane, ghost
  Pre-Inspection (dept 7), or an open mention grant - before, only the Blade
  hid the controls and `departmentId` came from the browser. Zone tabs and
  editing/deleting one's own note are unchanged. A note/file added through a
  mention gets that department's latest task id, not the current lane's.
- Covered by `tests/Feature/MentionLaneEditTest.php`.

## Project acceptance — adder prices

The acceptance page (`projects/project-acceptance.blade.php`) shows a SNAPSHOT
taken when the review was sent (`project_acceptances`), never the live deal.
Each adder is a row under "Adder Total" with its price from `adders_detail`
(json `[{name, amount}]`, via `ProjectAcceptance::adderRows()`; the review PDF
uses the `adderLabel()` text form); `adders_list` still holds the names alone -
the assistant reads it - and is the fallback (price shown as "-").

- New acceptances write both through `ProjectAcceptance::adderSnapshot()`.
- Existing ones were recovered by migration `2026_11_24_000003` from
  `customer_adders` AS OF the review: adders are never edited in place (every
  change soft deletes the row and creates a new one), so the rows created by then
  and not yet deleted are the deal at that moment. Tried at `created_at`, then
  `updated_at` (pre-2025-12-09 snapshots were filled later by
  `acceptance:backfill-financials` from the deal as it was then), and used only
  when the names AND the Adder Total match the snapshot. `2026_11_24_000004`
  then filled the 5 whose names matched but whose Adder Total did not (the
  deal's `customer_finances.adders` had drifted from its rows) - agreed with the
  business, so on those pages the prices do not add up to the Adder Total.
  The 8 whose names never match keep the names alone. Do not "fix" the
  names-only rows from today's adders - the ledger shows today's prices, which
  differ from the review's wherever adders changed after it.

## Solar Quote - public roof sizing + estimate tool

A no-login page (own subdomain via `SOLAR_QUOTE_DOMAIN`, else `/solar-quote`):
address → roof (Google Solar API, or an outline the visitor draws) → bill and
day/night use → coverage → battery tier → review (price, savings, monthly
payments) → submit. Leads land in the CRM's **Solar Quotes** page (`Solar
Quotes` permission). **Read `docs/solar-quote.md` before changing it.**

- Brain: `SolarQuoteService`. Prices come from the catalogue's SELLING prices
  only (`module_types.amount`, `inverter_type_rates.base_cost`, battery
  `adders`, finance `loan_terms`/`loan_aprs`); never read the `internal_*`
  columns or `labor_costs` there - the page is public. Battery kWh and utility
  $/kWh are not in the catalogue, so they live in `config/solar_quote.php`.
- The browser never prices: it sends choices, `POST estimate` returns every
  figure, and `POST save` recomputes before storing.
- Markup is a placeholder (`SOLAR_QUOTE_MARKUP_PERCENT`, default 0 = redline).
- Assets are in `public/assets/solar-quote/` - a `public/solar-quote/` folder
  would shadow the route.
- **Upload your bill**: the visitor may upload a PDF electric bill; Claude Opus 5.5
  (`UtilityBillReader`, official `anthropic-ai/sdk`, `ANTHROPIC_API_KEY`) reads it
  and the quote is sized from its yearly use (`bill_token` → `solar_quote_bills`).
  Files on the private disk, shown in the CRM quote page. Net-metered bills are
  not used to size. See "Upload your bill" in the doc.
- Covered by `SolarQuoteTest`.

## General development notes

- Email/IMAP: `EmailFetchService`, `app/Console/Commands/FetchEmails.php` / `FetchAllEmails.php`, jobs in `app/Jobs`.
- Reporting/dashboards: `app/Livewire/*` (DynamicReportBuilder, charts, role dashboards).
- Deploy helpers: `deploy.sh` / `rollback.sh`. Activity audit via spatie activitylog (`activity_log` table).
- Tests live in `tests/` (PHPUnit + Dusk). The repo is on branch `main`.

### Deployment — what `deploy.sh` does after the pull

`deploy.sh` used to run `git pull` and nothing else, so the server kept serving
stale compiled Blade views and stale JS bundles: the new UI rendered correctly
on local but showed the old layout on production. It now does the follow-up work
itself, driven by what the pull actually changed (`git diff --name-only` between
the commit before and after):

- `composer.lock` newer than `vendor/composer/installed.json` (or no `vendor/` at all) → `composer install --no-dev --optimize-autoloader`. This one checks the *installed state*, not the pull: the release that first added these steps was itself pulled by the old script, so its own install never ran — a state check catches that, and any hand-made pull, on the next deploy
- `resources/js`, `resources/css`, `package.json`, or a Vite/Tailwind/PostCSS config moved, or `public/build` is missing → `npm install && npm run build`
- any of the above, or a pull that brought new commits → `php artisan view:clear`, `cache:clear`, `config:clear`
- nothing new to pull and nothing out of sync → exits early, no rebuild

Each step is skipped with a warning rather than aborting the deploy if its tool
is missing. Because the admin deploy page runs the script as the web user, the
script also finds its own binaries and gives itself a `HOME`: Composer 2 is
`composer2` on this host (a plain `composer` there can still be v1, which cannot
read a v2 `composer.lock`), so it tries `composer2`, `composer`, `composer.phar`
in that order, and picks the first `php` that reports 8.1+ over `php8.3` /
`php8.2` / `php8.1`. `PHP_BIN` / `COMPOSER_BIN` override the search, and
`DEPLOY_WEBROOT` / `DEPLOY_BRANCH` override the target. **Migrations are not run
by the script** — pulling code is safe to repeat, changing the schema is not.

The deploy page (`/admin/deploy`, Super Admin only — the URL is lower-case, as
Laravel routes are) has a **third button** for them: it lists the migrations this
database has not run, asks for confirmation naming the count, then runs
`migrate --force` and logs the output to `deploy_logs` beside the deploys. With
nothing pending the button is disabled and says so; when the status cannot be
read (no migrations table yet) it stays enabled and the page says the list is
unknown. There is deliberately **no `migrate:rollback` button** — it drops
columns and the data in them, and a wrong press cannot be undone from a web
page, so that one stays on the command line.

Root cause of all this: shared Hostinger hosting — no CI/CD pipeline, no
post-receive hook, so the deploy script is the only place this can live.

## Same-name projects — the Site Label

Two projects can share a customer name (second house, unit, ADU, new deal after
a cancel, or two people). `projects.site_label` tells them apart and the name is
built from it: `First-Last - <Site Label>`. **Read `docs/site-labels.md` before
changing it.** Brain: `ProjectSiteLabelService`.

- A NEW project whose first + last name is already taken (letters only, case
  ignored) always gets a label: the typed one, else its street without the
  house number (`labelForNewProject`, also server-side). Two of one name may not
  share a label. **Existing projects never change by themselves** (client
  decision pending): not when a same-name one is created, and editing one does
  not require a label (`required: false`) - only a typed label renames it.
  Never compare raw `project_name` to find duplicates - use `sameName()`.
- Customer + intake create/edit forms: field + live check
  (`customer/partials/site-label*.blade.php`, `GET customers/same-name-check`,
  which counts but never describes a match the user cannot open). An update
  without the `site_label` key keeps the label on file.
- Shown as `Site Label · #code` under the board card name
  (`$project->name_without_label` / `site_line`), as chips + "Same name:" links
  on the project page, and as `#code · name · city` in the Transaction Portal /
  Import pickers (`pickableProjectLabels`).
- Existing data: **deliberately not backfilled** - the team labels projects by
  editing them. `php artisan projects:site-labels [--dry-run]` exists but is not
  to be run unless the user asks (it renames customers: "Guan - 61st Ave" ->
  "Guan" + label).
- Covered by `ProjectSiteLabelTest`.

## New Construction — a flag on the project, not a lane

ADU and New Construction are the same thing, shown everywhere as **New
Construction** (client, 2026-12-14). The column keeps its old name.

- **The flag is `projects.is_adu`** (migration `2026_12_14_000002` copied each
  customer's value - every live customer had one project). The customer and
  intake forms keep the field where it was, write it to the project, and read
  it from the project. `customers.is_adu` is still written (rollback) but never
  read - drop it in a later release. A request without `adu` keeps the stored
  value.
- **The New Construction lanes are retired.** `sub_departments.is_active`
  (`2026_12_14_000001`) switches a lane off: off the board
  (`ProjectController::projectQuery`, `ProjectService`), out of every move list
  (`scopeSelectableForMove` includes `active()`), never a starting lane. Not the
  same as `show_in_move_list = 0` (a CLOSED lane: still on the board, can only
  move back). The rows stay so Department Logs keep their names.
- **New jobs start in `SubDepartment::firstOpenLane(1)`** (New Deals): active,
  open to moves, lowest order, never New Construction. The intake form used to
  look for an "ADU" lane that does not exist. Editing a customer no longer
  re-picks the lane (it used to throw a project back to New Deals) - only a
  project in a switched-off lane is moved.
- The move bar no longer limits flagged projects to New Construction lanes.
- Operations → Sub Departments marks a switched-off lane "Switched off" (row
  greyed). The assistant's Text-to-SQL grounding lists active lanes only and
  says New Construction = `projects.is_adu = 1` (cache key `_v8`).
- Symbol: `nc-badge` beside the days on board + Zones cards, and a "New
  Construction" chip in the project header.
- **Hide New Construction** checkbox (client, 2026-12-14) on the projects
  board (beside the search) and the Zones board (under its toolbar). It sends
  `hide_nc=1`; `Project::scopeWithoutNewConstruction()` is applied in
  `ProjectController::projectQuery`, **`ghostProjects()`** (the Pre-Inspection
  lane is a query of its own) and `ZoneController::filteredProjects` (lanes, the
  Pre NTP / Archived box counts and the open box). Hidden projects stay hidden
  from the search too (client decision). Remembered per board in the browser
  (`localStorage` keys `crm.board.hideNewConstruction` /
  `crm.zones.hideNewConstruction`), default off; beside it, "(N hidden)".
  Covered by `HideNewConstructionTest` + a case in `CustomerProjectWorkflowTest`.
- **Live data:** run by hand once after deploying + migrating:
  `php artisan projects:retire-new-construction-lanes --dry-run`, then without
  `--dry-run`. Moves every project in a New Construction lane (and the task it
  is in now, not older rows) to its department's `firstOpenLane`, logs it, then
  sets the lane `is_active = 0`. Stops before writing if a department has no
  open lane; flags are never changed (projects in the lane without the flag are
  listed); safe to run twice. Back up `projects`, `tasks`, `sub_departments`
  first. On 2026-12-14 live had 36 projects in 7 lanes; #1154 and #1237 were in
  one without the flag; their customers (200, 287) were given the flag on live
  on 2026-12-14 (client decision), so the migration copies it to both projects.
- Covered by `RetireNewConstructionLanesTest`, plus cases in
  `CustomerProjectWorkflowTest` and `IntakeFormWorkflowTest`.

## Guest links — read-only project access without a user

An outside sub-contractor gets a link (`/guest/project/{token}`) to ONE
project's department notes, fields and files, read-only, no login. **Read
`docs/guest-links.md` before changing it.** Brain: `ProjectGuestLinkService`
(what is shown, `FIELDS` / `NEVER_SHOWN`), guest side `GuestProjectController`
(plain HTML, GET only, every failure a 404), staff side
`ProjectGuestLinkController` + `projects/partial/guest-links-modal` (permission
`Project Guest Links`). Files are streamed per link + project, never by their
public URL. A new department field is hidden from guests until added to
`FIELDS`; never add money or customer contact fields there. Covered by
`ProjectGuestLinkTest`.

## Customer phone format

`customers.phone` is stored as `(123) 123-9090`. `App\Support\PhoneNumber` is the
one place that reads/writes that shape (`format` → null when not a 10-digit US
number, a leading `1` is dropped; `formatOrKeep` leaves unreadable values alone).

- Forms (`customer/create|edit`, `intake-form/create|edit`) mask the input with
  `partials/phone-mask` (`data-phone-mask`). A stored value that is not a full
  number is shown as saved, never reformatted on load.
- `CustomerController` requires 10 digits, **except** when the phone is the
  customer's current stored value - so an old odd number never blocks editing
  other fields. The intake form formats but does not require a phone.
- The board search (`applyProjectSearch`) also matches phones by digits, since
  `9096302052` is not a substring of `(909) 630-2052`.
- Existing rows: `php artisan customers:format-phones [--dry-run]` (soft-deleted
  included, idempotent, lists what it could not convert). **`deploy.sh` does not
  run it** - run it by hand once after deploying.

## Third Party Credit → Solar + Battery TPO Credit

For the finance options that split the contract (`FinanceOption::usesCustomerPortion()`)
the customer form collects a **Solar TPO Credit** and a **Battery TPO Credit**
instead of one Third Party Credit.

- Which options split is **data**: the **TPO Credit Split** Yes/No dropdown in
  Operations → Finance Options (`finance_options.uses_tpo_split`). It used to be
  hard-coded to ids 9 / 10 (Prepaid PPA, Wheelhouse Credit Union); migration
  `2026_11_24_000001` switched those two on. The customer create/edit JS reads it
  from the option's `data-tpo-split` - never re-add an id check there.
- **Dealer Fee Base** (same editor, `finance_options.dealer_fee_base`:
  `contract_amount` | `customer_portion`) says what the dealer fee % is charged
  on. Was hard-coded `finance_option_id === 10` (Wheelhouse); migration
  `2026_11_24_000002` set Wheelhouse to Customer Portion, everything else -
  Prepaid PPA included - stays on Contract Amount. Customer Portion needs TPO
  Credit Split = Yes (validated; `FinanceOption::chargesDealerFeeOnCustomerPortion()`
  also requires it). The fee is computed in the browser - customer create/edit and
  the intake forms (`public/customer/create.js`) read `data-dealer-fee-base` -
  and the server stores the posted `dealer_fee_amount`; saved customers are not
  recalculated until re-saved.

- `customer_finances.third_party_credit` still holds the **total** (Solar + Battery),
  so `customer_portion = contract_amount - third_party_credit` holds for every row,
  and Wheelhouse's dealer fee, finance milestones, reports and the assistant keep
  reading one figure. `customer_portion` is computed on the server, never taken
  from the form's read-only box.
- Rows saved before the split are untouched. `tpo_split` (0 on them) plus a credit
  above 0 = `CustomerFinance::keepsSingleThirdPartyCredit()`: the edit form and the
  project ledger keep showing the single Third Party Credit for those. Decided from
  the stored row, not from which fields the request sent.
- The intake form has no credit fields but sets the contract and finance option,
  so `IntakeFormController::customerPortionFields()` recomputes the portion from the
  credit on file (it used to leave it stale, and 0 on create). Its script
  (`public/customer/create.js`, intake forms only) charges Wheelhouse's dealer fee
  on contract minus that credit, read from `#contract_amount[data-tpo-credit]`.
- `ProjectController::projectAdders` writes only the finance fields the request
  sent. The project page's adders form carries none of them (the finance boxes are
  display-only, outside the form), but Enter in its Amount box submits it - and
  with strict mode off the absent fields were stored as 0 over the deal.
- Covered by `CustomerProjectWorkflowTest` and `ProjectFinancialLedgerTest`.

## Per-email switches on the profile

Each user chooses which system emails they get (Profile → Email Preference).
`users.email_preference` is the **master** switch; `users.email_opt_outs` (json
array of template keys, null = none) lists the emails switched off. A template
the user has never seen is on.

- **One check everywhere:** `User::wantsEmail('<template_key>')` (master on + key
  not opted out + has an address). Every notification gates its `mail` channel
  on it in `via()` (the bell/`database` entry always goes). `acceptance_review_sent`
  is a direct send in `ProjectController`, gated the same way.
- **Which templates appear:** those flagged `'per_user' => true` in
  `config/notification_templates.php` (13 today). `acceptance_review_status`
  (fixed engineering@ address) and `finance_milestone_triggered` (recipient list)
  go to no user, so they have no switch and always send. **A new template that
  goes to one user must be flagged `per_user` AND its notification must call
  `wantsEmail()`** - otherwise it ignores the profile.
- Master off → the per-email inputs are disabled and not submitted;
  `ProfileController` then keeps the stored choices. A form without
  `email_templates_submitted` changes nothing.
- Migration `2026_11_02_000001`: users whose old switch was OFF start with all 9
  templates opted out (so turning the master on does not suddenly send them
  everything); users who had it ON start with none opted out.
- Before this, only the @mention email honoured the old toggle; the other
  user-facing emails ignored it.

**Project Ready for NTP Submittal** (`ntp_submittal_ready`, per user): the
first time a project's Permit Approval Date is entered, every Funding Manager
gets "Project Ready for NTP Submittal - <project>" / "<project> is ready for NTP
submittal - <finance option>". Sent from `ProjectDateChangeNotifier`
(`notifyFundingManagers`, before the sales-person check so a project with no
sales person still sends it); a revised or removed date sends nothing. Covered
by `NtpSubmittalReadyEmailTest`.

**Project Ready for M1 Submittal** (`m1_submittal_ready`, per user): the same
for the **Inspection Approval Date** - its first entry sends every Funding
Manager "Project Ready for M1 Submittal - <project>" / "<project> is ready for
M1 submittal - <finance option>". Email only, no zone move. Both live in
`ProjectDateChangeNotifier::FUNDING_MANAGER_EMAILS` (date column -> job); a
third such email is one line there plus its template, notification and job.
Clearing the date and entering it again counts as a first entry, so it sends
again (as NTP does). Covered by `M1SubmittalReadyEmailTest`.

**Project Ready for M2 Submittal** (`m2_submittal_ready`, per user): the same
for the **PTO Approval Date** - "Project Ready for M2 Submittal - <project>" /
"<project> is ready for M2 submittal - <finance option>". (It was the System
Activation Date for a day; the client moved it to PTO on 2026-12-09. The
activation date now sends nothing.) The Funding Manager dates are detected on
their own (`firstEntries`), separate from the sales person's `TRACKED_FIELDS`,
so a date can be in one list only; write sites read the old values through
`ProjectDateChangeNotifier::watchedFields()` (both lists) - never
`array_keys(TRACKED_FIELDS)`, or a date only in `FUNDING_MANAGER_EMAILS` looks
newly entered on every save. Covered by `M2SubmittalReadyEmailTest`.

**Daily Follow Ups (6 AM)** (`daily_follow_ups`, per user, on by default -
client, 2026-12-15): every morning at 6 AM `America/Los_Angeles` (PST and PDT,
`app/Console/Kernel.php`) each employee gets their open `project_follow_ups`
(status not Resolved, project not deleted) due **that day and overdue**, in two
tables (Due today / Overdue: project link, lane or zone, notes, due). Later
dates are never listed; an employee with nothing due by the day gets no email
(client decision). Brain `DailyFollowUpDigestService`, command
`php artisan followups:daily-digest [--dry-run] [--date=YYYY-MM-DD]`,
notification `DailyFollowUpsNotification`. The tables are passed as one HTML
placeholder (`{follow_ups}`) built on a single line with the notes escaped:
the mail layout is Markdown, and an indented line or blank line would turn it
into a code block. **Needs the scheduler cron** (`schedule:run` every minute) -
on 2026-12-15 live had none (`crontab -l` empty, no email fetched since
2026-11-04); turning it on also starts the other scheduled jobs. Mail is sent
synchronously, one per employee; a failure is logged and the rest still go.
Covered by `DailyFollowUpDigestTest`.

## Email template tags — per record, not per email

A template's tags are its own `placeholders` (values the sender passes: who
triggered it, the note text) **plus** every tag of the records listed under its
`records` (`project`, `customer`, `ticket`, `survey`). Record tags live in
`config/notification_tags.php` and are read from the model at send time, so a
ticket email can use `{project_url}` / `{customer_phone}` without its
notification class changing.

- Senders pass the models as the third argument:
  `render($key, $data, ['ticket' => $ticket])`. A record not passed is reached
  through its `from` relation (ticket → project → customer). Only tags the
  template uses are read.
- A value in `$data` wins over a record tag of the same name. Record values are
  HTML-escaped in the body (they are user-typed DB text), plain in the subject.
- **Adding a tag** = one line in `config/notification_tags.php` (`path`,
  `format: date`, `route` or `url`). It appears in every email that carries
  that record. Never add finance/cost/profitability fields or credentials —
  these emails go to sales partners and sub-contractors.
- The editor (Operations → Email Scripts → template) groups the chips by
  record. Covered by `tests/Feature/NotificationTemplateTagsTest.php`.
