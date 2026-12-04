/**
 * 4.6.148: when a generation batch fails because of a backend/provider-side 5xx
 * (e.g. 503 provider_rate_limited), the UI shows one calm Marketing message and
 * no success copy or ticks. Static checks on the shipped sources.
 *
 * Run offline: unshare -rn node_modules/.bin/jest tests/js
 */
'use strict';

const fs = require('fs');
const path = require('path');

const read = (p) => fs.readFileSync(path.join(__dirname, '..', '..', p), 'utf8');
const admin = read('assets/js/bbai-admin.js');
const adminMin = read('assets/js/bbai-admin.min.js');
const motion = read('assets/js/admin/micro-motion.js');

const TITLE = "Alt text couldn't be generated right now";
const BODY = 'This is a problem on our side, not your site. No tries or credits were used. Please try again later.';
const PARTIAL = "Some images couldn't be done right now. No credits were used for them. Please try them again later.";
const NO_IMAGES = 'No images in your media library yet. Upload some, then click Generate.';

describe('4.6.148 provider-unavailable failure state', () => {
    test('Marketing copy is present in source and minified bundle', () => {
        const unesc = (t) => t.split("\\'").join("'");
        for (const s of [TITLE, BODY, PARTIAL]) {
            expect(unesc(admin)).toContain(s);
            expect(unesc(adminMin)).toContain(s);
        }
    });

    test('micro-motion never shows the success inline when nothing succeeded', () => {
        const idx = motion.indexOf("var msg = 'All missing ALT text generated';");
        expect(idx).toBeGreaterThan(-1);
        const before = motion.slice(Math.max(0, idx - 600), idx);
        expect(before).toMatch(/if \(successes <= 0 && failures > 0\)/);
        expect(before).toMatch(/showNeutralInline\(cta, motionTranslate\("Alt text couldn't be generated right now"\), 8000\)/);
    });

    test('neutral inline has no tick element', () => {
        const fn = motion.slice(motion.indexOf('function showNeutralInline'), motion.indexOf('function showSuccessInline'));
        expect(fn).not.toMatch(/✓|checkmark|__icon/);
    });

    test('batch stops after the first provider-side failure', () => {
        expect(admin).toMatch(/if \(isProviderUnavailableResult\(error\)\) \{\s*\/\/ Backend\/provider-side 5xx[\s\S]{0,300}providerStopped = true;\s*skipped \+= queue\.length;\s*queue = \[\];/);
    });

    test('live feed ticks only real successes', () => {
        expect(admin).toContain('var succeededForLiveFeed = Math.min(completed, Math.max(0, parseInt(displayState.processed, 10) || 0));');
        expect(admin).not.toMatch(/logBulkProgressSuccess\(intro\)/);
    });

    test('quota codes are excluded from provider detection (JS)', () => {
        const fn = admin.slice(admin.indexOf('function isProviderUnavailableResult'), admin.indexOf('function isProviderUnavailableCompletion'));
        expect(fn).toMatch(/'quota_exhausted'/);
        expect(fn).toMatch(/status === 402 \|\| status === 429/);
    });
});

describe('4.6.148 copy', () => {
    test('no-images Site Health line', () => {
        expect(read('admin/partials/dashboard-hero.php')).toContain(NO_IMAGES);
        expect(admin).toContain(NO_IMAGES);
    });

    test('copy pass rewrites', () => {
        expect(read('admin/partials/dashboard-logged-in-page.php')).toContain('Your plan allows up to 5 generations a day, out of your 25 credits each month.');
        expect(admin).toContain("That's your daily limit of 5 generations. You still have %d of your monthly credits left");
        expect(admin).toContain('Daily limit reached for today (5/day). %d monthly credits still left. Your daily limit resets tomorrow.');
    });

    test('changelog uses Marketing line', () => {
        const line = "Show one clear message when alt text can't be generated, instead of a success message and ticks.";
        expect(read('readme.txt')).toContain(line);
        expect(read('CHANGELOG.md')).toContain(line);
    });
});


function extractFunction(src, name) {
    const start = src.indexOf('function ' + name + '(');
    if (start < 0) {
        throw new Error('missing function ' + name);
    }
    const brace = src.indexOf('{', start);
    let depth = 0;
    for (let i = brace; i < src.length; i++) {
        if (src[i] === '{') depth++;
        else if (src[i] === '}') {
            depth--;
            if (depth === 0) {
                return src.slice(start, i + 1);
            }
        }
    }
    throw new Error('unclosed function ' + name);
}

function loadProviderHelpers() {
    const src = read('assets/js/bbai-admin.js');
    const isProviderUnavailableResult = new Function(
        'return ' + extractFunction(src, 'isProviderUnavailableResult')
    )();
    const isProviderUnavailableRun = new Function(
        'return ' + extractFunction(src, 'isProviderUnavailableRun')
    )();
    return { isProviderUnavailableResult, isProviderUnavailableRun };
}

/**
 * Model of the inline-generate queue catch: still stop after the first
 * provider/5xx error, but the provider screen is used only when every
 * recorded failure was provider-side.
 */
function simulateInlineQueue(outcomes, helpers) {
    const { isProviderUnavailableResult, isProviderUnavailableRun } = helpers;
    const queue = outcomes.slice();
    let successes = 0;
    let failures = 0;
    let skipped = 0;
    let providerStopped = false;
    let nonProviderFailures = 0;
    const requests = [];
    const log = [];
    while (queue.length) {
        const item = queue.shift();
        requests.push(item);
        if (item.kind === 'success') {
            successes++;
            continue;
        }
        const error = item.error;
        failures++;
        if (isProviderUnavailableResult(error)) {
            providerStopped = true;
            skipped += queue.length;
            queue.length = 0;
        } else {
            nonProviderFailures++;
        }
        const useProviderLog = isProviderUnavailableResult(error) && nonProviderFailures === 0;
        log.push(useProviderLog ? 'provider-title' : 'image-error');
    }
    const showProviderScreen = isProviderUnavailableRun(failures, false, providerStopped, nonProviderFailures);
    return {
        successes,
        failures,
        skipped,
        requests: requests.length,
        providerStopped,
        nonProviderFailures,
        showProviderScreen,
        usePartialProviderCopy: showProviderScreen && successes > 0,
        log
    };
}

describe('4.6.148 mixed-batch provider screen', () => {
    const helpers = loadProviderHelpers();
    const err401 = { status_code: 401, code: 'auth_required', message: 'Authentication required. Please log in to continue.' };
    const err503 = { status_code: 503, provider_unavailable: true, backend_error_code: 'provider_rate_limited' };

    test('401 then 503 keeps the 4.6.147 Generation failed handling', () => {
        const run = simulateInlineQueue(
            [{ kind: 'fail', error: err401 }, { kind: 'fail', error: err503 }, { kind: 'success' }],
            helpers
        );
        expect(run.requests).toBe(2);
        expect(run.failures).toBe(2);
        expect(run.successes).toBe(0);
        expect(run.skipped).toBe(1);
        expect(run.providerStopped).toBe(true);
        expect(run.nonProviderFailures).toBe(1);
        expect(run.showProviderScreen).toBe(false);
        expect(run.usePartialProviderCopy).toBe(false);
        expect(run.log).toEqual(['image-error', 'image-error']);
    });

    test('503 then a stop shows the provider screen and does not send the rest', () => {
        const run = simulateInlineQueue(
            [{ kind: 'fail', error: err503 }, { kind: 'fail', error: err401 }, { kind: 'success' }],
            helpers
        );
        expect(run.requests).toBe(1);
        expect(run.failures).toBe(1);
        expect(run.skipped).toBe(2);
        expect(run.providerStopped).toBe(true);
        expect(run.nonProviderFailures).toBe(0);
        expect(run.showProviderScreen).toBe(true);
        expect(run.log).toEqual(['provider-title']);
    });

    test('success then 401 then 503 is reachable and keeps old partial handling', () => {
        const run = simulateInlineQueue(
            [{ kind: 'success' }, { kind: 'fail', error: err401 }, { kind: 'fail', error: err503 }, { kind: 'success' }],
            helpers
        );
        expect(run.requests).toBe(3);
        expect(run.successes).toBe(1);
        expect(run.failures).toBe(2);
        expect(run.skipped).toBe(1);
        expect(run.providerStopped).toBe(true);
        expect(run.nonProviderFailures).toBe(1);
        expect(run.showProviderScreen).toBe(false);
        expect(run.usePartialProviderCopy).toBe(false);
        expect(run.log).toEqual(['image-error', 'image-error']);
    });

    test('success then 503 uses the partial provider copy', () => {
        const run = simulateInlineQueue(
            [{ kind: 'success' }, { kind: 'fail', error: err503 }, { kind: 'success' }],
            helpers
        );
        expect(run.requests).toBe(2);
        expect(run.successes).toBe(1);
        expect(run.failures).toBe(1);
        expect(run.showProviderScreen).toBe(true);
        expect(run.usePartialProviderCopy).toBe(true);
        expect(run.log).toEqual(['provider-title']);
    });
});
