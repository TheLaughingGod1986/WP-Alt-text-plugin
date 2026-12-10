# Usage Analytics Opt-In Prompt — Design

Status: **implemented** on `feat/usage-analytics-opt-in-prompt`, branched from `origin/main`
@ 4.6.147 (26 Nov 2026). Sections below marked *Revised during implementation* differ from
the design as first approved; the reason is recorded in each.

## Why this exists

4.6.142 (22 Oct 2026) made usage analytics opt-in only:

- `BBAI_Telemetry::has_telemetry_consent()` requires a stored `yes` **and**
  `bbai_telemetry_consent_source === 'settings'`.
- `maybe_reset_implied_consent()` deletes the activation-implied `yes` that pre-4.6.141
  builds wrote without asking (one-shot, marker `bbai_telemetry_consent_reset_4_6_142`).

Telemetry has been silent since 26 Oct as a direct and intended consequence. **The
phone-home works.** Do not "fix" it and do not revert to default-on — that would breach
the WordPress.org guideline this change was made to satisfy.

## Correction: something *does* already ask — but only guests, and too early

*Revised during implementation.* The design was written on the premise that nothing ever
asks. That is not quite true, and the real picture matters:

`BBAI_First_Run::render_consent_card()` renders a consent card with the headline
"Help improve OpptiAI Alt Text?" and a genuine Yes/No pair, posting
`consent_source=guest_card`. It is called from exactly one place —
`admin/partials/dashboard-body.php:1275` — which sits inside the
`if ( $bbai_has_no_saas_account )` branch, below the hero.

So the ask that exists has two holes, and together they explain the ~0% rate:

1. **It only reaches guests.** Anyone with a connected BeepBeep account — including every
   paying customer, the cohort whose behaviour is most worth knowing — never sees it.
2. **It asks before any value is delivered.** It renders on the guest dashboard on arrival,
   gated only on "no answer yet", not on first success. Asking for analytics consent before
   the plugin has done anything is the weakest possible moment.

The gap this notice closes is therefore narrower and better defined than "nothing asks":
**no admin with an account is ever asked, and no one is asked at the moment the product has
just proved itself.** One well-timed ask that reaches everybody is the fix.

## What already exists (reuse, do not reinvent)

| Thing | Where | Note |
|---|---|---|
| First-success marker | `BBAI_Review_Prompt::FIRST_SUCCESS_OPTION` = `bbai_first_success_at` | **Consent-free.** Set on `bbai_alt_text_generated`. |
| Generation hook | `admin/traits/trait-core-generation.php:291` | `do_action('bbai_alt_text_generated', $attachment_id, $alt_text, $meta)` |
| Inline notice pattern | `includes/class-bbai-review-prompt.php` | `init()`/`should_show()`/`render_notice()`/`handle_action()` + admin-post + nonce. Copy this shape. |
| Ask arbitration | `BBAI_Review_Prompt::owns_review_ask()` | Already used by `dashboard-body.php:1387` and `class-bbai-phase17-engine.php:68,227` to stand other asks down. |
| Consent writer | `BBAI_Telemetry::set_consent(bool, string $source)` | Always writes `'settings'` to `CONSENT_SOURCE_OPTION`, then `record_opt_in_lifecycle($source)`. |
| Consent sources | `BBAI_Telemetry::CONSENT_SOURCES` (line 50) | `array('settings','guest_card')` — extend. |
| Canonical control + disclosure wording | `admin/partials/settings-usage-analytics.php` | Stays the source of truth. New copy must match it. |

### The chicken-and-egg, and why it is already solved

`BBAI_Telemetry::first_value_properties()` (line 227) returns early when consent is absent
— **before** its `add_option('bbai_telemetry_first_generation_at', ...)`. So on a
non-consenting site the telemetry-side first-generation marker is never written. It cannot
be the trigger.

`bbai_first_success_at` is written unconditionally by `BBAI_Review_Prompt::mark_first_success()`
on the same hook. **Use that.** No new tracking, no new hook, nothing consent-gated.

## Trigger

Show on a plugin admin screen when all hold:

1. `is_admin()` and `current_user_can('manage_options')` — matches the Settings card's check.
   Consent is site-wide, so the ask is for people who can actually grant it.
2. Current screen is one of the plugin's own pages, excluding `bbai-checkout` and
   `bbai-onboarding` — same rule as `BBAI_Review_Prompt::is_plugin_screen()`.
3. `get_option('bbai_first_success_at')` is truthy — value has been delivered.
4. `! defined('BBAI_TELEMETRY_CONSENT')` — the choice is forced in `wp-config.php`; asking
   would be a lie.
5. No explicit answer on record: **not** (`get_option('bbai_telemetry_consent', false) !== false`
   **and** `get_option('bbai_telemetry_consent_source','') === 'settings'`). A site that
   already said yes or no in Settings is never asked. Sites whose implied `yes` the 4.6.142
   reset deleted fall through to eligible, which is correct — they were never asked.
6. Prompt state is `''` or (`snoozed` with `snoozed_until` elapsed).

Deliberately **not** gated on image counts or session counts. The review ask earns a higher
bar because it asks for public effort; this asks for a setting, at the moment the product
has just proved itself.

## State machine

*Revised during implementation — simpler than designed.* The terminal states need no storage
of their own: "answered" is already represented by the consent options, because both buttons
post to `BBAI_Telemetry::handle_consent_form()`, which writes `bbai_telemetry_consent`
(`yes` or `no`) and `bbai_telemetry_consent_source = settings`. `consent_answered()` reads
those, so a decline is permanent for free. That removed two option keys and the custom
admin-post action the design called for.

```
            first success + eligible screen + no answer on record
                        |
                        v
                [ ask 1 renders ]  -- impression recorded, next ask pushed 30d out
                        |
         +--------------+--------------+
         |              |              |
   "Turn on"        "No thanks"      × / ignore
         |              |              |
         v              v              v
   consent=yes     consent=no      (nothing stored beyond the
   never asks      never asks       impression already recorded)
   again           again                        |
                                              30 days
                                                |
                                                v
                                        [ ask 2 renders ]  -- "last time we'll ask"
                                                |
                                 +--------------+--------------+
                                 |              |              |
                           "Turn on"       "No thanks"      × / ignore
                                 |              |              |
                                 v              v              v
                            consent=yes    consent=no      shown_count == MAX_SHOWS
                                                            -> retired, never again
```

Each render schedules the next possible ask 30 days out, so the two impressions are a month
apart rather than on consecutive page loads. `×` is therefore the plain WordPress
`is-dismissible` control — client-side only, no round-trip — because the render has already
done the snoozing. Hard cap: **two impressions, ever.**

## Option keys

Two site-wide `wp_options`, `autoload = false`, consent-free.

| Key | Type | Meaning |
|---|---|---|
| `bbai_analytics_prompt_shown_count` | int | Incremented on each render. Cap `MAX_SHOWS` = 2. |
| `bbai_analytics_prompt_snoozed_until` | int | Unix ts; the next ask may not render before this. |

Snooze: **30 days** (`SNOOZE_DAYS`). Longer than the review prompt's 7/14 because a consent
ask that reappears quickly reads as pressure.

"Retired" is derived, not stored: `shown_count >= MAX_SHOWS` with no answer on record.

Both keys are added to the `$bbai_options` list in `uninstall.php`.

## Arbitration — three asks, never two at once

*Revised during implementation:* there are three surfaces, not two.

**1. Against the guest consent card.** Both ask the same question. The card renders only on
the dashboard (`page=bbai`) in the no-account branch, so the notice stands down there:
`another_surface_owns_ask()` returns true when the current page is `bbai` **and**
`BBAI_First_Run::should_show_consent_card()` is true. On every other plugin screen the
notice is free to ask, which is how account holders finally get asked at all. The guest card
is left exactly as shipped — it is tested, and for a guest on the dashboard it is the better
placement.

The notice also stands down on `bbai-settings`, where the toggle is already on screen, and
on `bbai-checkout` / `bbai-onboarding`, which run flows of their own.

**2. Against the WordPress.org review ask.** Both fire off the same first-success signal.
**Analytics asks first:** every day without consent is data permanently lost, whereas a
review ask only gets stronger as more value accrues, and this ask self-terminates within two
impressions.

`BBAI_Review_Prompt::should_show()` returns false while
`BBAI_Usage_Analytics_Prompt::owns_consent_ask()` is true. That helper is
`$rendered || should_show()` — the `$rendered` half matters, because the notice renders at
`admin_notices` priority 9 and then records its impression, which makes `should_show()` false
for the rest of the request; without the flag the review ask would slip in immediately
behind it on the same page load.

Ownership is scoped to the request, not the 30-day window, so during the snooze the review
ask runs normally. The two alternate across page loads; they never stack on one.

## Copy deck

Register: plain and direct, matching `settings-usage-analytics.php` and
`BBAI_Review_Prompt`. Every string through `esc_html__` / `esc_html_e` with text domain
`beepbeep-ai-alt-text-generator`. No pre-ticked box anywhere — it is two buttons.

### First ask

- **Heading (strong, inline):** `Help improve OpptiAI Alt Text?`
- **Body:** `That's your first alt text generated. If you turn on usage analytics, we can see which screens and buttons are used and whether actions succeed — that's how we decide what to fix next. We never send alt text, file names, image content, emails or passwords.`
- **Primary:** `Turn on usage analytics`
- **Secondary:** `No thanks`
- **Meta:** `Sent to PostHog (privacy policy). You can turn it off any time in Settings.`
  (`privacy policy` → `https://posthog.com/privacy`, `target="_blank" rel="noopener noreferrer"` — same as the Settings card.)

### Second and final ask

- **Heading:** `Usage analytics are still off`
- **Body:** `Turning them on helps us decide what to fix next. We never send alt text, file names, image content, emails or passwords. This is the last time we'll ask.`
- Buttons and meta: unchanged.

"This is the last time we'll ask" is a true statement about the state machine. Keep it true.

### After the choice

Reuse the Settings card's strings verbatim: `Saved. Usage analytics are on.` /
`Saved. Usage analytics are off.`

## Wireframe

```
┌────────────────────────────────────────────────────────────────────────┐
│ ▌ Help improve OpptiAI Alt Text? That's your first alt text        [×] │
│ ▌ generated. If you turn on usage analytics, we can see which          │
│ ▌ screens and buttons are used and whether actions succeed —           │
│ ▌ that's how we decide what to fix next. We never send alt text,       │
│ ▌ file names, image content, emails or passwords.                      │
│ ▌                                                                      │
│ ▌ ┌──────────────────────────┐  No thanks                              │
│ ▌ │ Turn on usage analytics  │                                         │
│ ▌ └──────────────────────────┘                                         │
│ ▌                                                                      │
│ ▌ Sent to PostHog (privacy policy). You can turn it off any time       │
│ ▌ in Settings.                                                         │
└────────────────────────────────────────────────────────────────────────┘
   ▌ = notice-info left border      [×] = plain WordPress dismiss, not a decision
```

Standard `notice notice-info is-dismissible` + `bbai-preserve-notice`, as
`BBAI_Review_Prompt::render_notice()` does. No new CSS, no new JS, no modal. Appears on the
next plugin page view after the first generation.

## Integration points

As built. Five files, one of them new; ~30 lines changed in shipped code.

1. **New** `includes/class-bbai-usage-analytics-prompt.php` (236 lines) — class
   `BBAI_Usage_Analytics_Prompt` in `BeepBeepAI\AltTextGenerator`, modelled on
   `class-bbai-review-prompt.php`. Public surface: `init()`, `consent_answered()`,
   `is_pending()`, `should_show()`, `owns_consent_ask()`, `render_notice()`.
   **No admin-post action of its own** — the buttons post to
   `BBAI_Telemetry::CONSENT_FORM_ACTION` with `wp_nonce_field`, so consent keeps a single
   writer and the existing redirect and "Saved." confirmation come for free.
2. `beepbeep-ai-alt-text-generator.php` — `require_once` + `::init()` directly after the
   `BBAI_First_Run` pair (so `should_show_consent_card()` is loadable for the ownership
   check). Registers `admin_notices` at **priority 9**, ahead of the review ask at 10.
3. `includes/class-bbai-telemetry.php:50` — `'first_value_prompt'` added to
   `CONSENT_SOURCES`. The **only** telemetry change: `set_consent()` already writes
   `'settings'` to `CONSENT_SOURCE_OPTION`, so a prompt opt-in satisfies
   `has_telemetry_consent()` unchanged, while `normalize_consent_source()` now preserves the
   new source into `record_opt_in_lifecycle()` for attribution.
4. `includes/class-bbai-review-prompt.php` — `should_show()` stands down while
   `owns_consent_ask()` is true (see Arbitration).
5. `uninstall.php` — the two new options added to `$bbai_options`.

Not changed: `admin/partials/settings-usage-analytics.php` (still the canonical control) and
`includes/class-bbai-first-run.php` (the guest card ships as-is).

`is_plugin_screen()` is `private` on `BBAI_Review_Prompt`, so the eight-line page check is
duplicated in the new class rather than refactoring a shipped file. Extracting both to a
shared helper is a reasonable follow-up, deliberately not done here.

## Tests

`tests/phpunit/UsageAnalyticsPromptTest.php` — 22 tests, 58 assertions, modelled on
`FirstRunGuidanceTest.php` (separate processes, stubs in
`tests/phpunit/stubs-usage-analytics-prompt.php`, which builds on `stubs-first-run.php`).

Covered:

- **Trigger** — not shown before `bbai_first_success_at`; shown once it exists; and an
  explicit guard that the trigger works while `has_telemetry_consent()` is false, which is
  the chicken-and-egg this design exists to avoid.
- **Who and where** — hidden from users without `manage_options`; hidden outside plugin
  screens; hidden on `bbai-checkout`, `bbai-onboarding` and `bbai-settings`; stands down on
  the dashboard while the guest card is asking, and asks on other plugin screens in the same
  state.
- **Existing answers are final** — never shown after a Settings `yes` or a Settings `no`;
  never shown when `BBAI_TELEMETRY_CONSENT` is defined; **shown** to sites whose implied
  consent `maybe_reset_implied_consent()` deleted (the population this is for).
- **Impression cap** — ask 1, then nothing on the next page load, then ask 2 a month later
  carrying the "last time" copy, then retired for good; `shown_count` never exceeds 2;
  snooze lands within 30 days.
- **The ask itself** — both buttons present, nothing pre-ticked, no checkbox; posts to
  `CONSENT_FORM_ACTION` with `bbai_consent_source=first_value_prompt`, which
  `normalize_consent_source()` preserves; discloses what is sent and what never is; opting
  in through it makes `has_telemetry_consent()` true; and rendering the prompt sends nothing
  (`$GLOBALS['bbai_test_remote_posts']` stays empty).
- **One ask per request** — the review ask stands down while this one is live, stays down
  for the rest of a request in which this one rendered, and resumes both once consent is
  answered and on later requests during the snooze.

Full suite: **420 tests, 2764 assertions, green.** The 16 reported deprecations all originate
in `tests/phpunit/CheckoutFallbackPaymentLinkTest.php:87` and are pre-existing.

No JS was added, so `tests/js/telemetry-optout-submit.test.js` is untouched.

**Not verified:** `phpcs` could not run in this environment — the project's `phpcs.xml`
references `Universal.*` and `Modernize.*` sniffs from PHPCSExtra, which is not installed in
`vendor/` (pre-existing gap, unrelated to this change). `php -l` is clean on every changed
file and the new class follows the conventions of `class-bbai-review-prompt.php`, but the
WordPress standard has not been checked. Run `composer install && composer exec phpcs`
before release.

**Manual, still to do:** fresh install → generate one alt text → confirm the notice appears
on the next plugin page view → opt in → confirm `consent_source: first_value_prompt` arrives
on the opt-in lifecycle events in PostHog.

## Measuring it

Be clear-eyed: **the prompt's conversion rate is not directly measurable.** Telemetry is off
while the prompt is on screen, so impressions can never be counted. What is available:

- **Numerator:** opt-ins attributed to the prompt, via `consent_source=first_value_prompt`
  on the opt-in lifecycle events (vs `settings` for the toggle). This is why step 3 above
  matters.
- **Denominator:** only a proxy — WordPress.org active installs, which come from the
  independent `.github/workflows/import-wporg-stats.yml` feed and are unaffected by consent.

Do not build a local impression counter and ship it later as "data"; it would be unsendable
by definition.

### Expected opt-in rate

Estimate, not a measurement:

- Current passive Settings-only: effectively **0%** (observed — zero events since 26 Oct).
- A single well-timed in-plugin ask at the value moment, for WordPress plugins generally:
  **10–25%**.
- With this design's deliberate constraints — two impressions, no nagging, a real decline
  option, no incentive offered — expect the lower half: **roughly 8–15%**.

At ~6.5k cumulative downloads that is a usable sample for product decisions, and it is the
difference between no data and some. If the measured number lands far below this, the next
lever is *where* the ask appears (dashboard card at the moment of success rather than a
notice on the next page view), not asking more often.

## Explicitly not in scope

- Any change to `has_telemetry_consent()`, `maybe_reset_implied_consent()`, or the default-off
  posture.
- Incentives for opting in (credits, discounts). Paying for consent is a dark pattern and
  risks the WP.org listing.
- Asking again after a decline, under any wording.
- A modal. The dashboard overlay exists but `owns_review_ask()` returns `true` on the inline
  notice, so the overlay is already dormant; adding a second modal surface would be a
  regression in restraint.

## Branch note

The checkout at `/Users/ben/WP-Alt-text-plugin` is on `perf/phase0-asset-purge` at 4.7.0 from
22 July — ~4 months and ~15 releases behind `origin/main`, with unrelated uncommitted changes,
and a version number *ahead* of the published 4.6.147. This work was therefore done on
`feat/usage-analytics-opt-in-prompt`, branched from `origin/main`, in a separate worktree so
that checkout was left untouched. Do not merge this into `perf/phase0-asset-purge`; it targets
`main`.

No version bump, changelog entry or readme line is included — those belong to whichever
release picks this up.
