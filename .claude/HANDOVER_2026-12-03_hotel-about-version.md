# Handover from the hotel repos (profile Claude, 2026-12-03): supplier details, version and licence extras

Owner 2026-12-03: "all these are controlled from the msp control panel db including the version". Pick this up when
your current session's work is finished. Owner decision needed before building items 2-4 (each is a FEATURE).

## 1. READY ON THE HOTEL SIDE: send supplier + version in the signed licence answer
Hotels (Liwonde, then Rosalyn's) already read these OPTIONAL fields from the licence payload
(`includes/system-info.php` → `rh_system_info()`); nothing changes until the panel sends them:

```json
"system_version": "2026.12.1",
"system_released": "2026-12-03",
"vendor": {
  "name": "ProManaged IT",
  "website": "https://promanaged-it.com",
  "support_email": "support@promanaged-it.com",
  "sales_email": "sales@promanaged-it.com",
  "phone": "",
  "support_hours": ""
}
```
- Hotel checks (bad values are ignored and the built-in value is kept): version `^[0-9A-Za-z][0-9A-Za-z.\-]*$`, max 20;
  released `YYYY-MM-DD`; name max 80; website must be `https://`; emails must be valid; phone max 40 and hours max 120,
  where `""` clears them (owner: no telephone numbers). No control characters anywhere.
- Shown: staff footer on every page ("System by {name} · Version {version}"), Licence page "About this system"
  (supplier, version + release date, support email, sales email, phone/hours if set, website), and the "please contact
  ..." words in licence / trial / view-only messages (`{name} ({support_email})`).
- Panel work: a DB home for the supplier details (one global row: settings) and the version (per business: the version
  deployed to it, set by the deploy flow, with a manual override), added to the payload in `public/api/licence.php`.
  The built-in fallback values are in the hotel's `includes/system-info.php` (version 2026.12.1, support@ / sales@).

## 2. TO DESIGN: Report a problem (panel-controlled)
Staff press "Report a problem" in the hotel; the report goes to the panel (new signed endpoint, like the licence check)
with the version, page, browser, user and recent errors attached; the panel lists them per client and emails
support@promanaged-it.com through the panel's own SMTP. Panel decides: switched on per client, who may report.

## 3. TO DESIGN: Licence terms acceptance
Panel stores the licence terms text with a version number. The payload carries `terms_version` (+ a URL or text);
when a hotel has not accepted that version, its administrator sees the terms once and accepts. The hotel reports back
who accepted and when; the panel keeps the record per client.

## 4. TO DESIGN: What's new after an update
Panel stores release notes per version (from the hotels' `.claude/GUIDES_AI_SYNC.md` / commit log). The payload
carries the notes for the hotel's version; staff see a "What's new in {version}" card once after an update.

## Not panel work (drafted on the hotel side, owner 2026-12-03)
Full data export (`Liwonde_Sun_Hotel_2026/.claude/drafts/DATA_EXPORT_PLAN.md`), guest-site Terms and Conditions
(`.claude/drafts/GUEST_TERMS_AND_CONDITIONS.md`), Data Processing Agreement (`OneDrive/MSP/ProManaged Legal/`).
Item 2 of the export plan asks whether the panel should be able to request an export, like it requests a backup.
