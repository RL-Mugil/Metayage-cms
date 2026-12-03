# Patent office APIs: what exists, what we need, how to apply

Written 2026-12-04. Only facts I could confirm from an official page or a search result are stated as facts.
Anything marked **not confirmed** means I could not read an official statement either way. It does not mean the API does not exist.
Do not build a sync for an office until its row is confirmed.

## 1. Summary by office

| Office | Public API? | Gives us | Status in the portal |
|---|---|---|---|
| **EP (EPO)** | Yes, Open Patent Services (OPS) | Register status, grant, renewal-fee-paid events, refusal/withdrawal | **Live.** Syncs 08:00 and 16:00 IST, changes go to Approvals |
| **US (USPTO)** | Yes, Open Data Portal (ODP). Needs an API key and a USPTO.gov account; registration is required from 18 Jun 2026. The old PEDS system was retired in March 2025 (USPTO notices) | Application status and file wrapper. A **maintenance-fee endpoint is not confirmed** | Not built. US maintenance fees are computed by rule (37 CFR 1.362) and labelled "By rule" |
| **IN (IPO India)** | No public API known. **Not confirmed.** | Nothing | Manual: e-register lookups by a person |
| **AU (IP Australia)** | Developer portal on MuleSoft. Access is by form, manual approval, about 3 business days, then client id/secret by email. **Whether a patent or AusPat API is offered is not confirmed** (a third-party page says patent search shapes are not publicly documented) | Unknown | Not built. Annuity calendar by rule |
| **KR (KIPO)** | KIPRIS Plus Open API, key via the KIPRIS Plus site or data.go.kr; some listings show 1,000 free calls a month. **An annual-fee or registration-status operation is not confirmed** | Unknown | Not built |
| **JP (JPO)** | Patent information API on a trial basis since 2022 (JPO). Details not readable by automated fetch | Unknown | Not built; no Japanese cases in the portfolio |
| **WO (WIPO)** | API Catalog exists (WIPO). PCT status API **not confirmed** | Unknown | Not built |
| **CA, GB, NZ, SG** | **Not confirmed.** Official pages I could read (UK IPO, IPOS Digital Hub, IPONZ) describe web portals only, with no API | Nothing confirmed | Annuity calendars by rule, payment never confirmed |
| **ZA, CN, HK, ID, RU/EA, SA, KW, VN, AE, LA, DZ** | **Not confirmed.** No official API found | Nothing | Manual docketing with a local agent |

## 2. Fallback: EPO INPADOC legal events

EPO OPS can return INPADOC legal events (from "more than 50 patent authorities" per the EPO). If some of our countries are in it, one existing key could confirm grants and lapses for them.
**Which countries are covered is not confirmed.** The EPO publishes the answer as a weekly spreadsheet:
`https://link.epo.org/web/coverage/weekly/EN-Contents-coverage-INPADOC-legal-event-data.xlsx` (about 900 KB, updated every Thursday).
Someone should open it and filter for CA, GB, AU, NZ, SG, ZA, CN, KR, HK, ID, RU, SA, KW, VN, AE. Earlier, our own test of the `legal` endpoint returned nothing for the EP family cases, so do not rely on it until a country is proven with a real case.

## 3. What to apply for, in order of value

1. **EPO OPS** is done. Keys are in Integrations, stored encrypted.
2. **USPTO Open Data Portal**: about 74 US cases. Value: status, grant and (if offered) fee data confirmed instead of computed.
   - Create a USPTO.gov account (required from 18 Jun 2026), sign in at `data.uspto.gov`, open "Getting started" and request an API key.
   - Cost and rate limits: **not confirmed** (the page needs a browser to read).
   - Then ask me to build `usptoSync` the same way as the EPO one (review queue, Approvals). Check the key's endpoints first for maintenance-fee data; if there is none, only status and grant dates can be confirmed.
3. **IP Australia** (10 AU cases): request access on the IP Australia API transaction channel page, ask them in the form whether a patent status API is offered. Only worth doing if it is.
4. **KIPRIS Plus** (Korea): only if Korean cases grow; check for a registration-status operation before applying.
5. India (about 145 cases) has no API. Plan on a person or agent checking the e-register, then entering grant dates. This is the biggest gap.

## 4. Where keys go in the portal

Integrations → the office's card → paste the key fields → **Test** → switch the card on. Secrets are encrypted; never put them in `.env` or chat.

## 5. How the portal treats data from each source

- Confirmed at the office (EPO Register) → "EPO verified" in Compliance.
- Computed from a legal rule → "By rule" while in the future.
- Past due with no payment record and no office confirmation → **Needs verification** tab, never counted as Critical.
- A rule that cannot apply (for example annual renewals on US patents) → hidden.
