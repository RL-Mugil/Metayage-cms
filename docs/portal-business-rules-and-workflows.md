# IPFlow / MYPL-CMS portal business rules and workflow register

**Review baseline:** 12 December 2026  
**Audience:** partners, operations, docketing, finance, HR, product, engineering and legal reviewers  
**Purpose:** describe what the portal currently does, what it is configured to do, and what is still draft or requires legal confirmation.

## 1. How to read this document

This is an implementation inventory, not legal advice. A date shown by the portal must still be checked against the office communication, the official register, the applicable law/rules and the responsible attorney or local agent.

The document uses these labels:

| Label | Meaning |
|---|---|
| **Live / enforced** | Generated or enforced by current application code, an active database template, or a controller/service used by the portal. |
| **Configured / active** | Stored as an active workflow or setting and used for applicable new cases. Existing cases retain their stages unless deliberately migrated. |
| **Draft / approval required** | Stored or described as a proposed workflow. It does not become the office's operative workflow until approved in Rules & Workflows. |
| **Informational** | Displayed to help the team, but should not be treated as a statutory obligation or overdue risk without verification. |
| **Manual / not implemented** | The portal intentionally does not calculate the rule; staff must docket and verify it manually. |
| **Review finding** | A known implementation or legal-data issue identified during this review. |

Primary implementation sources include:

- `backend/app/Support/DocketRules.php` — event catalogue, India/US deadline rules and renewal generation.
- `backend/app/Services/DeadlineRuleEngine.php` — approved database rule overrides.
- `backend/app/Services/StageListService.php`, `JurisdictionLifecycleService.php`, `StageDates.php` and `ProjectStatusSync.php` — lifecycle stage behaviour.
- `backend/config/renewal_calendars.php` — non-India/non-US renewal calendars.
- `backend/database/migrations/*stage*` and `backend/database/data/legacy_stage_lists.php` — lifecycle templates and service stage lists.
- `docs/legal-rules-audit-2026-12-04.md` — legal audit and known defects.
- `docs/stage-library-2026-12-05.md` — researched foreign-office workflow draft.
- `backend/routes/api.php` and `backend/resources/js/pages/` — portal surface and operations.

## 2. Product scope

IPFlow is the firm's matter, docket, client, finance, HR, document and collaboration system. The central object is a **project/matter**. A matter belongs to a client, has an office/jurisdiction and service code, has a lifecycle stage list, may have statutory deadlines and renewal schedules, and is connected to documents, tasks, invoices, payments, discussions, approvals and audit events.

The principal matter flow is:

```text
Client / invention intake
  -> service and office selected
  -> project/docket created
  -> jurisdiction + service workflow attached
  -> stages advanced by staff or recorded office events
  -> deadlines generated from docket events where a rule exists
  -> documents, tasks, approvals and billing run alongside the matter
  -> grant/registration or closure
  -> renewal/maintenance service and payment lifecycle
```

The portal also supports standalone services such as searches, drafting, hearings, oppositions, amendments, assignments, patent-office forms, invoices, payroll and HR. These services may be represented as projects with a service code even when no statutory rule is automatically generated.

## 3. Matter identity and core rules

### 3.1 Matter identifiers

- `project_code` is a human-readable project identifier.
- `docket_number` is the firm's operational identifier and encodes client/invention/office/service information where the docket parser can identify it.
- `service_code` identifies the work being performed, for example `NPV`, `PCT`, `FER`, `OAR`, `REN`, `RNF`, `GRT`, `APL`, `APR`, `DIV`, `CVP` and many others.
- `patent_office_code` identifies the office/jurisdiction, for example `IN`, `US`, `EP`, `WO`, `GB`, `AU`, `CA`, `CN`, `JP`, `KR`, `SG`, `HK`, `ZA`, `NL`, `FR`, `DE`, `CH`, `ES`, `EA` and others.
- The office and service together select a lifecycle template. An exact-office template takes precedence over the `*` / “other offices” fallback template.

### 3.2 Project creation

The creation flow is expected to:

1. Select or create a client.
2. Select office, service, project type, case type and title.
3. Capture filing, priority, application, grant and hard-deadline data where known.
4. Assign partner/manager/engineer/team members.
5. Create the project inside a transaction.
6. Attach the applicable lifecycle template and create ordered `ProjectStage` rows.
7. Create an audit entry.
8. Generate docket deadlines only after the relevant event is recorded; a blank or placeholder date must not be treated as a verified statutory anchor.

### 3.3 Stage state model

Stages are ordered. Typical states are `Pending`, `In Progress`, `Completed`, `On Hold`, `Open` and `Granted`; exact status values can be supplied through stage gate criteria.

When a matter is moved to a stage:

- stages before the target are completed;
- the target becomes in progress;
- future stages remain pending;
- project status can be synchronised from the active stage's `gate_criteria.project_status`;
- stage dates and stage events are recorded by `StageDates`;
- configured event types may automatically advance or complete a stage;
- a stage may require a document category (`Draft Document` or `Forms`);
- a stage may identify an owner, pending action or mark-image requirement.

Stage-list changes are transactional. A case-specific change affects one case; an “all cases” change affects open cases sharing the same office and service. The prior stage list is snapshotted and can be undone. Existing case progress is preserved where a stage is retained. New cases use the active template. A draft template does nothing until approved.

### 3.4 Hard deadlines and docket deadlines

- A project `hard_deadline` is a case-level operational deadline and is displayed in dashboard, portfolio, calendar, Google Tasks and risk views.
- A `DocketEvent` is an office or staff event, such as filing, FER receipt, grant or USPTO notice.
- A `DocketDeadline` is generated from an event and a rule. It carries a statutory due date, optional extended date, legal basis, review status and completion/waiver state.
- Event-derived deadlines are not the same thing as every stage target date. A stage can exist without a statutory rule.
- The deadline calendar, dashboard and alerts should distinguish open statutory deadlines, hard deadlines, renewal fees, informational dates and unreviewed dates.

## 4. Service catalogue

The service dropdown contains a large legacy-compatible catalogue. The principal services and their operational meaning are below. A service not listed here may still be selectable; its actual workflow is then determined by the active office template or fallback template.

| Code | Meaning / typical use |
|---|---|
| `PRV` | Provisional patent filing / provisional work. |
| `CPT` | Complete patent application based on a provisional. |
| `CPD` | Direct complete patent application filing. |
| `NPV` | Non-provisional patent application / foreign national filing. |
| `PCT` | PCT international application. |
| `NAP`, `NPE`, `NAF`, `NPA` | National-phase filing variants, including expedited or PCT-based entry. |
| `FER`, `SER`, `TER`, `ROA`, `NFO`, `FOA` | First/subsequent/further examination or office-action responses. |
| `HRG`, `ERH` | Hearing, examiner hearing and hearing response. |
| `OPP`, `PGO` | Opposition and post-grant opposition work. |
| `GRT` | Grant, allowance, issue or registration formalities. |
| `REN`, `RNF` | Renewal/maintenance service and renewal filing/payment work. |
| `APL`, `APR` | Appeal and appeal-response workflows. |
| `DIV`, `CVP` | Divisional and convention filing services. |
| `DSN`, `DSS`, `DEX`, `DAE`, `DNA` | Design filing, design search, extension, amendment and assignment. |
| `TMF`, `TMR`, `TMO`, `TMA`, `TMH`, `TMR` | Trademark filing, examination, opposition/response and related work; exact codes should be checked against the current dropdown. |
| `CPR` | Copyright application. |
| `PAS`, `2SR`, `LSR`, `FTO`, `IPA`, `IPS` | Prior-art, novelty, landscape, freedom-to-operate, IP audit and strategy work. |
| `IDF`, `IDD` | Invention disclosure intake and documentation. |
| `AMD`, `AMP`, `PAM`, `PCC`, `CTN`, `PCA`, `PAD` | Amendments, preliminary amendments, PCT claim amendments, continuation, continuation-in-part and patent of addition. |
| `3FM`, `F3F`, `F3G`, `F3O`, `F3P`, `F3R` | Form 3 / foreign filing, grant, office-action, publication and rejection information services. |
| `18F`, `18A`, `24F`, `27F`, `15F`, `98A`, `9EP`, `EPE` | Indian examination, expedited examination, review, Form 27, restoration, early publication and EP examination-related services. |
| `POA`, `POR`, `ASN`, `CCP`, `PDC`, `CER` | Power of attorney, proof of right, assignment, certified priority/copy and office document services. |

The full legacy list is in `backend/config/project_import_codes.php`. New service codes should have an explicit office/service lifecycle template before production use.

## 5. Production and draft lifecycle workflows

### 5.1 Common filing workflow

The default filing pattern is:

1. Instructions, priority/PCT details and fee authority received.
2. Entry or filing deadline verified.
3. Local agent and power of attorney arranged where required.
4. Translation prepared where required.
5. Application, claims, drawings and forms prepared.
6. Client approval obtained.
7. Filing completed and official fees paid.
8. Filing receipt and application number recorded.
9. Formalities checked and deficiencies answered.
10. Examination requested where required.
11. Search/examination report received and reported.
12. Response and amendments filed.
13. Acceptance/allowance and grant fee handled.
14. Grant/registration recorded.
15. Renewal/maintenance schedule created and transferred to the renewal service.

### 5.2 India patent workflows

The India workflows are the most developed and are backed by India-specific deadline rules.

**Provisional / complete specification:** provisional filing creates a complete-specification deadline; the statutory anchor is 12 months from the provisional filing date. The complete application/filing service then carries the examination-request and downstream prosecution work.

**Examination / FER:** record `fer_received`, `ser_received` or `ter_received`; the rule engine creates the response deadline and extended date. The stage flow is report received, objections analysed, response strategy, drafting, internal review, client approval, filing, awaiting office, and decision/acceptance.

**Hearing:** a hearing notice creates an internal preparation reminder. A hearing-held event creates the written-submissions deadline. The hearing reminder is not itself a statutory deadline.

**Grant:** the fuller India grant draft includes grant order, certificate, patent number recording, accumulated renewal fees, renewal schedule, Form 27 schedule, post-grant opposition monitoring, client advice and completion. The accumulated-fee timing and post-grant opposition anchor require the legal corrections listed in Section 10.

**Appeal:** the India appeal (`APL`) and appeal-response (`APR`) drafts cover order/response receipt, analysis, instructions, drafting, review, approval, filing, hearing, judgment and client advice. The appeal deadline is generated from a refusal event; the draft intentionally leaves some Indian appeal-period language for attorney confirmation.

### 5.3 United States workflows

The US case is routed to US rules when the jurisdiction is `US`; Indian deadlines must not be applied.

**Non-provisional/PCT:** a provisional event creates a 12-month non-provisional/PCT deadline. A PCT event creates a 30-month US national-phase deadline from the earliest priority date.

**Missing parts / restriction:** the portal records the notice, creates the usual shortened period and an outer six-month limit, and supports response/election workflow.

**Non-final and final office action:** the portal creates a shortened-period deadline and six-month outer period. Final-action workflow separately supports an early reply for advisory-action benefit, and a response/RCE/appeal path.

**Allowance and issue:** a notice of allowance creates a non-extendable issue-fee deadline. The grant workflow records issue-fee approval/payment, issue notification, patent number and maintenance-fee windows.

**Appeal/PTAB:** notice of appeal creates an appeal-brief deadline; PTAB decision creates rehearing and Federal Circuit/civil-action dates. The full appeal and reply-brief stages are present as draft US templates.

### 5.4 European Patent Office workflows

The EP grant draft covers Rule 71(3) communication, text review, client approval, fees and claim translations, grant/printing fees, mention of grant, opposition monitoring, validation/unitary-effect decision and renewal handoff.

The EP appeal draft covers decision, notice of appeal, fee, grounds, drafting/review/approval, filing, board communications, oral proceedings and decision. EP uses EP-specific stage templates where approved; EP national validations are separate matters.

### 5.5 PCT / WIPO workflow

The PCT workflow is:

1. Instructions and 12-month priority deadline verified.
2. International application prepared.
3. Receiving Office chosen.
4. Client approval.
5. Filed; international filing date and number recorded.
6. Transmittal, search and international fees paid.
7. Receiving Office formalities check.
8. International Search Report and Written Opinion received.
9. Client advised.
10. Article 19 amendments and Chapter II demand considered.
11. International publication at 18 months monitored.
12. National-phase destinations and 30/31-month deadlines docketed.
13. PCT matter closed and national-phase services opened.

The portal does not automatically calculate every PCT destination deadline; the downstream office's rule must be used.

### 5.6 Foreign-office filing and response workflows

The researched foreign-office stage library covers AU, CA, ZA, SG, GB, HK, ES, CN, DE, KR, JP, NL, CH, FR and WO. The common structure is the filing skeleton in Section 5.1, with office-specific agent, language, examination and grant steps.

Important examples:

- **AU:** national phase, examination, response, acceptance advertisement, grant; separate divisional and convention workflows.
- **CA:** Canadian agent, English/French translation, examination request, examiner report, response, allowance/final fee and grant.
- **ZA:** formal examination/grant workflow; substantive examination assumptions must be verified.
- **CN:** Chinese agent/translation, formal examination, publication, substantive examination request, office action, response, grant/registration and fee.
- **JP:** Japanese agent/translation, examination request (three-year period in the draft), refusal reasons, response, grant and first-year fees.
- **KR:** Korean attorney, examination, office action, response, allowance and registration fee.
- **HK:** recordal of designated CN/EP/UK application, six-month request windows, registration/grant and annual fee schedule.
- **NL/CH/FR:** EP validation, three-month validation check, translation/representative where required, filing, recordal and national renewals.
- **GB/ES/DE/SG:** national filing, formalities/examination/response/acceptance paths as described in the draft library.

These workflows are **draft unless the corresponding office/service template has been approved**. Stage names may contain a period only where the source was considered sufficiently confirmed. A stage name is not, by itself, a statutory date generator.

### 5.7 Renewal workflow

Renewals are represented by `RenewalSchedule` rows and, for renewal matters, by a year-based stage list:

```text
Not renewed
Renewed till 3rd year
Renewed till 4th year
...
Renewed till 20th year
```

The client/firm renewal flow is:

1. Renewal schedule row exists with due date, opening window and grace end where known.
2. Renewal service creates or presents the action item.
3. Client decides `renew` or `lapse` where client approval is enabled.
4. Quote may be sent.
5. Client may approve.
6. Invoice may be raised.
7. Client payment may be received while the official fee is still unpaid.
8. Official renewal/maintenance fee is filed/paid.
9. Schedule becomes `Paid`, and the renewal project stage advances to the applicable year.
10. If waived, it becomes `Waived`; if the client elects not to renew, it becomes `Lapsed`/lapse path.

Shared payment states are: **Not raised**, **Quote sent**, **Client approved**, **Invoice raised**, **Client paid · fee not yet filed**, **Paid to office**, **Waived**, **Client: let lapse**, and **Lapsed**. `Quote sent` and `Invoice raised` are awaiting-client states.

## 6. Deadline rules currently generated

### 6.1 India patent rules

| Trigger | Generated deadline | Extension / note | Status |
|---|---|---|---|
| `provisional_filed` | Complete specification: +12 months | No extension modeled in the built-in rule | Live |
| `application_filed` | Request for examination: +31 months, or +48 months for applications filed before 15 March 2024 | Anchor is earliest priority where available, otherwise event date | Live, subject to historical-date review |
| `pct_filed` | India national phase: +31 months from earliest priority | Rule 20(4)(i) basis | Live |
| `published` | RFE if not filed: calculated from priority/filing, not publication | Must not use publication date as anchor | Live, previously defective and corrected in current source |
| `fer_received` | FER/OA response: +6 months | Up to +3 months by Form 4; outer date +9 months | Live |
| `hearing_notice` | Hearing preparation reminder: +14 days | Internal reminder only; not a statutory deadline | Informational/internal |
| `hearing_held` | Written submissions: +15 days | Rule 28(7) basis | Live |
| `granted` | Accumulated renewal fees: +3 months from grant record | Current timing/citation requires confirmation; extension modeled to +9 months | Review finding |
| `granted` | First Form 27: computed financial-year date | Three-financial-year block; current formula needs pre-FY-2023/24 transition handling | Review finding |
| `refused` | Review petition: +1 month | Further month by Form 4 | Live |
| `refused` | High Court appeal: +3 months | S.117A basis | Live |
| `renewal_missed` | Restoration window: +18 months | Form 15 / S.60 basis | Live |
| `opposition_notice` | Pre-grant opposition reply: +2 months | Rule 55(4) basis | Live |

The portal also has a publication-expected date at 18 months. It is an expectation/monitoring date, not a firm obligation and must not inflate overdue risk.

### 6.2 United States rules

| Trigger | Generated deadline | Extension / note | Status |
|---|---|---|---|
| `provisional_filed` | Non-provisional/PCT: +12 months | Not extendable under the basic rule | Live |
| `pct_filed` | US national phase: +30 months from earliest priority | 35 USC 371 / 37 CFR 1.495 | Live |
| `us_missing_parts` | Reply: usually +2 months | Outer six-month limit in current source | Live; notice must control |
| `us_restriction_requirement` | Election/response: usually +2 months | Outer six-month limit | Live |
| `us_nonfinal_office_action` | Response: +3 months | Extendable to +6 months with fees | Live |
| `us_final_office_action` | Advisory-action reply: +2 months | Separate response/RCE/appeal deadline +3 months, outer +6 months | Live |
| `us_appeal_notice_filed` | Appeal brief: +2 months | Current source sets outer +7 months; confirm before relying on it | Review finding |
| `us_ptab_decision` | Rehearing: +2 months | Separate Federal Circuit/civil action: +63 days | Live |
| `us_notice_of_allowance` | Issue fee: +3 months | Not extendable | Live |
| `us_maintenance_window_open` | Maintenance fee due six months after window opens | Six-month grace with surcharge; schedule is 3.5, 7.5 and 11.5 years from grant | Live |
| `us_abandoned` | Petition to revive reminder | Prompt filing is the legal standard; current code uses a two-month heuristic | Informational/heuristic |

Publication at 18 months and the post-grant review window are informational/third-party dates and should not be treated as firm client obligations unless the matter-specific workflow says otherwise.

### 6.3 Other offices

India rules must not be applied to non-India offices. The current design generates office-neutral event stages for foreign offices and uses approved calendar data only where a renewal calendar exists. Where no approved calendar exists, renewal docketing is manual.

## 7. Renewal calendars by office

The following is the review register from the current calendar configuration and legal audit. It is not a substitute for checking the office record.

| Office | Current calendar / rule | Grace or late window | Portal treatment |
|---|---|---|---|
| IN | Years 3–20; based on filing anniversary; accumulated fees handled at grant | Up to six months via Form 4 model | Live India generator |
| US | Maintenance years 4, 8, 12 representing 3.5, 7.5, 11.5 years from grant | Six-month grace with surcharge | Live US generator |
| EP | EPO renewal from year 3; due in filing-anniversary month; first fee can open early | Six months with surcharge | Calendar supported; national validation takes over after grant |
| UP | EPO/Unitary Patent calendar follows EPC renewal pattern | Surcharge window | Calendar/draft treatment; verify effectivity |
| GB | First renewal at fourth filing anniversary, then yearly to 20 years | Six months with monthly surcharge | Calendar available/needs office confirmation |
| AU | First renewal at fourth filing anniversary, then yearly | Six months with monthly surcharge | Calendar available/needs office confirmation |
| CA | Annual from second filing anniversary | Later of six months or two months from notice | Manual or low-confidence until confirmed |
| ZA | Annual from third anniversary / PCT international filing date | Six months on application | Manual/low-confidence |
| SG | Annual from fourth anniversary | Grace not confirmed | Manual/low-confidence |
| HK | Standard patent: three years after grant, then filing anniversaries | Six months reported in audit | Manual/low-confidence |
| KR | Years 1–3 lump sum at registration, then annual | Six months reported; trigger needs confirmation | Manual/low-confidence |
| JP | Years 1–3 lump sum within 30 days of grant decision, then yearly in advance | Six months | Calendar information; confirm case basis |
| CN | Annual; grant year at registration, then yearly in advance | Six months reported | Manual/low-confidence |
| EA | Annual from year 3 | Not confirmed | Manual |
| RU | Annual from year 3 | Not confirmed | Manual |
| NZ | First at fourth filing anniversary; accumulated fees within three months of grant | Six months with increasing fines | Calendar information; confirm |
| SA | Annual after filing; 1 Jan–31 Mar | Additional penalty windows | Manual |
| KW | 1 Jan–31 Mar | To 30 Jun with penalty | Manual |
| ID | Annual; accumulated within six months of grant | Not confirmed | Manual |
| DZ, AE, VN, LA and unlisted offices | No confirmed calendar in the portal review | Not found | Manual docketing only |

The safe operating rule is: an office without an approved, confirmed calendar must not receive an auto-generated renewal date merely because it has a granted patent.

## 8. Client, team and portal workflows

### 8.1 Client lifecycle

Client creation validates core identity and contact data, generates a client code, computes GST classification from nationality/GSTIN/client type, records account manager and status, and audits the action. Client deletion is protected where dependent financial data exists; the operational alternative is inactive/on-hold status.

Client portal access is enabled per client and may include client users, client administrators, billing-only users and scoped API keys. Clients see only their own matters, documents, tasks, invoices, payments, approved renewal actions and permitted discussions.

### 8.2 Documents and evidence

Documents belong to matters/clients and may have versions. Draft stages can require a draft document; form stages can require a forms document. The document verifier and audit trail are used for upload/verification operations. Client-facing tips and reminders are approval-gated; a generated tip is not sent to the client until approved.

### 8.3 Tasks, time and tracker

Tasks may be attached to projects and assigned/reviewed, with priority, due date, estimated/actual hours, billable flag and status. Time entries feed workload and financial analytics. Kanban is a view over tasks and current lifecycle stages.

The project tracker groups rows into circles. Circle membership controls visibility/editing for circle-scoped roles. Tracker rows carry docket, client, record type, PCM/SCM/PR, due date, payment status and completion percentage.

### 8.4 Financial workflow

The financial suite supports quotations, invoices, line items, taxes, payments, receipts, ledgers, statements, collections, USD billing and Zoho synchronization.

The core invoice flow is:

```text
Draft -> Sent -> Viewed -> Partially Paid -> Paid
                         \-> Overdue
Draft/Sent -> Cancelled
```

Invoices debit the client ledger; payments credit it. Financial mutations must be transactional and use row locking for sequential codes and balance-sensitive operations. Receipt and invoice codes are sequential. Cancellation must reverse or neutralize the ledger impact according to the controller/service implementation.

Renewal fees have the separate state machine in Section 5.7 so a client payment is not confused with payment of the official fee.

### 8.5 HRMS workflow

The HRMS covers employees, departments/designations, attendance, leave, payroll, performance, recruitment and offboarding.

- Employee creation generates an employee code and may create a linked user.
- Attendance permits daily clock-in/clock-out, optional GPS, duration calculation and admin correction.
- Leave moves from pending to approved/rejected; approval deducts earned/casual/sick balance and computes loss-of-pay days when entitlement is exceeded.
- Payroll runs monthly. Payable gross is gross less LOP deduction; the configured Indian structure calculates basic, HRA, special allowance, PF, ESI, professional tax and manual TDS to net pay.
- Recruitment stages are Applied, Screening, Interview, Assessment, Offer and Hired.
- Offboarding is checklist-based.

### 8.6 Compliance, reminders and approvals

Compliance items have status such as Critical, At Risk, On Track, Compliant and Resolved, with due dates, jurisdiction and verification/reminder actions. Reminders can be attached to deadlines, follow-ups and renewals. Approvals support requester/approver/status and are used for leave, expenses, documents, renewals and selected client actions.

### 8.7 Discussions, notifications and audit

Discussions are threaded and can attach to matters/clients. Notifications are in-app and may be generated by stage transitions, deadlines, approvals, reminders and integrations. Audit logs record user, action, subject, metadata, IP and user agent for business mutations and workflow changes.

## 9. Roles and access rules

The effective role catalogue is broader than the original high-level matrix. Current role definitions include `super_admin`, `partner`, `director`, `manager`, `associate`, `paralegal`, `finance`, `galvanizer`, `hr`, `client`, `client_admin`, `client_finance` and `inventor`.

| Role | Effective scope |
|---|---|
| `super_admin` | All modules and administration. |
| `partner` / `director` | Firm-wide client, matter, document, approval, finance, HRMS, reports and AI access. |
| `manager` | Team/client/matter/task/document access, approvals, finance view, department HRMS and reports view. |
| `associate` / `paralegal` | Assigned/self matters, tasks, documents, Kanban and AI; no finance. |
| `finance` | Financial operations, client view, financial reports and self HRMS. |
| `galvanizer` | Circle-scoped operations, finance and reports; limited HRMS and approval visibility. |
| `hr` | HRMS; no client, matter or finance access. |
| `client` | Own client, matters, tasks, documents, financials and approvals as permitted. |
| `client_admin` | Own client scope plus portal-user administration and approval capability. |
| `client_finance` | Billing/documents only for its client; no case or approvals. |
| `inventor` | Read-only matters where the user is recorded as inventor; no client, document, task or finance access. |

Policies and scoped query services must enforce these boundaries. A UI-hidden action is not sufficient authorization.

## 10. Known review findings and required decisions

The legal audit identifies the following material items:

1. **India Form 27 transition:** grants before FY 2023–24 need the transitional first three-year block and 30 September 2026 date, with the relevant extension path. Current formula needs correction.
2. **Placeholder grant dates:** Indian grant, Form 27, opposition and renewal calculations depend on real grant dates. Placeholder dates must be replaced from the official e-register.
3. **India RFE historical branch:** published-event handling must use filing/priority and the pre-15 March 2024 branch correctly; publication date is not the anchor.
4. **Post-grant opposition anchor:** use publication of grant, not merely the grant date.
5. **Accumulated renewal-fee citation/timing:** confirm the three-month practice and Rule 80 citation against current official guidance/manual before presenting it as statutory.
6. **Informational dates:** publication expectations and third-party review windows must not be counted as overdue firm obligations.
7. **Foreign-office rules:** India deadlines must never be inherited by EP, GB, KR or other foreign cases. Build only approved, office-specific rules; keep low-confidence offices manual.
8. **Database rule override merge:** an approved database rule currently risks replacing all built-in rules for an event instead of merging by title/event.
9. **Month arithmetic:** built-in and database rules use different month-overflow behaviour. A single date helper is required.
10. **Event correction:** correcting an event currently risks deleting completed/manually edited deadlines. Regeneration should affect only open, unedited rows.
11. **Statutory date immutability:** editing a deadline must preserve the original statutory date and store a separate operational override.
12. **Supersession/waiver scope:** reporting and AI tools need one shared “current and open” scope so waived, lapsed and superseded items do not remain in risk counts.
13. **Draft workflow approval:** researched stage libraries are not production law. Each office/service template needs documented review, approver, effective date and release note.

## 11. Review checklist

For each country/service combination, the reviewer should confirm:

- office code and service code are correct;
- applicable lifecycle template is exact-office, not fallback;
- every statutory trigger has a source event and correct anchor date;
- statutory, extended, grace and internal target dates are distinct;
- grant, publication, priority, filing and application dates are real and verified;
- translations, local agent, POA, forms, fees and client approvals are stage-gated;
- the response path and abandonment/lapse consequence are documented;
- renewal year range, due date, opening window and grace end are office-specific;
- renewal payment state is separate from official-fee-paid state;
- all client-facing reminders are approved and traceable;
- role, policy and client scope tests cover happy path and unauthorized path;
- audit log exists for every create/update/delete/advance/approve/waive/pay operation;
- dashboard, reports, AI and integrations use the same current/open deadline scope;
- a local agent or responsible attorney signs off on any rule marked low confidence.

## 12. Source-to-code index

| Concern | Primary implementation |
|---|---|
| Deadline rules and event types | `backend/app/Support/DocketRules.php` |
| DB deadline overrides | `backend/app/Services/DeadlineRuleEngine.php` |
| Risk classification | `backend/app/Services/DeadlineRisk.php` |
| Stage list editing and undo | `backend/app/Services/StageListService.php` |
| Stage event/date handling | `backend/app/Services/StageDates.php` |
| Stage-to-project status | `backend/app/Services/ProjectStatusSync.php` |
| Document gates | `backend/app/Support/StageRules.php` |
| Renewal payment states | `backend/app/Support/RenewalPaymentState.php` |
| Renewal calendar configuration | `backend/config/renewal_calendars.php` |
| Service catalogue | `backend/config/project_import_codes.php` |
| Role matrix | `backend/app/Support/RolePermissions.php` plus policies |
| Legal audit | `docs/legal-rules-audit-2026-12-04.md` |
| Foreign-office stage draft | `docs/stage-library-2026-12-05.md` |
| Portal pages | `backend/resources/js/pages/` |
| API surface | `backend/routes/api.php` |

## 13. Bottom line

The portal has a strong matter/stage/deadline/renewal foundation, with particularly developed India and US patent rules, a renewal payment workflow, role-scoped access and a configurable office/service workflow system. It is not yet a complete authoritative country-law engine for every office in the portal. Foreign-office stage libraries and low-confidence renewal calendars must remain clearly marked as draft/manual until approved by the responsible attorney or local agent, and the known deadline-risk defects above should be resolved before the portal is treated as the sole source of statutory dates.

## 14. Rules & Workflow page — exact seven portal sections

The screenshot supplied for review is the portal's `Rules & Workflow` landing page. The seven cards below are the portal's actual configuration surfaces. This section documents what each card means, what data it controls, how it affects a case and whether the change is immediate or approval-gated.

### 14.1 Deadlines by country

**Portal purpose:** create deadlines when an event is recorded on a case. The user can filter by office and service, view built-in rules, simulate a date, create a rule, copy a version, approve or retire a rule, and switch off a built-in rule.

**Rule fields:**

| Field | Meaning |
|---|---|
| Office / jurisdiction | Two- or three-letter office code, for example `IN`, `US`, `EP`, `WO`. |
| Service | Optional service code. Blank means all services at that office. |
| Event type | The event that starts the calculation. |
| Title | Human-readable deadline name; a matching title can replace a built-in deadline. |
| Legal basis | Rule/statute/manual citation shown to the team. |
| Anchor field | Event date, filing date, priority date, publication date or grant date. |
| Offset | Number of days, months or years after the anchor. |
| Date adjustment | None, next business day or previous business day. |
| Outer limit | Optional extended/grace limit calculated from the same or another unit. |
| Risk level | Critical/high/other configured risk classification used in dashboards. |
| Effective dates | Start/end dates for versioned rules. |
| Suppress built-in | Switches off a built-in rule without creating a replacement. |
| Notes | Plain-language explanation and operating note. |

**Execution sequence:**

1. Staff records an event on the case.
2. The portal resolves the case jurisdiction and service.
3. It loads approved rules for that office/event and rules with no service or matching service.
4. It ignores rules outside their effective date range.
5. It chooses the configured anchor date; a missing priority date falls back to the event date only for the legacy priority-date behavior.
6. It computes the statutory date using no-overflow month arithmetic.
7. It optionally moves the operational due date across weekends and listed office holidays.
8. It retains the statutory date separately from the adjusted date.
9. It stores the rule code/version and calculation trace on the deadline.
10. It marks the new deadline `Open` and `Unreviewed` until staff verifies it.

**Approval:** creating or editing a deadline rule saves a `Draft`. A different super admin, partner or authorized approver must approve it. An approved rule is live; a retired rule is no longer used for new calculations. Every change is audited.

**Built-in India and US rules:** the full trigger/date register is in Section 6. Rules for other offices are not assumed from India. They must be added as approved office-specific rules or docketed manually.

**Important distinction:** statutory due date, adjusted business-day date, extended date and internal reminder date are separate concepts. A rule that displays an expected publication date or third-party window must not be treated as a firm client obligation unless explicitly configured as such.

### 14.2 Case workflow stages

**Portal purpose:** define the ordered stages shown on a case for one office and one service. The workflow controls the pipeline, stage names, target duration, project status and event-driven stage completion.

**Stage fields:**

- stage name and order;
- target duration in days;
- optional project status applied while the stage is active;
- event types that complete/advance the stage;
- optional document requirement (`Draft Document`, `Forms` or none);
- optional owner, pending action and mark-image requirement;
- template office and service;
- template version, notes, active/superseded/draft status.

**Template resolution:** exact office + exact service wins. If there is no exact template, exact service at office `*` (“Other offices”) is used. A template for `*` service is the broadest fallback. A case retains its assigned template until deliberately migrated.

**Approval and migration:**

1. A new or edited workflow is saved as a draft.
2. A different admin or partner approves it.
3. The replaced active template becomes superseded.
4. New cases use the approved template.
5. The approver may optionally move existing open cases to the new template.
6. Finished cases are left alone.
7. Existing stage progress is mapped and the old stage list is snapshotted.
8. The migration can be undone using its migration version.

**Stage behavior on a case:** moving to a stage completes earlier stages, starts the selected stage, leaves later stages pending, synchronizes project status and writes stage/date/audit history. Recording an event named in a stage's `advances_on_event_types` can complete or advance that stage automatically.

### 14.3 Renewal years and fees

**Portal purpose:** define the renewal/annuity calendar by office. India and US have built-in schedules; the editor is primarily for offices other than India and the US.

**Calendar fields:**

| Field | Meaning |
|---|---|
| First / last year | Inclusive renewal-year range. |
| Early payment months | How early the fee window opens. |
| Grace months | Late-payment period; blank means not confirmed. |
| Due rule | Anniversary date or last day of anniversary month. |
| Anchor | Filing date, grant date or application renewal base date. |
| Starts | While pending or only once granted. |
| Due offset | N minus offset years; India uses one because year-3 fee is due at the end of year 2. |
| Stop at grant | Whether the pre-grant calendar stops when grant occurs. |
| Source / source URL | Office fee rule or schedule citation. |

**Calendar behavior:** an unapproved calendar generates nothing. Approval is by a different admin/partner. The portal offers a simulator and a preview before applying a calendar to existing cases. Applying a calendar moves unpaid, non-manually-edited rows only; paid, invoiced or hand-dated rows are protected. Past dates are not silently rewritten.

The office calendar register is in Section 7. The renewal payment state machine is in Section 5.7. The US schedule is 3.5, 7.5 and 11.5 years from grant; the portal displays these as renewal years 4, 8 and 12. India is years 3 through 20.

### 14.4 Office holidays

**Portal purpose:** list dates when a particular office is closed. Weekends are always non-working. A deadline rule only uses holidays when its date adjustment is `next business day` or `previous business day`.

**Holiday fields:** office, holiday date, holiday name and creator. Add/delete is immediate and audited. The deadline engine searches the office holiday list around the statutory date and skips weekends and listed holidays, up to the adjustment loop limit. The statutory date remains unchanged; only the operational due date moves.

Office holidays also affect capacity forecasts and working-day calculations. Public holidays used by Indian payroll are a separate `public_holidays` source and should not be confused with docket office holidays.

### 14.5 Case statuses

**Built-in selectable statuses:** `Open`, `In Progress`, `On Hold`, `Completed`, `Closed`, `Granted`, `Refused`, `Abandoned`.

**Built-in finished statuses:** `Closed`, `Completed`, `Granted`, `Refused`, `Abandoned`, `Archived`.

**Outcome statuses:** `Granted`, `Refused`, `Abandoned`. These are legal outcomes and do not resume a pipeline unless the status is changed first.

The firm may add custom statuses, choose a badge color (`blue`, `amber`, `orange`, `green`, `red`, `slate`, `purple`) and mark the custom status as “ends the case.” A finished custom status removes the case from active pipeline behavior, prevents ordinary stage-list migrations and stops automatic reopening. Statuses are available through the vocabulary endpoint and are used by every screen and validator.

### 14.6 Next steps after a service

**Portal purpose:** define which service may follow another service at a particular office. The rules control the `New branch` / successor-service options on a case.

**Transition fields:** office, current service, next service, optional required event, optional required application status, description and active flag.

**Behavior:**

- if an office has no transition rows, the portal imposes no successor restriction;
- if rows exist, only active permitted successors are offered;
- a transition may require an event such as FER received, hearing notice, grant or US office action;
- a transition may require an application status such as `Granted`;
- current and next service must differ;
- saving/deleting/toggling is immediate and audited;
- transition rules are office-specific and do not automatically copy to another office.

**Seeded India transitions:**

| From | To | Condition |
|---|---|---|
| `PRV` | `CPT` | None; convert provisional to complete patent filing. |
| `PRV` | `CPD` | None; convert provisional work to complete design filing. |
| `CPT` / `CPD` | `FER` | `fer_received`. |
| `FER` | `SER` | `ser_received`. |
| `FER` | `TER` | `ter_received`. |
| `FER` / `SER` / `TER` | `HRG` | `hearing_notice`. |
| `FER` / `SER` / `TER` / `HRG` | `RNF` | Application status `Granted`; HRG description refers to Controller grant. |
| `RNF` | `RNF` | Application status `Granted`; creates the next renewal engagement. |

**Seeded US transitions:** US filing codes move to `NFO`, `RRT` or `FMP` after the relevant USPTO event; `NFO`/`FOA`/`OAR`/`QOA` can move to `NOA`; `FOA` can move to `RCE`, `APL` or `EXI`; `RCE` returns to `NFO`; `APL` can move to `NOA`; and `NOA` can move to `MFE` after grant/issue. The complete seeded list is in `2026_11_27_000002_us_lifecycle_templates_for_firm_codes.php`.

### 14.7 Event types

**Built-in events:** the portal contains filing, publication, examination, hearing, grant, refusal, opposition, renewal-missed, US USPTO notice, appeal, issue and maintenance events. The complete key/label catalogue is defined by `DocketRules::EVENT_TYPES`.

The event catalogue includes, among others:

- `provisional_filed`, `application_filed`, `pct_filed`, `published`;
- `rfe_filed`, `fer_received`, `ser_received`, `ter_received`;
- `hearing_notice`, `hearing_held`, `granted`, `refused`, `renewal_missed`;
- `opposition_notice`, `opposition_filed`, `opposition_decision`;
- office-neutral `national_phase_entered`, `search_report_received`, `response_filed`, `acceptance_received`, `grant_fee_paid`, `deemed_withdrawn`, `appeal_filed`;
- USPTO events for filing receipt, missing parts, restriction, non-final/final office action, advisory action, notice of allowance, issue fee, patent issued, abandonment, RCE, PTAB decision, maintenance window and notice of appeal;
- `renewal_fee_paid`, which is handled by the renewal-payment action rather than the generic deadline rule trigger list.

The firm may add up to 100 custom events. Each custom event has a label, generated or supplied key and optional office list. An empty office list means all offices. A custom event can be recorded on a case, trigger an approved deadline rule and complete a workflow stage. It cannot reuse a built-in key, duplicate another custom key or be removed after it has been used in a case or rule.

Custom event changes are immediate, audited and available in event recording, deadline-rule editing and stage settings. Built-in events are filtered for US versus non-US case screens, but the backend accepts valid event types for recorded history.

## 15. Complete office × service workflow inventory

This inventory separates templates that are active in the dated implementation from fallback stage lists and future-dated draft libraries. The same office may therefore show more than one service definition depending on whether a template has been approved in the deployed database.

### 15.1 Active exact-office India templates

| Office | Service | Stage list |
|---|---|---|
| IN | `PRV` | Instruction and invention disclosure → Provisional specification drafting → Internal legal review → Client filing approval → IPO forms and filing → Application number recorded → Service engagement closed. |
| IN | `CPT` | Instruction and claim scope confirmation → Complete specification drafting → Internal legal review → Client filing approval → IPO forms and filing → Application number recorded → Service engagement closed. |
| IN | `CPD` | Instruction and design representation review → Design application preparation → Internal legal review → Client filing approval → IPO forms and filing → Application number recorded → Service engagement closed. |
| IN | `FER` | FER received and docketed → Objections analysed → Response and amendments drafted → Internal legal review → Client approval → FER response filed → Awaiting Controller review. |
| IN | `SER` | SER received and docketed → Objections analysed → Response and amendments drafted → Internal legal review → Client approval → SER response filed → Awaiting Controller review. |
| IN | `TER` | TER received and docketed → Objections analysed → Response and amendments drafted → Internal legal review → Client approval → TER response filed → Awaiting Controller review. |
| IN | `HRG` | Hearing notice docketed → Hearing strategy and evidence prepared → Written submissions drafted → Internal legal review → Client and counsel preparation → Hearing attended → Awaiting Controller decision. |
| IN | `RNF` | Renewal instruction confirmed → Due date and fee verified → Client authority and funds confirmed → Renewal fee paid → IPO acknowledgement recorded → Next renewal monitored → Service engagement closed. |

Additional India grant, appeal and appeal-response workflows are present as draft templates in the dated `LIB-4` migration; they are not treated as active until approved.

### 15.2 Active exact-office US templates

| Office | Services with exact templates |
|---|---|
| US | `PRD`, `CPT`, `PIA`, `NPE`, `CON`, `FMP`, `IDS`, `TRC`, `RRT`, `OAR`, `NFO`, `FOA`, `QOA`, `EXI`, `APL`, `NOA`, `MFE`, `REN`, `PGV`. |

The common US stage patterns are:

- **Filing (`PRD`, `CPT`, `PIA`, `NPE`, `CON`):** instructions → invention/specification/claims/IDS/benefit documents → attorney review → client approval → USPTO filing → filing receipt recorded.
- **Missing parts (`FMP`):** notice docketed → missing items/fees identified → declaration/drawings/fees prepared → attorney review → client approval → reply filed → receipt updated.
- **Office action (`OAR`, `NFO`):** office action docketed → rejections analysed → amendments/arguments drafted → attorney review → client approval → response filed → awaiting USPTO action.
- **Final action (`FOA`):** final action docketed → after-final/RCE/appeal/interview options advised → amendments/arguments drafted → attorney review → client approval → response filed → advisory action/next route confirmed.
- **Appeal (`APL`):** appealable rejection → notice of appeal → brief → examiner answer → reply/oral hearing → PTAB decision → next action.
- **Allowance (`NOA`):** notice of allowance → issue fee/entity status → client authority → issue fee paid → issue monitored → patent issued → engagement closed.
- **Maintenance (`MFE`, `REN`):** window opened → entity status/fee verified → client authority → fee paid → receipt recorded → grace period monitored → engagement closed.
- **Post-grant review (`PGV`):** petition/institution docketed → party role/deadlines → evidence/expert work → briefing → oral hearing → final written decision → post-decision action.

### 15.3 Office/service workflows in the researched foreign-office library

The following office/service combinations are defined in the foreign-office stage-library migration as **drafts**. They become operative only after a second-person approval.

| Office | Service combinations | Workflow shape |
|---|---|---|
| AU | `NPV`, `OAR`, `EXR`, `DIV`, `CVP` | National filing, examination, response, acceptance/grant; separate divisional and convention paths. |
| CA | `NPV`, `OAR`, `EXR` | Canadian agent, English/French translation, filing, examination, examiner report, response, allowance/final fee, grant. |
| ZA | `NPV` | South African filing/formal examination/grant path; substantive-examination assumptions require confirmation. |
| SG | `NPV`, `OAR` | National filing, agent/formalities, examination/report, response and grant path. |
| GB | `NPV`, `OAR`, `EXR` | UK national filing, examination request, report/response and grant. |
| ES | `NPV`, `OAR`, `EXR` | Spanish filing, examination request, report/response and grant. |
| CN | `NPV`, `OAR`, `EXR` | Chinese agent/translation, formal examination, publication, substantive examination, response and grant/registration fee. |
| DE | `NPV`, `OAR`, `EXR` | German filing, publication monitoring, examination request, report, response and grant decision. |
| KR | `NPV`, `OAR`, `EXR` | Korean attorney, examination, office action, response, allowance and registration fee. |
| JP | `NPV`, `OAR`, `EXR` | Japanese attorney/translation, three-year examination-request path, refusal reasons, response, grant and first-year fees. |
| HK | `NPV`, `APL`, `APR` | Designated CN/EP/UK recordal, six-month recordal/registration requests, grant and appeal/response. |
| NL | `NPV` | EP validation, three-month deadline verification, translation/representative, filing, recordal and renewals. |
| CH | `NPV` | EP validation, representative/translation where required, filing, recordal and renewals. |
| FR | `NPV` | EP validation, representative/translation where required, filing, recordal and renewals. |
| WO | `PCT` | Priority verification, international application, receiving office, fees, ISR/written opinion, publication and national-phase deadline handoff. |
| UP | `NPV`, `CPT` | Unitary-effect request and EPO grant/validation path. |

### 15.4 Draft grant/appeal templates

| Office | Service | Draft workflow coverage |
|---|---|---|
| IN | `GRT`, `APL`, `APR` | Grant/certificate/renewal/Form 27/opposition; High Court appeal and response. |
| US | `GRT`, `APL`, `APR` | Allowance/issue/maintenance; PTAB appeal and Examiner's answer response. |
| EP | `GRT`, `APL`, `APR` | Rule 71(3), grant/printing/claim translations, opposition/validation; Boards of Appeal and respondent response. |
| HK | `APL`, `APR` | Hong Kong appeal and appeal response. |

### 15.5 Future-dated draft office libraries in the source branch

The repository also contains migrations dated after this review baseline that seed draft stage libraries for additional offices. They are source-level proposals, not evidence that the live portal has approved workflows. The offices are `AE`, `DZ`, `EA`, `NZ`, `RU`, `KW`, `SA`, `ID`, `VN`, `LA`, `MX`, `BR`, `TH`, `MY`, `PH`, `TW`, `CL`, `CO`, `PE`, `AR`, `JO`, `QA`, `OM`, `BH`, `BD`, `LK`, `PK`, `ZM`, `ZW`, `TZ`, `UG`, `GH`, `KE`, `NG` and `EG`, plus the expanded foreign-office set above. Their migrations must be reviewed by date and approval state before being described to users as live rules.

### 15.6 “Other offices” fallback workflows — complete service stage lists

When no exact office/service template exists, the active fallback is copied from the legacy stage library. The following is the complete fallback catalogue in `backend/database/data/legacy_stage_lists.php`.

**Patent / search / drafting services**

- `PAS`, `SRH`, `PAT`, `FTO`: Matter Created → Inventor / Technology Disclosure Requested → Disclosure Received → Search Parameters Defined → Prior Art Search In Progress → Search Report Drafted → Search Report Reviewed Internally → Search Report Shared with Client.
- `PRV`: Matter Created → Inventor Disclosure Requested → Inventor Disclosure Received → Prior Art Search (Optional) → Draft Started → Draft Completed → Internal Review → Corrections Incorporated → Partner Review → Client Review → Client Approved → Forms Prepared (Form 1, 2, 3) → Government Fees Calculated → Filed with IPO → Application Number Received → Completed — CPT Deadline Set (12 months).
- `CPT`, `CPE`: Matter Created → Inventor Disclosure Reviewed → Claims Drafted → Claims Shared with Client → Claims Approved by Client → Specification Drafting Started → Draft Completed → Internal Review → Corrections Incorporated → Partner Review → Draft Shared with Client → Client Feedback Received → Revised Draft Completed → Forms Prepared (Form 1, 2, 3) → Government Fees Paid → Filed with IPO → Completed — Awaiting Publication.
- `CPD`: Matter Created → Inventor Disclosure Requested → Inventor Disclosure Received → Claims Drafted → Claims Shared with Client → Claims Approved by Client → Specification Drafting Started → Draft Completed → Internal Review → Corrections Incorporated → Partner Review → Draft Shared with Client → Client Feedback Received → Revised Draft Completed → Forms Prepared (Form 1, 2, 3) → Government Fees Paid → Filed with IPO — Awaiting Publication.
- `CVP`: Matter Created → Priority Application Documents Received → Priority Date Verified → 12-Month Deadline Confirmed → Claims Drafted (adapted for Indian law) → Specification Drafted → Internal Review → Partner Review → Client Approval → Forms Prepared (Form 1, 2, 3, 4 — Priority) → Filed with IPO (within 12 months of priority) → Completed — Awaiting Publication.
- `PCT`: Matter Created → Priority Date Verified → International Application Drafted → Receiving Office Selected → International Fees Calculated → Application Filed at Receiving Office → Filing Receipt / IB Reference Received → ISR Received → Written Opinion Received → Chapter II Examination (Optional) → Client Review of ISR / Written Opinion → National Phase Entry Deadline Set (India: 31 months) → International Publication Confirmed (18 months) → Completed — National Phase Entry Pending.

**India filing, examination, hearing, grant and post-grant services**

- `NAP`, `NPE`, `NAF`, `NPA`: Matter Created → PCT Application Documents Received → 31-Month National Phase Deadline Verified → National Phase Entry Decision Confirmed → Translation Prepared (if required) → National Phase Entry Application Drafted → Claims Adapted for Indian Law → Internal Review → Partner Review → Forms Prepared (Form 1, 2, 3 — National Phase) → Government Fees Paid → Filed with IPO (within 31 months) → Application Number Received → Completed — Awaiting Publication.
- `DVA`: Matter Created → Parent Application Identified → Claims to Divide Identified → Controller Objection / Invitation Noted → Divisional Claims Drafted → Specification Prepared → Internal Review → Partner Review → Client Approval → Forms Prepared (Form 1, 2) → Government Fees Paid → Filed with IPO — Linked to Parent → Completed — Awaiting Publication.
- `PAD`: Matter Created → Parent Patent Identified → Improvement / Addition Defined → Addition Claims Drafted → Claims Reviewed Internally → Partner Review → Client Approval → Forms Prepared (Form 1, 2 — Addition) → Government Fees Paid → Filed with IPO → Application Number Received → Completed — Awaiting Publication.
- `9EP`, `98A`: Application Filed and Priority Date Recorded → Publication Date Calculated (18 months from earliest priority) → Early Publication Requested → Published in Official Journal → Publication Number Confirmed → Completed — Ready for Examination Request.
- `18F`: Application Published → RFE Deadline Docketed (31 months; 48 months if pre-15 March 2024) → Examination Request Decision Made → Form 18 Prepared → Government Fee Calculated → RFE Filed with IPO → Completed — Awaiting FER.
- `18A`: Application Published → RFE Deadline Docketed → Grounds for Acceleration Verified → Examination Request Decision Made → Form 18A Prepared → Government Fee Calculated → RFE Filed with IPO → Completed — Awaiting expedited FER.
- `FER`, `SER`, `TER`: Examination Report Received → Response Deadline Docketed (6 months; +3 months via Form 4) → Objections Analyzed → Response Strategy Formulated → Claims Amended / Arguments Drafted → Internal Review → Partner Review → Client Communicated → Response Filed → Completed — Awaiting Controller Decision.
- `HRG`: Hearing Notice Received → Hearing Date Set → Arguments Prepared → Prior Art / Documents Compiled → Internal Review → Partner Review → Hearing Attended → Written Submissions Filed (within 15 days) → Awaiting Hearing Order.
- `GRT`: Grant Order Received → Patent Certificate Issued → Patent Number Recorded → Accumulated Renewal Fees Docketed → Renewal Schedule Set (Years 3–20) → Form 27 Schedule Set → Completed — Patent Active.
- `RPO`: Patent Lapse Identified → Restoration Window Verified (18 months) → Restoration Petition Prepared (Form 15) → Evidence Compiled → Petition Filed → Controller Decision Received → Completed — Restored or Ceased.
- `ABN`: Abandonment Trigger Identified → Rule 138 Extension Window Evaluated → Client Advised → Extension Petition Filed / Matter Closed → Completed — Restored or Abandoned.
- `PGO`: Pre-Grant Opposition Received / Filed → Representation Analyzed → Reply Statement Drafted (2 months) → Evidence Prepared → Reply Filed → Hearing Scheduled → Hearing Attended → Controller Order Received → Completed — Proceeds or Refused.
- `WDR`: Withdrawal Decision → Pre-Publication Check → Withdrawal Request Prepared → Request Filed → Withdrawal Recorded → Completed — Withdrawn.
- `OPP`: Post-Grant Opposition Filed / Received → Petition Analyzed → Reply Statement Drafted → Evidence Affidavit Prepared → Opponent Evidence Received → Evidence Reply Prepared → Hearing Scheduled → Hearing Arguments Prepared → Hearing Attended → Order Received → Completed — Maintained or Revoked.
- `27F`: Form 27 Due Date Identified → Working Statement Prepared → Client Approval → Form 27 Filed.
- `ROA`: Refusal Order Received → Review Petition Evaluated → Appeal Decision Made → Completed — Review/Appeal Filed or Closed.
- `ERH`: Appeal Decision Made → Appeal Filed at High Court → Grounds Prepared → Counter-Statement Received → Reply Filed → Oral Arguments Scheduled → Hearing Attended → Judgment / Order Received → Completed — Decision.
- `24F`: Revocation Petition Received → Reply Statement Prepared → Evidence Filed → Counter-Evidence Received → Hearing Scheduled → Hearing Attended → Order Received → Completed — Maintained or Revoked.

**Trademark fallback services**

- `TMF`, `TMC`: Instruction & mark details → Clearance search & class selection → TM-A & TM-48 prepared → Client approval → TM-A filed → Formalities/Vienna codification → Examination → Accepted & advertised → Opposition window (4 months) → Registered/certificate issued.
- `TMS`: Instruction → IP India public search → Conflicting marks analysed → Search report drafted → Internal review → Report sent → Closed.
- `TMD`: Instruction → Mark/class analysis → Advice drafted → Internal review → Advice sent → Closed.
- `TME`: Examination report docketed (1 month) → Objections analysed → Reply/evidence drafted → Internal review → Client approval → Reply filed → Awaiting Registrar decision.
- `TMJ`: Journal parameters → Journal reviewed → Conflicts flagged → Report to client → Closed.
- `TMO`: Conflicting mark identified (4 months) → Grounds analysed → Notice of opposition drafted → Client approval → TM-O filed → Counter-statement received → Evidence → Hearing → Decision.
- `TMOR`: Notice received (2 months) → Grounds analysed → Counter-statement drafted → Client approval → Counter-statement filed → Evidence → Hearing → Decision.
- `TMH`: Hearing notice → Strategy/evidence → Written submissions → Internal review → Client preparation → Hearing → Awaiting order.
- `TMG`: Registration monitored → Certificate downloaded/verified → Sent to client → Renewal date docketed → Closed.
- `TMRN`: Renewal instruction → Ten-year due date verified → Authority/fees → TM-R filed → Renewal recorded → Next renewal docketed → Closed.
- `TMA`: Assignment instruction → Deed drafted/stamped → Client execution → TM-P filed → Register updated → Closed.
- `TMWT`: Watch setup → Periodic journal review → Conflicts reported → Client instructions → Closed.
- `TMINF`: Infringement identified → Evidence gathered → Cease-and-desist drafted → Approval → Notice served → Response monitored → Escalated/closed.
- `TMMD`: Base application verified → MM2 prepared → Approval → Filed via IP India → Certified/sent to WIPO → International registration → Designated-office decisions monitored → Closed.

**Universal fallback:** any service without a specific list uses Matter Created → Documentation Received → Work In Progress → Internal Review → Partner Review → Client Approval → Filing / Submission → Completed.

### 15.7 Full stage sequences for researched foreign-office drafts

The following are the stage-by-stage sequences from the researched foreign-office library. The arrows represent order only; they do not make a date statutory unless a separate approved deadline rule exists.

**WO — PCT:** Instructions and priority date verified (12 months) → International application prepared → Receiving Office chosen → Client approval → Filed, international filing date and number recorded → Fees paid → Formalities check by RO → International Search Report and Written Opinion received → Client advised on ISR → Article 19 amendments decided (2 months from ISR) → Chapter II demand decided (22 months from priority, verify) → International publication at 18 months monitored → National phase entry list and deadlines docketed (30 or 31 months by office) → Closed.

**AU — NPV:** Entry deadline verified (31 months from priority, verify) → Agent/address for service appointed → Application and translation prepared → Client approval → Filed (national phase request) → Acceptance of filing recorded → Examination requested (within 5 years, verify) → First examination report received → Response/amendments filed (12-month acceptance period, verify) → Acceptance advertised → Opposition period monitored (3 months) → Patent sealed/granted → Renewal schedule set (annual from year 4).

**AU — DIV:** Parent identified and right to divide checked → Divisional claims prepared → Client approval → Filed before parent accepted/sealed (verify) → Examination requested → Response → Acceptance advertised → Grant.

**AU — CVP:** Convention priority date verified (12 months) → Documents and translation → Client approval → Filed claiming priority → Examination requested → Response → Acceptance → Grant.

**CA — NPV:** Entry deadline verified (30 months) → Canadian agent appointed → English/French translation → Application and claims prepared → Client approval → Filed, fees and entity status checked → Filing date/number recorded → Formalities or missing requirements → Examination requested (within 4 years, verify) → Examiner report received → Response filed (4 months, verify) → Notice of allowance → Final fee paid (within 6 months, verify) → Patent granted → Maintenance schedule set (annual from second anniversary).

**ZA — NPV:** Entry deadline verified (31 months, verify) → Agent/POA appointed → Complete specification and claims prepared → Client approval → Filed with required forms → Filing receipt recorded → Formal examination/search path → Acceptance → Grant and publication → Renewal schedule set (annual from third year, verify).

**SG — NPV:** Entry deadline verified (30 months) → Singapore agent/address for service → Application and claims prepared → Client approval → Filed → Filing recorded → Search and examination route selected/requested → Written opinion/examination report → Response and amendments → Notice of eventual grant → Grant fee and grant → Renewal schedule set (annual from fifth year, verify).

**GB — NPV:** Entry deadline verified (31 months) → Agent appointed → Application and claims prepared → Client approval → Filed → Filing recorded → Search requested (12 months from priority/filing) → Search report → Publication at 18 months monitored → Substantive examination requested (6 months from publication) → Examination report → Response (compliance period verify) → Grant → Renewal schedule set (annual from fourth year, verify).

**HK — NPV:** Route chosen (designated CN/EP/UK or original grant) → Request to record filed (6 months from designated-office publication, verify) → Recordal published → Request for registration and grant filed (6 months from recordal publication, verify) → Standard patent granted → Renewal schedule set.

**ES — NPV:** Entry deadline verified (30 months, verify) → Agent appointed → Spanish translation prepared → Application and claims prepared → Client approval → Filed → Filing recorded → Formalities check → Search report/IET and written opinion → Publication → Substantive examination requested (verify) → Response → Grant → Annual fee schedule set.

**CN — NPV:** Entry deadline verified (30 months; 32 months with late-entry surcharge, verify) → Chinese agent appointed → Chinese translation → Application and claims prepared → Client approval → Filed → Filing date/number recorded → Preliminary formal examination → Publication → Substantive examination requested (within 3 years, verify) → First Office Action → Response (4 months first action/2 months later actions, verify) → Notice of grant and registration formalities → Registration fee paid → Patent granted → Annual fee schedule set.

**CN — EXR:** Instructions → Examination deadline verified → Request and fee filed → Examination-start record captured.

**CN — OAR:** Action received and response deadline docketed → Analysis and strategy → Amendments and arguments prepared → Client approval → Response filed → Further action/decision awaited → Re-examination decision (3 months from rejection, verify).

**DE — NPV:** Entry deadline verified (30 months) → Agent appointed → German translation → Application prepared → Client approval → Filed → Filing recorded → Formalities check → Publication at 18 months → Examination requested (within 7 years, verify) → Examination report → Response → Grant decision → Annual fee schedule set from third year.

**KR — NPV:** Entry deadline verified (31 months) → Korean patent attorney appointed → Korean translation → Application and claims prepared → Client approval → Filed → Filing recorded → Examination requested (within 3 years, verify) → Office action → Response (period in action, usually 2 months, verify) → Notice of allowance → Registration fee paid (3 months, verify) → Patent registered → Annual fee schedule set.

**JP — NPV:** Entry deadline verified (30 months) → Japanese patent attorney appointed → Japanese translation → Application and claims prepared → Client approval → Filed → Filing recorded → Examination requested (within 3 years, verify) → Reasons for refusal → Response (60 days/3 months for foreign applicants, verify) → Decision to grant → First-year fees paid (30 days, verify) → Patent registered → Annual fee schedule set.

**NL / CH / FR — EP validation NPV:** Instructions and European grant noted → Validation deadline verified (3 months from grant mention) → Local representative if required → Translation if required → Client approval → Validation filed and fees paid → Validation recorded → Annual fee schedule set.

**Generic foreign-office EXR:** Instructions received and request deadline verified → Client approval and fee authority → Examination request filed and fee paid → Request recorded, examination awaited. This pattern is instantiated for AU, CA, CN, DE, GB, JP, KR and ES in the draft library; CN and JP include their three-year wording.

**Generic foreign-office OAR:** Office action received and response deadline docketed → Objections analysed → Response strategy agreed → Amendments and arguments drafted → Internal review → Client approval → Response filed → Awaiting office → Decision/acceptance recorded. This pattern is instantiated for foreign offices with an OAR draft; ZA is intentionally omitted in the researched library.

## 16. Review conclusions specific to the seven portal sections

1. The Rules & Workflow page is a configurable policy layer, not merely a help page. It changes future docket generation, stage resolution, successor-service options, business-day adjustment and case-status behavior.
2. Deadline rules, renewal calendars and lifecycle templates are approval-gated; holidays, statuses, service transitions and custom events are immediate.
3. The portal uses a precise office + service key. A generic “Other offices” workflow must never be described as the legal workflow of a named country.
4. The document should be reviewed against the deployed database as well as source migrations. Draft and future-dated migrations can exist in the repository without being live.
5. Each approved country/service combination should have a named legal owner, source citation, effective date, approval audit entry and test matter before it is relied upon for a statutory deadline.

## 17. Draft workflow approval register and Q&A

This section is deliberately written as a review form. The workflows below were found in the source branch as draft workflow libraries or future-dated draft migrations. They are included for approval discussion, but must not be described as live law or live portal behavior until the required approval is recorded in Rules & Workflow.

### 17.1 Approval decision key

For each row, the reviewer should write one of:

- **Approve as drafted** — the stage names, order, event links and deadline wording are acceptable.
- **Approve with changes** — specify the exact stage/rule/transition changes in the answer space.
- **Hold for legal confirmation** — a local agent, attorney or office source is required.
- **Reject / do not seed** — the workflow does not match the firm's service.
- **Manual docketing only** — retain the service but do not auto-generate statutory dates.

Approval requires: business owner, legal reviewer/local agent where applicable, developer/QA owner, effective date, source citation, test matter and second-person approval in the portal.

### 17.2 Draft workflow approval matrix — researched office/service workflows

| Office | Draft service(s) | What must be approved | Decision | Legal reviewer / local agent | Answer / change notes |
|---|---|---|---|---|---|
| AU | `NPV`, `OAR`, `EXR`, `DIV`, `CVP` | Entry period, agent/address, examination timing, acceptance/opposition and divisional cut-off. | __________ | __________________ | ______________________________________________ |
| CA | `NPV`, `OAR`, `EXR` | 30-month entry, agent/translation, examination request, response and final fee periods. | __________ | __________________ | ______________________________________________ |
| ZA | `NPV` | Formal-only/substantive-examination description, forms, grant and renewal start. | __________ | __________________ | ______________________________________________ |
| SG | `NPV`, `OAR` | Search/examination route, address for service, grant and renewal start. | __________ | __________________ | ______________________________________________ |
| GB | `NPV`, `OAR`, `EXR` | Search/examination periods, compliance period and renewal year. | __________ | __________________ | ______________________________________________ |
| HK | `NPV`, `APL`, `APR` | Designated-office route, six-month recordal/registration windows and appeal path. | __________ | __________________ | ______________________________________________ |
| ES | `NPV`, `OAR`, `EXR` | 30-month entry, Spanish translation, search/written opinion and examination request. | __________ | __________________ | ______________________________________________ |
| CN | `NPV`, `OAR`, `EXR` | Agent/translation, 30/32-month entry, three-year examination, response and re-examination periods. | __________ | __________________ | ______________________________________________ |
| DE | `NPV`, `OAR`, `EXR` | 30-month entry, German translation, seven-year examination request and fees. | __________ | __________________ | ______________________________________________ |
| KR | `NPV`, `OAR`, `EXR` | 31-month entry, Korean attorney/translation, three-year examination, response and registration fee. | __________ | __________________ | ______________________________________________ |
| JP | `NPV`, `OAR`, `EXR` | 30-month entry, Japanese translation, three-year examination, refusal response and first-year fee. | __________ | __________________ | ______________________________________________ |
| NL | `NPV` | EP validation route, three-month validation period, translation/representative and renewal handoff. | __________ | __________________ | ______________________________________________ |
| CH | `NPV` | EP validation route, representative/translation requirements and renewal handoff. | __________ | __________________ | ______________________________________________ |
| FR | `NPV` | EP validation route, representative/translation requirements and renewal handoff. | __________ | __________________ | ______________________________________________ |
| WO | `PCT` | Priority, Article 19, Chapter II, publication and 30/31-month national-phase handoff. | __________ | __________________ | ______________________________________________ |
| UP | `NPV`, `CPT` | Unitary-effect request, EPO grant link and national validation/renewal interaction. | __________ | __________________ | ______________________________________________ |

### 17.3 Draft grant, appeal and post-grant workflows

| Office | Draft service(s) | Approval questions | Decision | Answer / change notes |
|---|---|---|---|---|
| IN | `GRT`, `APL`, `APR` | Is the grant workflow complete? Is Form 27 transition handled? Is opposition anchored to grant publication? Are appeal periods confirmed? | __________ | ______________________________________________ |
| US | `GRT`, `APL`, `APR` | Is issue fee/maintenance sequencing correct? Is the appeal brief outer period correct? Are PTAB and Federal Circuit routes complete? | __________ | ______________________________________________ |
| EP | `GRT`, `APL`, `APR` | Are Rule 71(3), four-month grant formalities, nine-month opposition, validation and unitary-effect steps correct? | __________ | ______________________________________________ |
| HK | `APL`, `APR` | Is the appeal body, filing period and respondent-response flow confirmed for the exact HK route? | __________ | ______________________________________________ |

### 17.4 Future-dated draft office libraries

The source branch contains additional draft migrations dated after the review baseline. These must be reviewed before migration execution. The service names below are the service families represented by those draft libraries; the reviewer must confirm the exact stage rows in the migration and in the portal preview.

| Draft migration group | Offices included | Review decision | Answer / local-agent notes |
|---|---|---|---|
| `LIB-3` | MX, BR, SA, AE | __________ | ______________________________________________ |
| `LIB-5` | NZ, RU, ID, VN | __________ | ______________________________________________ |
| `LIB-6` | KW, LA, DZ, EA | __________ | ______________________________________________ |
| `LIB-7` | TH, MY, PH, TW | __________ | ______________________________________________ |
| `LIB-8` | JO, QA, OM, BH | __________ | ______________________________________________ |
| `LIB-9` | CL, CO, PE, AR | __________ | ______________________________________________ |
| `LIB-10` | BD, LK, PK, NP | __________ | ______________________________________________ |
| `LIB-11` | GH, KE, NG, EG | __________ | ______________________________________________ |
| `LIB-12` | ZM, ZW, TZ, UG | __________ | ______________________________________________ |

**Developer action before approving any future-dated group:** open the migration, list every office/service row, compare it with the deployed database, run the template preview, verify the event links, verify the country/service code exists in the dropdown and attach the legal source. Do not approve a group only because its migration ran successfully.

### 17.5 Draft workflow Q&A — active-versus-draft comparison questions

These questions are intentionally tied to the portal's office-code + service-code key. They ask the reviewer to compare the existing workflow with the proposed workflow and record which one is correct. They are not generic discovery questions. The references point to sections in this document so the answer can be made from the document and the cited legal source, not from code inspection alone.

| Q | Comparison to approve | Document references | Answer / correction |
|---|---|---|---|
| Q1 | **IN + PRV:** Is the active exact-office workflow in Section 15.1 correct, or should the longer fallback `PRV` workflow in Section 15.6 replace it? Confirm whether optional prior-art search, claim drafting, Forms 1/2/3, fee calculation and “CPT deadline set” belong in this service. | Section 15.1 `IN/PRV`; Section 15.6 `PRV`; Section 6.1 provisional rule. | ______________________________________________________________ |
| Q2 | **IN + CPT/CPD:** Which stage list is correct: the concise active exact-office templates in Section 15.1 or the detailed fallback lists in Section 15.6? Confirm the correct filing forms, client approval point, filing completion point and publication handoff. | Section 15.1 `IN/CPT`, `IN/CPD`; Section 15.6 `CPT`, `CPD`; Section 5.2. | ______________________________________________________________ |
| Q3 | **IN + FER/SER/TER:** Do the active seven-stage response workflows in Section 15.1 or the detailed fallback response workflow in Section 15.6 correctly represent internal review, partner review, client communication, Form 3/13 and response filing? | Section 15.1 `IN/FER`, `IN/SER`, `IN/TER`; Section 15.6 examination services; Section 6.1 FER rule. | ______________________________________________________________ |
| Q4 | **IN + HRG:** Is “Written submissions filed” the final operational step, or must the workflow include hearing order, Controller decision, appeal/renewal branch and document gates? | Section 15.1 `IN/HRG`; Section 15.6 `HRG`; Section 6.1 hearing rules. | ______________________________________________________________ |
| Q5 | **IN + RNF/REN:** Should the active seven-stage `RNF` workflow in Section 15.1 and the 3rd–20th-year stage list in Section 5.7 remain separate, or should `REN` and `RNF` use one standard workflow? | Sections 5.7, 7 and 15.1; Section 15.6 renewal-related services. | ______________________________________________________________ |
| Q6 | **IN + GRT:** Should the draft grant workflow in Section 15.3 become the exact office workflow? Confirm accumulated-fee timing, Form 27 schedule, grant-publication opposition date and renewal handoff before approval. | Section 15.3 `IN/GRT`; Sections 6.1, 7 and 10 findings. | ______________________________________________________________ |
| Q7 | **IN + APL/APR:** Are the draft High Court appeal and appeal-response stages in Section 15.3 complete? Confirm refusal/review/appeal event anchors, filing stages, hearing stages and judgment outcome. | Section 15.3 `IN/APL`, `IN/APR`; Section 6.1 refusal rules. | ______________________________________________________________ |
| Q8 | **US + filing services:** Are the active exact templates in Section 15.2 correct for `PRD`, `CPT`, `PIA`, `NPE` and `CON`, or does the fallback list add a required IDS, benefit claim, translation or receipt stage? | Section 15.2 filing pattern; Section 15.6 generic fallback; Section 6.2 US provisional/national-phase rules. | ______________________________________________________________ |
| Q9 | **US + OAR/NFO/FOA:** Does the active US response workflow correctly distinguish non-final, final, advisory-action, RCE, appeal and examiner-interview routes? Confirm the event that starts each branch and the six-month outer limit. | Section 15.2 office-action patterns; Section 6.2 US rules; Section 14.6 US transitions. | ______________________________________________________________ |
| Q10 | **US + NOA/MFE/REN:** Is the issue-fee workflow correctly separated from maintenance-fee workflows? Confirm that `NOA` moves to maintenance only after issue/grant and that `MFE`/`REN` use the 3.5/7.5/11.5-year schedule. | Section 15.2 allowance/maintenance; Section 7 US calendar; Section 6.2. | ______________________________________________________________ |
| Q11 | **US + GRT/APL/APR/PGV:** Which draft template is correct for issue/grant, PTAB appeal, Examiner's answer response and post-grant review? Confirm appeal brief, rehearing and Federal Circuit dates before activation. | Sections 15.2, 15.3 and 6.2. | ______________________________________________________________ |
| Q12 | **EP + NPV/GRT/APL/APR:** The source has EP-specific draft grant and appeal workflows but no equivalent active exact-office list at this baseline. Should the EP draft in Section 15.3 replace the fallback workflow? Confirm Rule 71(3), four-month grant formalities, nine-month opposition, validation and unitary-effect steps. | Sections 15.3, 15.4 and 15.7; Section 7 EP calendar. | ______________________________________________________________ |
| Q13 | **WO + PCT:** Is the PCT workflow in Section 15.7 complete for the firm's work? Confirm Article 19 timing, Chapter II demand timing and whether national-phase deadlines are created by the PCT matter or by each downstream office/service. | Sections 5.5, 15.3 and 15.7; Section 6.3. | ______________________________________________________________ |
| Q14 | **Foreign NPV:** For each AU, CA, ZA, SG, GB, HK, ES, CN, DE, KR, JP, NL, CH and FR matter, is the researched draft in Sections 15.3/15.7 more accurate than the generic fallback in Section 15.6? Record the exact office/service rows that should be approved. | Sections 15.3, 15.6 and 15.7; Section 7. | ______________________________________________________________ |
| Q15 | **Foreign EXR/OAR:** For AU, CA, CN, DE, GB, JP, KR and ES, are the generic EXR/OAR patterns in Section 15.7 sufficient, or does the office need a separate response period, event, document or outcome stage? ZA is intentionally absent from the draft OAR list—confirm whether that is correct. | Sections 15.3 and 15.7; Section 6.3. | ______________________________________________________________ |
| Q16 | **HK + NPV/APL/APR:** Does the Hong Kong recordal/registration workflow in Sections 15.3 and 15.7 match the designated CN/EP/UK route used by the firm? Confirm whether the appeal draft is needed for every HK matter or only selected routes. | Sections 15.3 and 15.7. | ______________________________________________________________ |
| Q17 | **NL/CH/FR + NPV:** Are these always EP validations, or does the firm also open direct national filings? Confirm whether the three-month validation stage and national renewal handoff are correct. | Sections 15.3 and 15.7. | ______________________________________________________________ |
| Q18 | **UP + NPV/CPT:** Is the unitary-effect draft in Section 15.3 the correct service model, and should it create an EPO renewal schedule, a national validation schedule, or both? | Sections 7, 15.3 and 15.7. | ______________________________________________________________ |
| Q19 | **Future-dated draft groups:** For each group in Section 17.4, does the proposed office/service workflow match the firm's actual service? Mark each office/service as approve, modify, hold or manual only; do not approve the whole group without reviewing each row. | Section 17.4; source draft migration group named there. | ______________________________________________________________ |
| Q20 | **Fallback precedence:** When an exact office/service workflow, an office `*` workflow and a legacy fallback all exist, does the precedence described in Sections 14.2 and 15.6 match the intended portal behavior? | Sections 14.2, 15.1–15.7. | ______________________________________________________________ |
| Q21 | **Event-to-stage mapping:** For every approved draft, are the event links shown in Sections 5–6 and 14.7 correct? Identify any stage that should advance on a different event or remain manual. | Sections 5, 6, 14.7 and 15.1–15.7. | ______________________________________________________________ |
| Q22 | **Service transitions:** Do the seeded transitions in Section 14.6 cover every approved active/draft workflow? Identify missing moves such as examination, grant, renewal, appeal, restoration, opposition or validation. | Section 14.6; Sections 15.1–15.7. | ______________________________________________________________ |
| Q23 | **Deadline rules versus stage labels:** Where a draft stage name contains a period, is there a matching deadline rule in Section 6 or an approved rule in Section 14.1? If not, should the period be removed from the stage name or added as a rule? | Sections 6, 14.1, 15.6 and 15.7. | ______________________________________________________________ |
| Q24 | **Renewal calendar versus workflow:** Does the renewal year/fee calendar in Section 7 match the renewal stages and renewal service in Sections 5.7 and 15.1–15.3? Record any conflict in year range, anchor, opening window, grace or post-grant handoff. | Sections 5.7, 7, 14.3 and 15.1–15.3. | ______________________________________________________________ |
| Q25 | **Live/draft decision:** For each comparison above, which workflow is the approved business truth, what is the exact effective date, and should existing open cases be migrated or remain on their current stage list? | Sections 14.2, 17.1 and 17.6. | ______________________________________________________________ |

### 17.6 Answer key format for each comparison

For every question above, record the answer in this format:

```text
Office/service: ______________________________________________
Current workflow/reference section: ____________________________
Draft workflow/reference section: ______________________________
Correct workflow: current / draft / merged / manual only
Exact changes required: ________________________________________
Deadline or event-rule changes required: ________________________
Source document or legal reference: ____________________________
Approved by: __________________________ Date: _________________
Developer implementation owner: _______________________________
```

### 17.7 Approval sign-off block

| Item | Answer |
|---|---|
| Office/service or draft group reviewed | ______________________________________________ |
| Business owner | ______________________________________________ |
| Legal reviewer | ______________________________________________ |
| Local agent / office source checked | ______________________________________________ |
| Developer/QA reviewer | ______________________________________________ |
| Decision | Approve / Approve with changes / Hold / Reject / Manual only |
| Source citation attached | Yes / No |
| Test matter used | ______________________________________________ |
| Existing cases to migrate? | Yes / No / Case-by-case |
| Effective date | ______________________________________________ |
| First approver and date | ______________________________________________ |
| Second approver and date | ______________________________________________ |
| Follow-up actions | ______________________________________________ |

## 18. Developer implementation notes for approvals

Before a draft becomes active, the developer should verify:

1. The exact office and service codes exist in the vocabulary and docket parser.
2. The template has a unique active version and a superseded predecessor where applicable.
3. Every stage has an intentional status, order, target duration and event link.
4. Event keys exist and are offered for that office; custom event keys cannot collide with built-ins.
5. Every statutory deadline has a source, anchor field, offset, adjustment rule, outer limit and risk level.
6. The normal date and grace/extension date are stored separately.
7. Office holidays are loaded for the correct jurisdiction and are not confused with payroll holidays.
8. The renewal calendar does not rewrite paid, invoiced, manually dated or historical rows.
9. Service transitions do not create a self-loop and correctly require event/status conditions.
10. Finished statuses stop stage migration and automatic reopening.
11. Approval and migration are audited, and restaging has a tested rollback.
12. At least one happy-path, one late/extension-path and one unauthorized/incorrect-office test exist.
13. A legal reviewer has answered the Q&A above; unanswered questions remain `Hold` or `Manual only`.

