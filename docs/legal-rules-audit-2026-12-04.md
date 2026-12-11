# Legal rules audit: deadlines and renewals (India, US, all offices in the portal)

Date: 4 Dec 2026. Scope: every statutory rule the portal generates (`app/Support/DocketRules.php`, the DB rule engine, renewal schedules) checked against the primary text where I could fetch it. Read-only: nothing in the portal has been changed by this audit.

**Confidence key.** A = checked against the official text (IP India rule/section page, eCFR). B = official office guidance or EPO national-law tables. C = secondary summary only; must be confirmed against the office before it is built in. Where a point is C the report says so.

## 1. Result in one page

| Area | Verdict |
|---|---|
| India statutory rules (14 deadlines) | 11 correct, 3 wrong or mis-cited (below) |
| US statutory rules (15 deadlines + maintenance fees) | maintenance fees and 12 deadlines correct, 2 wrong, several are not deadlines |
| Foreign offices (27 offices) | the portal has **no** rules; any it showed were India's applied by mistake. Annuity calendars below (B/C) |
| Code logic | 9 issues, 3 of them can raise false overdue alarms or hide real ones |

### Needs action now (real, dated)
1. **Indian Form 27 for patents granted before FY 2023-24.** Per the IP India FAQ of 26 Aug 2024 the first three-year block is FY 2023-24 to 2025-26 for every patent granted in or before FY 2022-23: file 1 Apr to **30 Sep 2026**, extendable by Form 4 (Rule 131(2)) to **31 Dec 2026**, and by Rule 138 to 30 Jun 2027. The portal's formula ignores this transition. In the portal this affects 097Y (3 Indian granted cases dated before 1 Apr 2023) and 397M (1). It is 4 Dec 2026, so the Rule 131(2) window has 27 days left.
2. **Placeholder Indian grant dates** on 397M (11) and 940M (2) feed every Form 27, opposition and renewal deadline of those cases. These need the real grant date from the e-register. 269M has 23 Indian granted cases with no date.

## 2. India (Patents Act 1970, Patents Rules 2003 as amended to 15 Mar 2024)

| Portal deadline | Portal rule | Primary text | Verdict |
|---|---|---|---|
| Complete specification (provisional) | +12 months, S.9(1) | S.9(1): twelve months from filing; clock runs from the earliest provisional | Correct (A) |
| Request for examination | +31 months (48 if filed before 15 Mar 2024), Rule 24B | Rule 24B(1)(i): 31 months from earlier of priority/filing; (vi): applications filed before commencement keep the old period | Correct for `application_filed`. **Wrong for `published`**: always 31 months, no 48-month branch (A) |
| India national phase | +31 months, Rule 20(4)(i) | Rule 20(4)(i): 31 months from priority | Correct (A) |
| Response to FER | +6 months, extendable +3, Rule 24B(5)/(6), S.21 | 24B(5): 6 months from the first statement of objections; (6): 3 more months by Form 4 | Correct (A) |
| Hearing preparation | +14 days, Rule 129A | 129A: request adjournment at least 3 days before; max 2 adjournments of 30 days | 14 days is an internal reminder, not a statutory date; relabel (A) |
| Written submissions | +15 days, Rule 28(7) | 28(7): within fifteen days from the date of hearing | Correct (A) |
| Accumulated renewal fees | +3 months of grant, "Rule 80(3)" | Rule 80(3) is the advance-payment/10% discount clause; Rule 80(1)/(1A) fix year-3 fee at the end of year 2 with a 6-month Form 4 extension | **Mis-cited.** The 3-months-after-grant practice is not in the current Rule 80 text I fetched; confirm against the Manual of Patent Practice before keeping it (A on Rule 80, C on the practice) |
| First Form 27 | FY after grant + 3 FY, 30 Sep | IP India FAQ 26 Aug 2024: block starts the FY after grant for grants in/after FY 2023-24 (**correct for those**); for earlier grants the block starts FY 2023-24 | **Wrong for grants before FY 2023-24** (B) |
| Post-grant opposition window | +12 months from grant | S.25(2): one year from **publication of grant** (Journal), not the grant date | Wrong anchor; also not an obligation on us (A) |
| Review petition | +1 month, S.77(1)(f) | Rule 130(1): one month from communication, plus up to one more month by Form 4 | Correct; extended date missing (A) |
| Appeal to High Court | +3 months, S.117A | S.117A(4): three months from the decision | Correct (A) |
| Restoration of lapsed patent | +18 months, S.60 | S.60(1): eighteen months from cessation | Correct (A) |
| Reply to pre-grant opposition | +2 months, Rule 55(4) | Rule 55(4): statement and evidence within two months of the notice | Correct (A) |
| Publication expected | +18 months, S.11A | S.11A(1)/(3): published on expiry of the prescribed period | Correct date but **not a deadline**: an expectation shown as overdue (A) |
| Annual renewal years 3 to 20 | fee year N due filing + (N-1) years | Rule 80(1): payable at the expiration of the second year from the date of the patent, then each year; 80(1A): extension up to 6 months by Form 4 | Correct; the 6-month Form 4 window is not stored (A) |

## 3. United States (35 USC, 37 CFR, MPEP)

| Portal deadline | Portal rule | Primary text | Verdict |
|---|---|---|---|
| Maintenance fees | due 3y6m / 7y6m / 11y6m; window opens 6 months earlier; grace to 4/8/12 years | 37 CFR 1.362(d),(e): without surcharge 3 to 3y6m; with surcharge to the 4th anniversary (same for 8 and 12) | Correct (A) |
| Non-provisional after provisional | +12 months, 35 USC 119(e) | statute; restoration to 14 months exists (37 CFR 1.78) | Correct, restoration not modelled |
| National phase | +30 months, 35 USC 371 | 37 CFR 1.495(b): not later than 30 months from priority | Correct (A) |
| Issue fee | +3 months, not extendable | 37 CFR 1.311(a): within three months of mailing | Correct (A) |
| Reply to missing parts | +2 months, extended to **+7** | 37 CFR 1.53(f): a period set by the notice; the reply period is extendable only to 6 months from the notice (35 USC 133) | **Outer limit probably wrong (+6, not +7).** Confirm in MPEP 601.01(a) (A on rule, C on the number) |
| Appeal brief | +2 months, extended +7 | 37 CFR 41.37(a): two months from the notice of appeal | Correct (A) |
| Rehearing at PTAB | +2 months | 37 CFR 41.52(a)(1): two months | Correct (A) |
| Federal Circuit appeal | +63 days | 37 CFR 90.3(a)(1): 63 days | Correct (A) |
| Petition to revive | "file within 2 months" | 37 CFR 1.137(a): no fixed deadline; promptness required | Heuristic, not a statutory date (A) |
| Post-grant review window | +9 months of grant, 35 USC 321(c) | third-party window; applies only to AIA patents | Not an obligation; wrong for pre-AIA patents. Remove or mark informational |
| Non-final / final OA, restriction | 3 months, extendable to 6 | 35 USC 133 and 37 CFR 1.134, 1.136(a) | Correct (B) |
| Publication expected | +18 months, 35 USC 122(b) | statute | Informational, not a deadline |

## 4. Offices outside India and the US

The portal has patents in 27 other offices. India's deadlines must not apply to any of them. Annuity calendars below are what the office publishes; the due-date formulas must be built as data and each confirmed against the office before go-live.

| Office | Grants / cases in portal | Annual fee calendar | Grace | Confidence |
|---|---|---|---|---|
| EP (EPO, pending) | 9 granted / 16 | Renewal fee to the EPO from year 3, due last day of the month of the filing anniversary; year-3 fee payable up to 6 months early, others 3 months | 6 months with 50% surcharge | B (EPC R.51, Guidelines A-X 5.2.4) |
| EP validated nationally (DE, FR, ES, NL, CH, GB) | 14 granted | After grant each state sets its own due date; the EPO obligation ends with the year grant is mentioned (Art. 141 EPC) | national | B; per-state tables in EPO "National law relating to the EPC" VI.A |
| UP (Unitary Patent) | 1 | Paid to the EPO; due dates follow R.51(1) EPC | with surcharge | B |
| GB | 5 | First renewal on the 4th anniversary of filing, then yearly to 20 years; payable from 3 months before | 6 months, surcharge per month | B (gov.uk) |
| AU | 4 | First renewal on the 4th anniversary of filing, then yearly | 6 months, surcharge per month | B (IP Australia) |
| CA | 2 | Annual from the 2nd anniversary of filing | later of 6 months or 2 months from notice | C |
| ZA | 5 | Annual from the 3rd anniversary of filing (PCT: international filing date) | 6 months, on application | C (acts.co.za) |
| SG | 1 | Annual from the 4th anniversary of filing | not confirmed | B for due date, **C for grace** |
| HK | 1 | Standard patent: 3 years after grant, then on filing anniversaries | 6 months | C |
| KR | 1 | Years 1-3 paid in a lump sum at registration (within 3 months of the grant decision), then yearly in advance | 6 months | B/C (sources disagree on the trigger date) |
| JP | 0 granted | Years 1-3 lump sum within 30 days of the grant decision, then by the end of the preceding year | 6 months | B (JPO) |
| CN | 0 granted | Annual; the year of grant paid at registration, then yearly in advance | 6 months | C |
| EA (Eurasian) | 1 | Annual fees from year 3 | not confirmed | **C: not retrieved** |
| RU | 0 granted | Annual from year 3 | not confirmed | **C: not retrieved** |
| NZ | 0 granted | First on the 4th anniversary of filing; accumulated fees within 3 months of grant | 6 months, increasing fines | B (IPONZ) |
| SA | 0 granted | Annual from the year after filing, 1 Jan to 31 Mar | 3 months, then a further 3 months at double | C |
| KW | 0 granted | 1 Jan to 31 Mar each year | to 30 Jun with penalty | C |
| ID | 0 granted | Annual; accumulated payable within 6 months of grant | not confirmed | C |
| DZ, AE, VN, LA | 0 granted | not found | not found | **Not found: manual docketing only** |

Offices with granted patents in the portal today: US 53, IN 47, EP 9, ZA 5, GB 5, AU 4, ES 4, CA 2, DE 2, SG 1, HK 1, KR 1, FR 1, EA 1, NL 1, UP 1, CH 1. Everything else has no grants yet, so no renewal calendar is needed until a grant is recorded.

**Recommendation on scope.** Build per-office annuity rules only for the 17 offices that have grants today, and only where confidence is A or B. For any C or "not found" office (CA, ZA, HK, KR, EA, SA, KW, ID, DZ, AE, VN, LA and any not listed), treat renewals as manual docketing until someone confirms the rule against the office or a local agent. A wrong annuity date is worse than none.

## 5. Logic issues in the portal code

1. **Rules fire on the wrong office.** Before 4 Dec India's grant deadlines applied to any non-US case. Fixed for `granted` (commit 35a8de9). Every other India-only event (published, FER, hearing, refused, opposition) still generates Indian deadlines on EP/GB/KR cases.
2. **Form 27 ignores the 2024 transition** (section 2). Will mis-date every Indian patent granted before FY 2023-24.
3. **`published` RFE rule** has no 48-month branch, so pre-15 Mar 2024 applications get a wrong, too-early date.
4. **S.25(2) anchored to the grant date** instead of publication of grant.
5. **Informational dates shown as deadlines**: "Publication expected" and US/Indian third-party windows count as overdue and inflate risk dashboards (27 open overdue publication/RFE rows, 74 open overdue deadlines in total).
6. **DB rule engine overrides built-ins whole**: if any approved DB rule exists for an event, every built-in for that event is skipped. Today all 7 DB rules are Draft and none is approved, so built-ins run; approving one would silently drop the rest.
7. **Month arithmetic differs**: built-ins use overflowing `addMonths` (31 Aug + 6 months), the engine uses no-overflow. Same rule, different dates.
8. **`recordEvent`/`updateEvent` delete every deadline of the event** when a date is corrected, including Completed and manually edited ones.
9. **`updateDeadline` overwrites `statutory_due_date`** on every edit, losing the original statutory date.
Related reporting gaps: `supersession_status` is read in 10+ places but never written; Team Insights, Client Scorecard, Case Insights, Weekly Digest, Dashboard Insights, Reports and the daily deadline alert do not filter superseded rows; Compliance sync and the AI `MyDeadlines` tool keep Waived/Lapsed items visible.

## 6. Proposed fixes

- Rules: add per-office rule rows (approved `DeadlineRuleDefinition`) for the offices in section 4 that reach confidence B, with the citation in `legal_basis`. Keep India and US in `DocketRules`, corrected as in sections 2 and 3.
- India: fix Form 27 transition, RFE for `published`, S.25(2) anchor (publication of grant, entered as a separate event), Rule 80 citation, store the 6-month Form 4 renewal extension, relabel Rule 129A reminder as internal.
- US: confirm and fix the missing-parts outer limit; make the third-party window and 18-month publication informational (no overdue alarm).
- Engine: merge DB and built-in rules per title instead of replacing; use one month-arithmetic helper.
- Event edits: regenerate only open, unedited deadlines; keep statutory dates immutable.
- Renewals: a per-office renewal calendar dispatched by office; India's year 3-20 pattern for IN only.
- Reports: one shared "current and open" scope used by every dashboard, report and reminder.

## 7. Purge (after approval and rule changes are deployed)

Per your instruction: hard-delete not-applicable deadline rows and the audit entries my waive commands wrote about them. Today that is 185 Waived rows (135 from my commands plus 50 older) and 258 artisan-written audit entries, of which the grant-date corrections (`patents:apply-grant-records`) stay. Foreign renewal rows (about 700 Unpaid, none Paid or invoiced) are deleted and regenerated per office for the 17 granted offices only. A full `pg_dump` is taken and verified first, and kept for 30 days.

## 8. Open questions for you
1. Confirm the Indian grant dates for 397M and 940M (and 269M) from the e-register so Form 27 and opposition dates become real.
2. Offices rated C or "not found": agree they are manual docketing until a local agent confirms.
3. Approve the fix list in section 6, then I implement, deploy, and run the purge as a separate step with a dry run.

## Sources
- IP India: Patents Act 1970 ss. 9, 11A, 21, 25, 53, 60, 117A and Patents Rules 2003 rr. 20, 24B, 28, 55, 80, 84, 129A, 130 (ipindia.gov.in/acts); FAQ on Form 27, 26 Aug 2024 (ipindia.gov.in/frontend/pdf/patents/1001_1_final_faqs_form-27_26thaugust2024.pdf)
- eCFR title 37: 1.53, 1.137, 1.311, 1.362, 1.495, 41.37, 41.52, 90.3; 35 USC 41 (Cornell LII)
- EPO: Guidelines A-X 5.2.4, EPC R.51, National law relating to the EPC VI.A, Unitary Patent guidelines
- gov.uk renew-patent and MoPP s.25; IP Australia renewals; IPONZ renewals; IPOS managing patents; JPO fee FAQ; EPO FAQs for CN/KR/JP/SA after grant; CIPO and Gowling (CA); acts.co.za regs_renewals (ZA)
