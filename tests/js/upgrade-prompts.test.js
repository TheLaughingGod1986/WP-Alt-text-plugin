/**
 * 4.6.149 upgrade journey: post-run prompt conditions, limit-hit copy, pricing-link helper,
 * allowance line, upgrade intent, pending-plan logic, weak-ALT toast and telemetry allowlists.
 * Pure helpers are lifted from the shipped sources and run in a vm with real sprintf-js.
 *
 * Run offline: unshare -rn node node_modules/jest/bin/jest.js tests/js
 */
'use strict';

const fs = require('fs');
const path = require('path');
const vm = require('vm');
const sprintfJs = require('sprintf-js');

const read = (p) => fs.readFileSync(path.join(__dirname, '..', '..', p), 'utf8');
const admin = read('assets/js/bbai-admin.js');
const adminMin = read('assets/js/bbai-admin.min.js');
const dash = read('assets/js/bbai-dashboard-scripts.js');

function extractFunction(src, name) {
    const start = src.indexOf('function ' + name + '(');
    if (start < 0) { throw new Error('missing function ' + name); }
    let i = src.indexOf('{', src.indexOf(')', start));
    let depth = 0;
    for (; i < src.length; i++) {
        if (src[i] === '{') { depth++; }
        if (src[i] === '}') { depth--; if (depth === 0) { return src.slice(start, i + 1); } }
    }
    throw new Error('unbalanced ' + name);
}
function extractVar(src, name) {
    const m = src.match(new RegExp('var ' + name + ' = [^;]+;'));
    if (!m) { throw new Error('missing var ' + name); }
    return m[0];
}

function makeStorage() {
    const data = {};
    return {
        getItem: (k) => (Object.prototype.hasOwnProperty.call(data, k) ? data[k] : null),
        setItem: (k, v) => { data[k] = String(v); },
        removeItem: (k) => { delete data[k]; },
        _data: data
    };
}

function loadAdminHelpers() {
    const names = [
        'bbaiBuildUpgradeUrl', 'bbaiGetPlanState', 'bbaiShouldShowUpgradePrompt', 'bbaiGetSameEmailNote',
        'bbaiBuildUpgradePromptCopy', 'bbaiBuildLimitHitCopy', 'bbaiBuildAllowanceLine', 'bbaiAllowanceRemainingFor',
        'bbaiParseUpgradeIntent', 'bbaiRememberUpgradeIntent', 'bbaiTakeUpgradeIntent', 'bbaiClearUpgradeIntent'
    ];
    const vars = ['BBAI_UPGRADE_INTENT_KEY', 'BBAI_UPGRADE_INTENT_MAX_AGE_MS', 'BBAI_PAID_PLAN_SLUGS', 'BBAI_FREE_PLAN_SLUGS'];
    const code = vars.map((v) => extractVar(admin, v)).join('\n') + '\n' +
        names.map((n) => extractFunction(admin, n)).join('\n') + '\n' +
        'this.api = {' + names.join(',') + '};';
    const storage = makeStorage();
    const ctx = {
        __: (s) => s,
        _n: (single, plural, n) => (Number(n) === 1 ? single : plural),
        sprintf: sprintfJs.sprintf,
        URL,
        window: { location: { origin: 'https://example.test' }, sessionStorage: storage },
        Date,
        JSON
    };
    vm.createContext(ctx);
    vm.runInContext(code, ctx);
    return { api: ctx.api, storage, ctx };
}

const { api, storage } = loadAdminHelpers();
const FREE = { plan: 'free', plan_type: 'free', quota_type: 'monthly_account', auth_state: 'authenticated', remaining: 12, limit: 50, used: 38 };
const PAID = { plan: 'growth', plan_type: 'growth', is_pro: true, quota_type: 'paid', remaining: 900, limit: 1000 };

describe('post-run upgrade prompt conditions', () => {
    test('shows only with results this run, images still missing and a known unpaid plan', () => {
        expect(api.bbaiShouldShowUpgradePrompt(8, 14, FREE)).toBe(true);
        expect(api.bbaiShouldShowUpgradePrompt(8, 0, FREE)).toBe(false);
        expect(api.bbaiShouldShowUpgradePrompt(0, 14, FREE)).toBe(false);
        expect(api.bbaiShouldShowUpgradePrompt(8, 14, PAID)).toBe(false);
        expect(api.bbaiShouldShowUpgradePrompt(8, 14, null)).toBe(false);
        expect(api.bbaiShouldShowUpgradePrompt(8, 14, {})).toBe(false);
        expect(api.bbaiShouldShowUpgradePrompt('x', 14, FREE)).toBe(false);
    });

    test('every paid plan slug counts as paid, in any of the plan fields', () => {
        for (const slug of ['starter', 'growth', 'pro', 'agency', 'enterprise']) {
            expect(api.bbaiGetPlanState({ plan: slug })).toBe('paid');
            expect(api.bbaiGetPlanState({ plan_type: slug })).toBe('paid');
        }
        expect(api.bbaiGetPlanState({ quota_type: 'paid' })).toBe('paid');
        expect(api.bbaiGetPlanState({ plan: 'free' })).toBe('free');
        expect(api.bbaiGetPlanState({ plan: 'trial' })).toBe('free');
        expect(api.bbaiGetPlanState({ plan: 'mystery' })).toBe('unknown');
    });

    test('copy uses _n for singular and plural and the exact strings', () => {
        expect(api.bbaiBuildUpgradePromptCopy(8, 14).message).toBe('8 images done. 14 still need alt text.');
        expect(api.bbaiBuildUpgradePromptCopy(1, 1).message).toBe('1 image done. 1 still needs alt text.');
        expect(api.bbaiBuildUpgradePromptCopy(1, 14).message).toBe('1 image done. 14 still need alt text.');
        expect(api.bbaiBuildUpgradePromptCopy(8, 1).message).toBe('8 images done. 1 still needs alt text.');
        expect(api.bbaiBuildUpgradePromptCopy(8, 14).button).toBe('Upgrade to finish the rest');
        expect(api.bbaiBuildUpgradePromptCopy(8, 14).note).toBe('Use the same email as your OpptiAI account so your plan connects.');
    });

    test('the sources use _n with the plugin text domain', () => {
        for (const s of ["_n('%1$d image done.', '%1$d images done.'", "_n('%2$d still needs alt text.', '%2$d still need alt text.'"]) {
            expect(admin).toContain(s);
        }
    });
});

describe('limit-hit screen copy', () => {
    test('headlines for the monthly and daily caps', () => {
        expect(api.bbaiBuildLimitHitCopy(false, 5).title).toBe("You've used this month's generations");
        expect(api.bbaiBuildLimitHitCopy(true, 5).title).toBe("You've reached today's limit");
        expect(api.bbaiBuildLimitHitCopy(false, 5).button).toBe('See plans');
    });

    test('body is the count sentence then the reset sentence, singular and plural', () => {
        const reset = 'Your credits renew monthly. You can still review and edit ALT text manually.';
        expect(api.bbaiBuildLimitHitCopy(false, 12).body).toBe('12 images on this site still need alt text. A paid plan covers the rest. ' + reset);
        expect(api.bbaiBuildLimitHitCopy(true, 1).body).toBe('1 image on this site still needs alt text. A paid plan covers the rest.');
    });

    test('the daily screen never shows the monthly reset sentence', () => {
        for (const n of [12, 1, 0, null]) {
            const copy = api.bbaiBuildLimitHitCopy(true, n);
            expect(copy.body).not.toContain('renew monthly');
            expect(copy.title).toBe("You've reached today's limit");
            expect(copy.button).toBe('See plans');
            expect(copy.note).toBe('Use the same email as your OpptiAI account so your plan connects.');
        }
        expect(api.bbaiBuildLimitHitCopy(true, 12).body).toBe('12 images on this site still need alt text. A paid plan covers the rest.');
        expect(api.bbaiBuildLimitHitCopy(false, 12).body).toContain('Your credits renew monthly. You can still review and edit ALT text manually.');
    });

    test('an unknown or zero count drops the count sentence and never prints a number', () => {
        for (const n of [0, null, undefined, 'abc', -3]) {
            const body = api.bbaiBuildLimitHitCopy(false, n).body;
            expect(body).toBe('Your credits renew monthly. You can still review and edit ALT text manually.');
            expect(body).not.toMatch(/\d/);
        }
    });

    test('same-email line is on the limit-hit copy and the locked modal', () => {
        expect(api.bbaiBuildLimitHitCopy(false, 3).note).toBe('Use the same email as your OpptiAI account so your plan connects.');
        expect(admin).toContain('data-bbai-same-email-note');
    });

    test('402/429 handling and provider rules from 4.6.148 are still in place', () => {
        expect(admin).toMatch(/status === 402 \|\| status === 429/);
        expect(admin).toContain('function isProviderUnavailableResult');
    });
});

describe('pricing link helper', () => {
    test('adds the four params on oppti.dev only', () => {
        const u = new URL(api.bbaiBuildUpgradeUrl('https://oppti.dev/pricing', 'post_run'));
        expect(Object.fromEntries(u.searchParams)).toEqual({
            plugin: 'alt_text', utm_source: 'wp-plugin', utm_medium: 'alt-text', utm_campaign: 'post_run'
        });
        expect(api.bbaiBuildUpgradeUrl('https://buy.stripe.com/x', 'post_run')).toBe('https://buy.stripe.com/x');
        expect(api.bbaiBuildUpgradeUrl('https://oppti.dev.evil.test/pricing', 'a')).toBe('https://oppti.dev.evil.test/pricing');
        expect(api.bbaiBuildUpgradeUrl('', 'a')).toBe('');
    });

    test('the specific surface replaces a generic campaign from PHP, other params stay', () => {
        const u = new URL(api.bbaiBuildUpgradeUrl('https://oppti.dev/pricing?plan=growth&utm_campaign=dashboard', 'limit_monthly'));
        expect(u.searchParams.get('utm_campaign')).toBe('limit_monthly');
        expect(u.searchParams.get('plan')).toBe('growth');
    });

    test('surface is sanitised and carries no personal data or site URL', () => {
        const url = api.bbaiBuildUpgradeUrl('https://oppti.dev/pricing', 'Locked Modal?x=1');
        expect(new URL(url).searchParams.get('utm_campaign')).toBe('lockedmodalx1');
        expect(url).not.toContain('example.test');
        expect(url).not.toContain('@');
    });
});

describe('allowance line before a bulk run', () => {
    test('normal case, singular and plural', () => {
        expect(api.bbaiBuildAllowanceLine(5, 12)).toBe('12 generations left this month.');
        expect(api.bbaiBuildAllowanceLine(1, 1)).toBe('1 generation left this month.');
        expect(api.bbaiBuildAllowanceLine(12, 12)).toBe('12 generations left this month.');
    });

    test('selection larger than what is left', () => {
        expect(api.bbaiBuildAllowanceLine(30, 12)).toBe('30 images selected, 12 generations left this month. The rest will need to wait for next month or a paid plan.');
        expect(api.bbaiBuildAllowanceLine(2, 1)).toBe('2 images selected, 1 generation left this month. The rest will need to wait for next month or a paid plan.');
    });

    test('nothing is invented when the remaining count is unknown', () => {
        for (const r of [null, undefined, '', 'abc', -1, NaN]) {
            expect(api.bbaiBuildAllowanceLine(5, r)).toBe('');
        }
        expect(api.bbaiBuildAllowanceLine(0, 5)).toBe('');
    });

    test('only unpaid signed-in accounts with a reported remaining count', () => {
        expect(api.bbaiAllowanceRemainingFor(FREE)).toBe(12);
        expect(api.bbaiAllowanceRemainingFor(PAID)).toBeNull();
        expect(api.bbaiAllowanceRemainingFor({ plan: 'free' })).toBeNull();
        expect(api.bbaiAllowanceRemainingFor({ plan: 'free', remaining: null })).toBeNull();
        expect(api.bbaiAllowanceRemainingFor({ plan: 'free', quota_type: 'trial', remaining: 3 })).toBeNull();
        expect(api.bbaiAllowanceRemainingFor(null)).toBeNull();
    });

    test('shown through textContent (escaped) and only at run start', () => {
        expect(admin).toContain('var allowanceLine = bbaiBuildAllowanceLine(total, bbaiAllowanceRemainingFor(getUsageSnapshot(null)));');
        expect(admin).toMatch(/\$note\.text\(String\(message\)\)/);
    });
});

describe('upgrade intent kept across sign-up', () => {
    test('stores and returns the surface once, then clears', () => {
        api.bbaiRememberUpgradeIntent('post_run');
        expect(api.bbaiTakeUpgradeIntent()).toBe('post_run');
        api.bbaiClearUpgradeIntent();
        expect(api.bbaiTakeUpgradeIntent()).toBe('');
    });

    test('expired, malformed or hostile values are ignored', () => {
        const now = 1700000000000;
        expect(api.bbaiParseUpgradeIntent(JSON.stringify({ surface: 'post_run', at: now - 60000 }), now)).toBe('post_run');
        expect(api.bbaiParseUpgradeIntent(JSON.stringify({ surface: 'post_run', at: now - 31 * 60 * 1000 }), now)).toBe('');
        expect(api.bbaiParseUpgradeIntent('not json', now)).toBe('');
        expect(api.bbaiParseUpgradeIntent(JSON.stringify({ surface: '<script>', at: now }), now)).toBe('');
        expect(api.bbaiParseUpgradeIntent(JSON.stringify({ surface: 'a', at: 'x' }), now)).toBe('');
        expect(api.bbaiParseUpgradeIntent('', now)).toBe('');
    });

    test('sign-up skips the onboarding guide while an upgrade intent is pending', () => {
        const auth = read('assets/js/auth-modal.js');
        expect(auth).toMatch(/sessionStorage\.getItem\('bbai_upgrade_intent'\)[\s\S]{0,200}return;[\s\S]{0,80}setItem\('bbai_show_post_signup_onboarding'/);
        // The ready hook must sit in the same IIFE as the function it calls (a ReferenceError otherwise).
        const iifeEnd = admin.indexOf('\n})(jQuery);');
        expect(admin.indexOf('maybeResumeUpgradeIntent();')).toBeGreaterThan(-1);
        expect(admin.indexOf('maybeResumeUpgradeIntent();')).toBeLessThan(iifeEnd);
        expect(admin.indexOf('function maybeResumeUpgradeIntent')).toBeLessThan(iifeEnd);
        expect(extractFunction(admin, 'maybeResumeUpgradeIntent')).toContain('openUpgradeModalCoalesced');
    });

    test('client-side only: no network call in the intent code', () => {
        const code = ['bbaiRememberUpgradeIntent', 'bbaiTakeUpgradeIntent', 'maybeResumeUpgradeIntent', 'handleUpgradePromptClick']
            .map((n) => extractFunction(admin, n)).join('\n');
        expect(code).not.toMatch(/\$\.ajax|fetch\(|XMLHttpRequest|sendBeacon/);
    });
});

describe('pending plan logic (bbai-dashboard-scripts.js)', () => {
    function loadPlanSync() {
        const code = extractVar(dash, 'PLAN_POLL_INTERVAL_MS') + '\n' + extractVar(dash, 'PLAN_POLL_MAX_TRIES') + '\n' +
            "var PAID_PLAN_SLUGS = ['starter', 'growth', 'pro', 'agency', 'enterprise'];\n" +
            extractFunction(dash, 'planSyncIsPaid') + '\n' + extractFunction(dash, 'planSyncShouldPoll') + '\n' +
            'this.api = { planSyncIsPaid, planSyncShouldPoll, PLAN_POLL_INTERVAL_MS, PLAN_POLL_MAX_TRIES };';
        const ctx = {};
        vm.createContext(ctx);
        vm.runInContext(code, ctx);
        return ctx.api;
    }
    const sync = loadPlanSync();

    test('polls every 5 seconds, at most 6 times', () => {
        expect(sync.PLAN_POLL_INTERVAL_MS).toBe(5000);
        expect(sync.PLAN_POLL_MAX_TRIES).toBe(6);
        const allowed = [0, 1, 2, 3, 4, 5, 6, 7].filter((n) => sync.planSyncShouldPoll(n));
        expect(allowed).toEqual([0, 1, 2, 3, 4, 5]);
    });

    test('the plan flips to paid only from a paid plan payload', () => {
        expect(sync.planSyncIsPaid({ plan: 'free', plan_type: 'free' })).toBe(false);
        expect(sync.planSyncIsPaid({ plan: 'growth' })).toBe(true);
        expect(sync.planSyncIsPaid({ is_pro: true })).toBe(true);
        expect(sync.planSyncIsPaid(null)).toBe(false);
    });

    test('uses the existing usage endpoint only and the three funnel events', () => {
        const fn = extractFunction(dash, 'startPendingPlanCheck');
        expect(fn).toContain('config.restUsage');
        expect(fn).not.toMatch(/admin-ajax|\/wp-json|rest_url|stripe/i);
        expect(fn).toContain("'checkout_returned'");
        expect(fn).toContain("'plan_active_confirmed'");
    });

    test('updateUsageDisplay updates the plan label and hides free-only prompts once paid', () => {
        expect(extractFunction(dash, 'updateUsageDisplay')).toContain('applyPlanSync(response);');
        const fn = extractFunction(dash, 'applyPlanSync');
        expect(fn).toContain('[data-bbai-plan-label-text]');
        expect(fn).toContain('[data-bbai-free-only-prompt]');
        expect(fn).toMatch(/planSyncIsPaid\(usage\)/);
    });
});

describe('weak ALT toast', () => {
    test('uses _n with the Marketing strings in source and minified bundle', () => {
        const call = "_n('Queued %d weak alt text improvement.', 'Queued %d weak alt text improvements.', queued, 'beepbeep-ai-alt-text-generator')";
        expect(admin).toContain(call);
        expect(adminMin).toContain('Queued %d weak alt text improvement.');
        expect(adminMin).toContain('Queued %d weak alt text improvements.');
        expect(admin).not.toContain('Successfully queued %d weak ALT');
        const idx = admin.indexOf(call);
        expect(admin.slice(idx, idx + 400)).toMatch(/5000/);
    });
});

describe('funnel events go through the existing consent-gated telemetry only', () => {
    const telemetry = read('assets/js/bbai-telemetry.js');
    const core = read('admin/class-bbai-core.php');

    test('allowlisted in JS and PHP', () => {
        for (const ev of ['upgrade_prompt_shown', 'upgrade_clicked', 'checkout_returned', 'plan_active_confirmed']) {
            expect(telemetry).toContain(ev + ': true');
            expect(core).toContain("'" + ev + "'");
        }
    });

    test('events carry the surface name only', () => {
        const fn = extractFunction(admin, 'trackUpgradeFunnel');
        expect(fn).toContain('dispatchAnalyticsEvent(eventName, { surface:');
        expect(fn).not.toMatch(/email|siteUrl|home_url|license/i);
        expect(extractFunction(dash, 'planSyncTrack')).toMatch(/surface: surface/);
        expect(extractFunction(dash, 'planSyncTrack')).toContain("'bbai:analytics'");
    });

    test('no new tracker or direct network send was added', () => {
        for (const n of ['trackUpgradeFunnel', 'handleUpgradePromptClick', 'maybeResumeUpgradeIntent', 'renderBulkProgressUpgradePrompt']) {
            expect(extractFunction(admin, n)).not.toMatch(/posthog|sendBeacon|fetch\(|\$\.(ajax|post)/i);
        }
    });
});

describe('copy changes from Marketing', () => {
    test('auth modal and checkout notice', () => {
        const auth = read('assets/js/auth-modal.js');
        expect(auth.split('Create a free account to keep generating. No credit card needed.').length - 1).toBe(2);
        expect(auth).toContain('Free to try. No credit card needed.');
        const core = read('admin/class-bbai-core.php');
        expect(core).toContain("Your plan and credits will update on this site once payment is confirmed. Refresh this page if they haven\\'t changed yet.");
        expect(core.split('\n').filter((l) => l.includes('once payment is confirmed')).join('')).not.toContain('shortly');
    });

    test('same-email line next to checkout buttons', () => {
        const line = 'Use the same email as your OpptiAI account so your plan connects.';
        expect(read('templates/upgrade-modal.php')).toContain(line);
        expect(read('admin/partials/bottom-upsell-cta.php')).toContain(line);
        expect(admin).toContain(line);
    });

    test('no hard-coded 12.99 left in shipped code', () => {
        for (const f of ['admin/partials/bottom-upsell-cta.php', 'admin/class-bbai-credit-usage-page.php']) {
            expect(read(f).replace(/\/\* translators:[^*]*\*\//g, '')).not.toContain('12.99');
        }
    });

    test('version 4.6.149 everywhere', () => {
        expect(read('beepbeep-ai-alt-text-generator.php')).toMatch(/Version:\s+4\.6\.149/);
        expect(read('beepbeep-ai-alt-text-generator.php')).toMatch(/define\( 'BEEPBEEP_AI_VERSION', '4\.6\.149' \)/);
        expect(read('readme.txt')).toMatch(/Stable tag: 4\.6\.149/);
        expect(JSON.parse(read('package.json')).version).toBe('4.6.149');
    });
});

describe('dashboard "Upgrade plan" button is a free-only prompt', () => {
    test('carries data-bbai-free-only-prompt only when Autopilot is not available', () => {
        const page = read('admin/partials/dashboard-logged-in-page.php');
        expect(page).toMatch(/bbai-daily-btn--upgrade"<\?php echo \$bbai_daily_can_autopilot \? '' : ' data-bbai-free-only-prompt="1"'; \?>/);
    });
});

describe('one upgrade button when credits are used up', () => {
    test('the older cap button is replaced by "Review ALT text" while the new prompt is showing', () => {
        const i = admin.indexOf('renderBulkProgressUpgradePrompt($modal, $complete, state, providerUnavailable && hasIssues);');
        expect(i).toBeGreaterThan(0);
        const block = admin.slice(i, i + 1400);
        expect(block).toContain("!$upgradePrompt.prop('hidden')");
        expect(block).toContain("ctaConfig.primary.action === 'upgrade-at-cap'");
        expect(block).toContain("applyActionButton($primaryAction, ctaConfig.secondary || null");
        expect(block).toContain("applyActionButton($secondaryAction, null");
    });
});

test('dashboard and both shipped scripts avoid fixed wallet sizes in limit copy', () => {
    for (const source of [admin, adminMin, read('admin/partials/dashboard-logged-in-page.php')]) {
        expect(source).not.toContain('used all 25 generations included');
        expect(source).not.toContain('5 generations a day, out of your 25 credits');
        expect(source).not.toContain('Daily limit reached for today (5/day)');
        expect(source).not.toContain('resets at the start of next month');
    }
});
