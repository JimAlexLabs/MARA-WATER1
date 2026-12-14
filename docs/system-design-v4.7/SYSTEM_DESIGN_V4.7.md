# AFRIGIG PAYHUB · Mara Water · System design v4.7

Branch: `system-design-v4.7`. Design and prototype only. Nothing on the live app, the live API or the live database changes from this branch.

Prototype: `prototype/v4.7/` (open it with `python3 -m http.server 4747` from that folder, then go to http://127.0.0.1:4747). Screens: `docs/system-design-v4.7/screens/`.

---

## 1. The goal in one paragraph

One simple system with seven areas: **Today, Sell, Stock, Books, People, Plan, Log**. Every sale, expense, payment and stock movement is entered once, and the books, stock and statements update from that single entry. Three checks must always agree: bales produced against bales sold and bales in the store; money sold against money on the Paybill, money still owed and cash; and our Paybill balance against the AfriGig statement. The books are kept in double entry and produce the statements an accountancy firm would draft under IFRS for SMEs, which ICPAK adopts for small and medium entities in Kenya. Every record keyed in since the start stays.

---

## 2. What exists today

Counted on 14 December 2026 from the live system.

| Part | Count |
|---|---:|
| Frontend pages and panels | 41 pages, 22,045 lines |
| Director menu destinations | 22 |
| Backend models | 77 |
| API controllers | 54 |
| Services | 38 |
| API routes | 365 |
| Database migrations | 72 |
| Live database tables | 138 |
| Live records | 3,788 |

### 2.1 Every current page and where it lives in v4.7

| Current page or module | v4.7 home | What happens to it |
|---|---|---|
| Dashboard, Analytics, Investor summary | Today | Merged. One home with the three checks and the position. Investor gets a read-only Today. |
| Reports | Books › Statements, plus export | Statements replace most reports. Excel and PDF exports stay. |
| Issues, Discrepancies, Notifications | Today › Needs action | One exceptions list. Old rows kept and shown in it. |
| Sales (orders), Driver log sale, Driver sales | Sell | One point of sale, one sales table. |
| Debt sales, Debtor ledger, Customer detail | Sell › Customers | One customer account per customer, fed by the books. |
| M-Pesa payments, Direct Paybill, STK prompts | Sell (pay by Paybill) and Books › Paybill check | Payment is taken on the sale. Statement lines are matched in one place. |
| Pricing | Sell (price sits on the product) | Price list kept, edited from the product. |
| Refills | Sell (refill products) | Refills become products with their own price. Old tallies kept. |
| Inventory, Main stock warehouse | Stock | One stock ledger for bales and materials. |
| Production, Packaging runs, Batches, BOM | Stock › Production | Production adds bales and uses materials in one entry. |
| QA, Water tests | Stock › Production (quality step) | A batch cannot be released until its test passes. |
| Driver trips, dispatch and return sheets | Stock › Vehicle (load and return) and Sell | Loading moves bales to the vehicle. Sales and returns move them out. Sheets still print. |
| Fleet, Fuel logs, Vehicle repairs | Stock › Vehicle | Fuel and repairs post as expenses from the same screen. |
| Finance, Petty cash, Invoices | Books | One journal. Petty cash becomes the cash-on-hand account. |
| Planning › Accounts, Director ledger | Books and Plan | The admin-owed figure becomes the director current account. |
| Supplier ledger, Supply orders | Books › Suppliers | Supplier accounts fed by purchases and payments. |
| HR, Attendance, Payroll, Payslips, Staff loans, Salary templates | People | One staff record, one payroll run that posts to the books. |
| Employment contracts | People › Contracts | Electronic and written copies stay downloadable. |
| Planning (cost build, SKU margins, trip P&L, profit split), Operations, Restart plan, Competitor prices | Plan | Plan reads the books instead of separate inputs. |
| Audits, Deletion log, Reset logs, Backups | Log | One append-only log. |
| Users, Roles, Settings, Danger zone | Admin (director only) | Kept. Danger zone archives, never deletes. |

---

## 3. What the live books show

These figures come from the live system on 14 December 2026. They are why the three checks matter.

| Check | Figures | Result |
|---|---|---|
| Bales | 2,193 produced, 1,641 sold | **552 bales should be in the store.** No count is on the system to confirm it. |
| Money from sales | KES 598,880 sold. KES 491,543 reached the Paybill. Debts list KES 129,240. Cash outside KES 0. | **Off by KES 21,903.** More was collected or listed as owed than was sold. |
| Customers owe | Books say KES 107,337 (sales less Paybill receipts). Debts list says KES 129,240. | **Debts list is KES 21,903 higher than the books.** Same gap as above. |
| Paybill | Our books KES 4,410 after the four withdrawals recorded today and KES 91,711 of later collections. Statement closing KES 10,000. | **Off by KES 5,590.** KES 91,711 of collections is not yet matched to a sale. |
| Director | All 94 expense lines, capital purchases, the I&M float and every withdrawal posted in double entry | **KES 156,116 owed to the director.** Same as the live accounts page. |

Other findings from the live data:

- Bales sold are counted three different ways. Accounts count 1,641. Trip lines record 1,363 sold. Orders record 970 bottled bales. Sales live in two tables (`orders` and `driver_trip_sales`) and the accounts page picks between them.
- Stock goes negative. Dark Blue 28mm caps show **−15,944** in the main warehouse, and 5L containers show −8. The system lets stock leave that was never received.
- The AfriGig statement is typed into PHP (`UtilityAccountStatement.php`). Each new statement means a code change and a redeploy.
- The Accounts page recomputes the whole position every 10 seconds.
- 22 products exist and 7 have been produced. Mara Water, Grace and Platinum ranges have no sales.
- The chart of accounts has both `5310 Electricity` and `5460 Tokens` for the same cost, and `5020 NSSF/NHIF` although NHIF was replaced by SHIF.
- The KES 405,000 paid in by Derrick and Diana is shown as capital on the accounts page and as money to repay in the finance summary. It has to be one or the other.
- A KES 25,000 outside loan at 20%, due 6 November 2026, sits in the finance summary but on no ledger.
- 19 of 31 M-Pesa prompts succeeded (KES 32,155). The other 12 failed or were cancelled.

---

## 4. Repetition and what to remove

Nothing below deletes a record. "Merge" means the old table becomes read-only and its rows are carried into the new one with a link back.

| Repeated today | v4.7 | Action |
|---|---|---|
| Dashboard, Analytics, Reports and Investor show the same figures | Today, plus statements in Books | Merge four pages into one |
| Two sales paths: `orders` and `driver_trip_sales` | One `sales` table with a channel (shop, route, Paybill) | Merge |
| Three debt stores: `debts`, `debt_tickets` (with items and payments), `debtor_ledger_entries` | Customer accounts fed by journals | Merge |
| Five money stores: petty cash, director ledger, supplier ledger, invoices, the computed accounts position | One journal | Merge |
| Statement typed into PHP | Statement import (CSV from AfriGig) | Replace |
| Seven stock stores: stock items, stock moves, active stock levels, correction requests, reconciliation reports, finished-goods backorders, SKU aliases | One stock ledger of moves, with balances | Merge |
| Summary tables: sales summary, daily production summary, QA compliance summary, debt ageing, fleet utilisation | Computed from the books and stock ledger | Retire as copies, keep rows |
| Issues and Discrepancies | One exceptions list on Today | Merge |
| Planning and Operations pages | Plan | Merge |
| 22 products, 7 in use | 7 active, 15 archived | Archive |
| 560 notifications, 183 login tokens, 181 sessions | Expire after 90 days | Housekeeping, not business records |
| Accounts page recomputed every 10 seconds | Balances updated when an entry is posted | Replace |

---

## 5. The three checks

These sit at the top of Today and on every relevant screen. A difference stays red until someone explains it.

**Bales**

```
bales produced − bales sold − bales written off = bales that should be in the store
bales that should be in the store − bales counted = stock difference (must be 0)
```

**Money from sales**

```
bales sold × price = money on the Paybill + money customers still owe + cash not yet banked
```

**Paybill**

```
Paybill balance in our books = closing balance on the AfriGig statement
```

Rules that keep the checks true:

1. A sale cannot complete without a payment method: Paybill with a unique M-Pesa receipt, cash, or debt with a due date.
2. A receipt number can only be used once.
3. Stock cannot leave a store or vehicle that does not hold it.
4. A Paybill statement line is either matched to a sale or debt payment, or held in **unallocated receipts** until it is.

---

## 6. The books

### 6.1 Standard

- Double entry. Every entry has equal debits and credits. The trial balance always balances.
- Prepared under **IFRS for SMEs**, which ICPAK adopts for small and medium entities in Kenya.
- Statements: statement of financial position, statement of profit or loss, statement of changes in equity, statement of cash flows (direct method), and notes.
- Period: monthly management accounts. The financial year end is set with the accountant.
- No entry is ever deleted or edited after posting. A mistake is corrected with a reversing entry, and both stay on record.
- Each month is closed after the bank and stock checks agree. A closed month cannot be posted to.

### 6.2 Chart of accounts

Built on the existing `chart_of_accounts` table and codes.

| Code | Account | Type |
|---|---|---|
| 1000 | I&M Bank | Asset |
| 1001 | M-Pesa Paybill 4321343 | Asset (new) |
| 1010 | Cash on hand (replaces petty cash) | Asset |
| 1100 | Trade receivables | Asset |
| 1200 | Raw materials and packaging | Asset |
| 1210 | Finished bales | Asset |
| 1500 to 1520 | Vehicles, plant and machinery, office equipment | Asset |
| 2000 | Trade payables | Liability |
| 2100 | Accrued expenses | Liability |
| 2150 | PAYE, NSSF, SHIF and housing levy due | Liability (new) |
| 2200 | VAT payable | Liability (used only once VAT-registered) |
| 2300 | Director current account | Liability (new) |
| 2400 | Unallocated receipts | Liability (new) |
| 3000 | Owners' capital | Equity |
| 3100 | Retained earnings | Equity |
| 4000 | Revenue, bottled water | Income |
| 5100 to 5140 | Bottles, labels and baling paper, caps and seals, production wages, inward transport | Cost of sales |
| 5000, 5010 | Salaries, employer NSSF and housing levy | Expense |
| 5200 | Fuel and vehicle running | Expense |
| 5310 | Electricity (tokens). Replaces 5460 Tokens. | Expense |
| 5330 to 5440 | Phone and software, advertising, bank charges, office, repairs, licences and fines | Expense |
| 5900 | Other expenses | Expense |

### 6.3 Posting rules

Each action on the screen posts one entry. Users never pick debits and credits.

| Action | Debit | Credit |
|---|---|---|
| Sale paid on Paybill | 1001 Paybill | 4000 Revenue |
| Sale paid in cash | 1010 Cash on hand | 4000 Revenue |
| Sale on debt | 1100 Trade receivables | 4000 Revenue |
| Customer pays a debt | 1001 Paybill | 1100 Trade receivables |
| Paybill line not yet matched | 1001 Paybill | 2400 Unallocated receipts |
| Matching that line to a debt | 2400 Unallocated receipts | 1100 Trade receivables |
| Cash banked to the Paybill | 1001 Paybill | 1010 Cash on hand |
| Expense paid from the Paybill | Expense account | 1001 Paybill |
| Expense paid by the director | Expense account | 2300 Director current account |
| Expense on credit | Expense account | 2000 Trade payables |
| Paybill withdrawal to the director | 2300 Director current account | 1001 Paybill |
| Repaying the director | 2300 Director current account | 1001 Paybill or 1000 Bank |
| Materials bought | 1200 Raw materials | Paybill, director or payables |
| Production run (at standard cost) | 1210 Finished bales | 1200 Raw materials and 5130 wages |
| Bales sold (cost) | Cost of sales | 1210 Finished bales |
| Owners pay in capital | 1001 Paybill | 3000 Owners' capital |
| Payroll | 5000 Salaries, 5010 Employer contributions | 2150 Statutory deductions, 2100 Net pay due |
| Stock write-off after a count | 5900 or cost of sales | 1210 Finished bales |

### 6.4 Kenya-specific items

Rates are settings, not code, and are confirmed with the accountant each budget.

- Payroll: PAYE bands with personal relief, NSSF, SHIF at 2.75% (minimum KES 300), and the affordable housing levy at 1.5% from employee and employer. SHIF and the housing levy are deducted before PAYE.
- VAT: registration is required once taxable turnover passes KES 5 million in 12 months. Until then account 2200 stays unused.
- KRA eTIMS: supplier invoices without an eTIMS reference are flagged, because they may not be allowed as tax deductions.
- Withholding and excise questions on bottled water go to the tax adviser before the first return.

### 6.5 Opening the books from existing records

The prototype already does this from live totals, and it balances.

| Opening entry | Amount (KES) |
|---|---:|
| Owners' money paid into the Paybill | 405,000 |
| Bottled sales on the app, 1,641 bales | 598,880 |
| Customer money received on the Paybill | 491,543 |
| Paybill withdrawals to 6 December | 865,033 |
| Paybill withdrawals recorded on 14 December | 118,811 |
| Later collections not yet matched | 91,711 |
| First bottles, caps, labels and transport, held as inventory | 361,956 |
| Company phone | 19,000 |
| I&M COGS float still held | 76,450 |
| 94 expense lines | 682,554 |
| Salary still to pay | 10,000 |

Result: trial balance KES 1,261,707 on both sides, director current account **KES 156,116 owed to the director**, and a loss of KES 93,674 for the period before the closing stock count is valued.

In the full build every opening entry is posted from the source record itself (each order, trip sale, M-Pesa payment, petty cash line, purchase and payslip), with a link back to that record.

---

## 7. Keeping every record

1. **No table is dropped.** Old tables stay in the database and become read-only once their rows are carried over.
2. **Each carried-over row keeps a link.** New rows store `source_table` and `source_id`. A unique index on that pair means running the carry-over twice cannot double-post.
3. **A carry-over report** lists every source row and the entry it produced. Rows that cannot post (for example a sale with no payment and no debt) go to the exceptions list instead of being dropped.
4. **Backup before each step.** The existing backup service takes a full snapshot before any carry-over, and the totals are compared after.
5. **Totals must agree.** The carry-over passes only when sales, receipts, expenses, stock and the director balance equal the figures in section 3.
6. **Soft deletes stay as they are.** Rows with `deleted_at` remain and are shown as archived. Reversals are used from then on.

New tables:

| Table | Holds |
|---|---|
| `journal_entries` | Date, memo, source type, source table and id, posted by, reversal link, period |
| `journal_lines` | Entry, account code, debit, credit, customer, supplier or staff link |
| `account_balances` | Running balance per account per month, updated on posting |
| `bank_statement_lines` | Imported AfriGig and I&M lines, matched entry, match status |
| `sales` and `sale_lines` | One sales table for shop, route and Paybill sales |
| `stock_ledger` view | Built on the existing `stock_moves`, with a balance per item and place |
| `periods` | Month, status open or closed, closed by and when |
| `activity_log` | Every action, who, when, before and after. Append-only. |

---

## 8. Speed and memory

| Today | v4.7 |
|---|---|
| React app built with Create React App. Main bundle about 200 KB compressed, plus 31 lazy chunks. | Same React code base moved to Vite, one chunk per area. The prototype is 17 KB compressed in total. |
| Accounts position recomputed from every table every 10 seconds | `account_balances` updated once per posted entry. Today reads about 20 numbers. |
| Pages fetch whole tables | Lists are paged (50 rows) and filtered on the server |
| Statement typed into PHP | Statement imported as data |
| Summary tables copied from source tables | Computed from balances and the stock ledger |

Database: indexes on `journal_lines (account_code, entry date)`, `journal_entries (source_table, source_id)` unique, and `stock_moves (item, place, moved_at)`. Railway MySQL stays as it is.

---

## 9. Screens

Plain words, one main number per screen, and one main action.

| Screen | Main number | Main action |
|---|---|---|
| Today | The three checks | Open the first thing that needs action |
| Sell | Total of this sale | Complete sale |
| Stock | Bales that should be in the store | Record production or count the store |
| Books | Profit or loss, and what is owed | Add expense |
| People | Net pay this month | Post payroll |
| Plan | What the company owes, and bales a month to cover running costs | Plan the next restock |
| Log | Every change | Read only |

Roles:

| Role | Sees |
|---|---|
| Director | Everything, plus Admin |
| Manager | Today, Sell, Stock, People (attendance), and Books if unlocked |
| Sales agent | Sell, their own customers and debts, their day |
| Driver | Their trip: load, leave, return. No money screens. Prints the dispatch and return sheets. |
| Investor | Today and the statements, read only |
| Accountant | Books and Log, read only, plus period close |

---

## 10. Build order

| Phase | Work | Done when |
|---|---|---|
| 0 | Agree the decisions in section 11. Freeze new features on old pages. | Director and accountant sign off |
| 1 | New tables, chart of accounts, posting service, balances. No screen changes. | Trial balance balances on a copy of live data |
| 2 | Carry over every existing record into journals and the stock ledger, with the carry-over report | Totals equal section 3 and every row is linked |
| 3 | Books screens: add expense, statements, ledgers, Paybill check, statement import | Accountant can draft month-end from the app |
| 4 | Sell: one point of sale replacing orders and trip sales, customer accounts | Money check holds for new sales |
| 5 | Stock: one ledger, production, counts, vehicle load and return, negative stock blocked | Bales check holds |
| 6 | Today, People, Plan, Log, and the shell with seven areas | Old pages reachable only from Admin, read-only |
| 7 | Retire old pages from the menu. Old data stays readable. | One month with all three checks green |

Team split: the shared rule assigns Cursor to inventory, production, pricing, finance ledger, users and reports, and Claude Code to dashboards, trips, sales and fleet. Phases 1 to 3 and 5 sit with Cursor. Phase 4 and the trip parts of phase 5 sit with Claude Code unless the director gives one team the whole build.

---

## 11. Decisions needed before the build

1. Is the KES 405,000 from Derrick and Diana **capital** or a **loan** to repay?
2. Is the KES 156,116 owed to the director to be **repaid** or **converted to capital**?
3. Record the KES 25,000 outside loan at 20% on the books, and its interest from 6 November 2026?
4. Which debts make up the KES 21,903 by which the debts list exceeds the books?
5. What explains the KES 5,590 between our Paybill balance and the statement, and who are the KES 91,711 of later collections from?
6. Physical count of the store against the 552 bales the system expects, and of caps and bottles.
7. Standard cost per bale for each product, so production and sales post cost automatically.
8. Financial year end, and whether an external accountant will review monthly.

---

## 11a. Decisions taken on 14 December 2026

| Question | Decision |
|---|---|
| KES 405,000 from Derrick and Diana | **Loan**, to be repaid as soon as possible. Posted to `2310 Loans from Derrick and Diana`, a current liability. Not capital. |
| Money owed to the director | **Loan.** It is the company spending the director paid beyond what was withdrawn from the Paybill. Stays in `2300 Director loan account`. |
| KES 25,000 outside loan at 20% | Already cleared. Nothing owed outside. Not posted. |
| Paybill difference | None on the statement itself. The 158 lines of the 14 Dec statement run unbroken from KES 15 to KES 10,000. Gaps come from the app's typed copy, which the import replaces. |
| Store count | To be counted. |
| Build order | Director dashboard first, in a demo environment with a copy of live data. Live keeps running untouched until v4.7 is tested and switched over. |

Confirmed the same day:

| Question | Answer |
|---|---|
| Four app-only withdrawals of KES 30,000 (UL2TE739AT, UL4TE77GVR, UL5TE78KLG, UL6TE79YXM) | Not real. Removed. Director loan is **KES 186,116**. |
| Diana's KES 40,000 | Abonyo Wenwa's KES 30,000 on 19 Oct is Diana's, plus KES 10,000 paid outside the Paybill. Loans total **KES 405,000**. |
| Salesperson salary of KES 10,000 | KES 2,000 paid on 13 Dec 2026. **KES 8,000 still owed.** |
| 1.5L bottles per bale | **12.** The recipe saying 24 is wrong and is corrected. |
| Lot 2 | 6,048 × 1.5L bottles at KES 13. Lot 3 counts to follow. |
| Demo | Separate Railway environment with a copy of live data, plus a Vercel preview address. |

Effect on the opening position: with both amounts as loans, there is no owners' capital. Equity equals the result to date, a loss of KES 93,674, until the store count and the materials on hand are valued.

## 11b. Paybill statement import

Direct Paybill payments never reach the app today, and STK push was last used on 9 November. The statement file is the one place every shilling is recorded, so it becomes the source of truth for money in and out.

1. **Upload** the AfriGig statement (CSV or Excel; PDF read as text later). Columns used: receipt number, completion time, paid in, withdrawn, balance, reason type, other party, account number typed by the payer.
2. **Check the file.** Each line's balance must follow from the line before. A receipt already imported is skipped, so the same file can be uploaded twice safely.
3. **Sort money in.** Customer payments become receipts. Loan money is recognised by payer (Derrick, Diana) after it is confirmed once.
4. **Match to sales.** STK receipts match on receipt number. Others match on the account text (for example `mara dancan`, `Matanda`, `mara cathy`), amount and day against recorded sales and debts. Anything left goes to "payments without a sale", where the director picks the customer and bales or marks it as a debt payment.
5. **Daily check.** Money in for the day against bales recorded sold that day × price.
6. **Withdrawals.** Each withdrawal lands in "what was this used for?". It is split across expense lines, the I&M float, supplier payments or the director. Whatever is not explained stays as money held by the director and reduces the director loan.
7. **Later automation.** When the AfriGig gateway forwards C2B confirmations (Round 6 design, `MARA-` account prefix), payments arrive on their own. The import stays as the daily reconciliation.

## 11c. Stock deliveries (lots)

Every delivery of bottles, caps, top seals, labels, stickers or baling paper is recorded as a lot, linked to the expense that paid for it. Each lot shows quantity received, cost including transport, bales it can make, revenue it should bring at bale prices, bales produced from it, bales sold, and what is left. Production draws from the oldest lot first.

| Lot | What is on the system | Gap |
|---|---|---|
| 1 · 10 Oct 2026, Intripet SO-000930 | 23,800 × 0.5L, 2,640 × 1L, 5,712 × 1.5L bottles, 32,152 caps. KES 242,136 plus KES 45,000 transport. Labels from NEOPACK (KES 74,820) received 1 Nov. | Complete |
| 2 · 26 Nov 2026 | 6,048 × 1.5L bottles at KES 13 (KES 78,624), transport KES 36,800, top caps KES 30,000, 1.5L baling paper KES 14,000. 504 bales, KES 186,480 expected. | Cap quantity |
| 3 · 10 Dec 2026 | Expense only: 0.5L, 1L and 1.5L bottles KES 80,580, transport KES 14,000, baling paper KES 26,000 | Quantities not recorded |

## 12. Prototype

`prototype/v4.7/` is plain HTML, CSS and JavaScript with no libraries. It runs from any static server and saves to the browser only.

| File | Purpose |
|---|---|
| `index.html` | Shell with the seven areas |
| `styles.css` | One small style sheet, desktop and phone |
| `books.js` | Double-entry engine, chart of accounts, statements, Kenyan payslip |
| `app.js` | Screens and actions |
| `seed.js` | Live totals and the 94 expense lines as at 14 December 2026 |

What works in it: point of sale with Paybill receipt checks and printed receipt, debt payments, production and store counts, add expense with automatic account suggestion, profit or loss, financial position, cash flow, trial balance, ledgers for every account, every entry with reversal, Paybill check, payroll that posts, plan figures, and the activity log.
