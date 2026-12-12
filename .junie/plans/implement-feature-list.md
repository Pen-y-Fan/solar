---
sessionId: session-261212-095352-1me2
---

# Requirements

### Scope
- Discover the account’s current import and export tariffs, refresh their rates daily, retain historical rates, and move Octopus requests to the new API host.
- Factor battery storage cost and 20% efficiency overhead into strategy decisions, while keeping estimated import/export cash costs separate for comparison with Octopus readings.
- Run Solcast fetches on a schedule instead of chart rendering, and document Docker operation and recovery.
- Add a monthly Cost page comparing actual meter costs with strategy estimates. Show daily import spend in red above zero and export credit in green below zero, with filled lines. Default to the current month; offer it and the preceding 11 months in descending order.
- Fix the inverter fetch notification to display `dd-mm-yyyy` and default its date to yesterday, or today when yesterday has already been fetched.

### Time and accounting
- Strategy cycles run from 16:00 to 16:00 `Europe/London`: normally 48 half-hour slots, or 46/50 across daylight-saving changes. The Cost page uses London calendar days instead.
- Reset the remaining battery’s average storage value at 02:00 London time to that slot’s Flux import rate × 1.2. Include grid top-ups at their rate × 1.2 and PV top-ups at zero cost.
- Actual and estimated import/export cash totals exclude battery valuation adjustments and standing charges; missing readings or rates must not be presented as zero costs.

# Technical Design

### Existing integration
- `AgileImport` and `AgileExport` actions populate existing half-hour rate models used by strategy and charts. `Account` fetches account data; `OutgoingOctopus` currently hard-codes export overrides.
- `GenerateStrategyAction`, `StrategyCostCalculator`, and `CalculateBatteryPercentage` generate and compare strategies. `DateUtils` currently adds a fixed UTC day and generation limits results to 48.
- `app:forecast` already dispatches both Solcast requests through the command bus and allowance service. The two Solcast chart widgets currently dispatch on render; production Supervisor already runs Laravel’s scheduler.

### Design and contracts
- Resolve import and export agreements using the configured MPANs and agreement validity dates. Fetch each product/tariff’s unit rates from the account-derived identifiers, follow pagination, and normalize effective ranges to UTC half-hour rows in the existing rate tables. Refresh the required current and upcoming coverage daily, including tariff transitions; update applicable interval prices without overwriting unrelated history. Retain the last valid data on failures and report missing coverage. Store both VAT values and use import VAT-inclusive and applicable export VAT-exclusive rates for cash calculations.
- Centralize the API base URL in `config/octopus.php`, defaulting to `https://api.oegb-kraken.energy`; apply it to account, tariff, and meter actions. Remove the export override from consumers when valid account-derived prices are available, retaining historical fallback only for intervals without stored rates. Do not log account credentials or full account payloads.
- Add a battery ledger tracking stored kWh and weighted-average pence/kWh per slot: discharge removes energy at the current average; grid charge adds `kWh × rate × 1.2`; PV charge adds kWh at zero cost. Persist the selected strategy’s closing average for use by the next cycle. When prior history is absent, initialize from the relevant Flux rate with a visible fallback; fail clearly if that rate is unavailable.
- Keep `cashCostPence = (householdImportKwh + gridChargeKwh) × importRate - exportKwh × exportRate`. Maintain a separate efficiency-aware comparison value using the battery ledger, avoiding charging the same stored energy twice and excluding the 02:00 bookkeeping revaluation from profit or loss. Use that comparison for strategy selection while preserving cash totals and manual overrides.
- Calculate local start and end independently, convert to UTC, and use half-open ranges without a fixed 48-row limit throughout affected strategy generation and reads.
- Schedule `app:forecast` every eight hours in UTC, respecting the existing combined six-call default allowance, minimum intervals, and backoff. Schedule tariff refresh daily; prevent overlapping runs. Charts read stored data only. Document manual command execution, scheduler inspection, logs, and container restart; add a restart UI only if an authorized, narrowly scoped mechanism is supported without exposing shell or Docker control.
- Add a read-side monthly query that independently aggregates `OctopusImport`, `OctopusExport`, rate rows, and strategy slots by London calendar day. Return separate actual and estimated import/export values in pounds, with missing or incomplete data flagged; do not require matching import and export rows. Wire it into a Filament page and filled chart.
- Determine yesterday’s inverter-data presence using a London-day UTC range; preserve the command’s `Y-m-d` payload and format only the notification for display.

### File structure
- Modify `config/octopus.php`, `app/Domain/Energy/Actions/{Account,AgileImport,AgileExport,OctopusImport,OctopusExport}.php`, `app/Domain/Energy/Models/OutgoingOctopus.php`, and affected rate consumers; add a CQRS-mapped tariff refresh command/handler and Artisan entry point under existing application and console directories.
- Modify `app/Domain/Strategy/{Actions/GenerateStrategyAction.php,Services/StrategyCostCalculator.php,Helpers/DateUtils.php}` and `app/Helpers/CalculateBatteryPercentage.php`; add a battery-ledger value object/service and a migration for the selected slot’s average cost.
- Modify `routes/console.php`, `app/Filament/Widgets/{SolcastActualChart,SolcastForecastChart}.php`, and `docs/solcast-api-allowance.md`.
- Add a monthly query under `app/Application/Queries/Energy` and a Filament Cost page and chart under existing `app/Filament` directories; modify `app/Filament/Resources/Energy/Inverters/Pages/ManageInverters.php`.
- Extend corresponding PHPUnit tests under `tests/Unit` and `tests/Feature`; update `docs/tasks.md` only for matching completed tracked tasks.

### Data flow
```mermaid
graph LR
A[Octopus account and rates] --> B[Existing rate tables]
B --> C[Strategy and battery ledger]
B --> D[Monthly cost query]
E[Meter readings] --> D
C --> D
D --> F[Cost page]
G[Scheduler] --> H[Solcast command]
H --> I[Stored forecasts]
I --> J[Solcast charts]
```

# Testing

### Validation
- Use HTTP fakes for account agreements, new API URLs, pagination, tariff changes, historical preservation, failures, VAT treatment, and missing rates; test command-bus mappings and scheduled refreshes.
- Unit-test weighted battery costs, 20% overhead, discharge, PV charging, 02:00 reset, cross-cycle carryover, missing history, and separation of decision cost from cash cost. Test normal and daylight-saving strategy boundaries and manual overrides.
- Test Solcast scheduling, allowance/backoff behavior, and that rendering either chart makes no external request.
- Test monthly actual versus estimated totals, missing data, independent meter streams, signed rates, month selection, and daylight-saving boundaries. Test inverter defaults and UK-formatted notifications.
- Run affected PHPUnit tests while implementing, then run `composer all` and domain coverage checks as required by the project guidelines.

# Delivery Steps

### ✓ Step 1: Refresh account-specific Octopus rates
Account-derived import and export rates are available in the existing rate tables.

- Centralize and update the Octopus API host across account, rate, and consumption actions.
- Resolve agreement and tariff identifiers from the configured MPANs; fetch, paginate, normalize, and safely upsert historical and upcoming rates.
- Add the mapped refresh command and schedule it daily; remove inappropriate hard-coded export overrides.
- Test tariff transitions, missing data, API errors, preservation of history, and command mappings.

### ✓ Step 2: Implement battery storage-cost ledger
Battery simulation tracks an efficiency-adjusted weighted average without changing cash totals.

- Extend the battery calculation DTOs and add a domain ledger for grid charging, PV charging, and discharge.
- Apply the 02:00 Flux-rate reset and handle missing initial valuation explicitly.
- Add a migration and model support for persisting the selected slot’s closing average.
- Add domain tests for the ledger, reset, carryover data, and cash-cost separation.

### ✓ Step 3: Integrate battery value into strategy selection
Strategy generation uses battery economics and respects London cycle boundaries.

- Update `StrategyCostCalculator` and `GenerateStrategyAction` to compare efficiency-aware results while retaining reported cash costs and manual overrides.
- Carry the prior cycle’s closing battery value into the next cycle.
- Update `DateUtils` and affected range queries to support 46-, 48-, and 50-slot cycles.
- Test strategy choices, persistence, missing rates, manual behavior, and clock changes.

### ✓ Step 4: Schedule Solcast fetching and document operations
Solcast charts display stored forecasts without initiating API calls.

- Remove request dispatch from both Solcast chart widgets and schedule `app:forecast` every eight hours in UTC with overlap protection.
- Preserve the existing allowance and backoff policy.
- Update `docs/solcast-api-allowance.md` with production Docker execution, monitoring, and recovery instructions; provide a restart action only if safely supported.
- Test chart rendering, the schedule, and allowance behavior.

### ✓ Step 5: Add monthly actual-versus-estimated Cost page
The Cost page compares daily actual and predicted import spending and export credit.

- Add a CQRS query that independently aggregates meter readings and strategy slots using London calendar days and applicable historical rates.
- Create a Filament page with filled red import and green export datasets and a current/previous-11-month selector.
- Surface incomplete data instead of treating absent readings or rates as zero.
- Test date selection, calculations, chart series, missing data, and daylight-saving dates.

### ✓ Step 6: Correct inverter fetch dates and finish validation
The inverter fetch action chooses the expected date and shows a UK-formatted notification.

- Update `ManageInverters` to check yesterday’s London-day readings and choose yesterday or today accordingly.
- Keep the command date in ISO format while formatting the notification as `dd-mm-yyyy`.
- Extend the existing Filament tests for both defaults and the notification.
- Run the full `composer all` suite and required domain coverage checks; update matching completed task checkboxes.