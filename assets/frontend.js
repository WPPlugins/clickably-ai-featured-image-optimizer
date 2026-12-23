(function () {
    'use strict';

    var cfg = window.ClickablyFront || {};
    var batchUrl = cfg.batchUrl || '';
    if (!batchUrl && !cfg.eventUrl) {
        return;
    }

    function parseNum(val, fallback) {
        if (val === undefined || val === null || val === '') return fallback;
        var n = Number(val);
        return isFinite(n) ? n : fallback;
    }

    function parseBool(val) {
        return val === true || val === 1 || val === '1' || val === 'true';
    }

    var rawThreshold = parseNum(cfg.viewThreshold, 0.8);
    var VIEW_THRESHOLD = (rawThreshold > 0 && rawThreshold <= 1) ? rawThreshold : 0.8;
    var VIEW_DWELL_MS = Math.max(0, parseNum(cfg.viewDwellMs, 350));
    var MIN_CARD_WIDTH = Math.max(20, parseNum(cfg.minCardWidth, 120));
    var MIN_CARD_HEIGHT = Math.max(20, parseNum(cfg.minCardHeight, 80));
    var rawTtlDays = parseNum(cfg.ttlDays, 7);
    var TTL_MS = (rawTtlDays > 0 ? rawTtlDays : 7) * 86400000;
    var BATCH_DELAY_MS = 1000;
    var STORAGE_PREFIX = 'clb_slot_';

    // Card-level containers ONLY (never include bare 'a' here, otherwise img.closest() stops
    // at <a class="post-thumbnail"> and misses sibling title / Read More links inside the card).
    var CARD_CONTAINER_SELECTOR = [
        '.wp-block-post',
        '.loop-card',
        'article',
        '.elementor-post',
        '.product',
        '.story-item',
        '.o-card',
        '.pt-cv-content-item',
        '.rt-holder',
        '.relpost-block-single',
        '.crp_related li',
        '.rpwwt-widget li',
        '.cat-post-item',
        'li'
    ].join(',');

    var IN_POST_BODY_SELECTOR = '.entry-content, .wp-block-post-content, .a-content, .post-content';
    var CARD_WIDGET_SELECTOR = '.wp-block-post, .crp_related, .relpost-thumb-wrapper, .pt-cv-view, .rt-tpg-container, .cat-post-item, .elementor-posts-container, .products';

    var LAZY_ATTRS = [
        'data-src',
        'data-srcset',
        'data-sizes',
        'data-lazy-src',
        'data-lazy-srcset',
        'data-lazy-sizes',
        'data-ll-src',
        'data-opt-src',
        'data-breeze-src',
        'data-orig-file',
        'data-medium-file',
        'data-large-file'
    ];
    var LAZY_CLASSES = [
        'lazyload',
        'lazyloading',
        'jetpack-lazy-image',
        'swiper-lazy',
        'rocket-lazyload'
    ];

    // -------------------------------------------------------------------------
    // 1. 0-PII Client-Side Automation, Stealth Bot, Admin/Preview & Visibility Guards
    // -------------------------------------------------------------------------
    function isPageVisible() {
        if (document.prerendering === true) return false;
        if (typeof document.visibilityState === 'string' && document.visibilityState !== 'visible') {
            return false;
        }
        return true;
    }

    function hasHardAutomationSignals() {
        try {
            if (navigator && navigator.webdriver === true) return true;
            var ua = (navigator && typeof navigator.userAgent === 'string') ? navigator.userAgent : '';
            if (ua && /HeadlessChrome|PhantomJS|Playwright|Puppeteer/i.test(ua)) {
                return true;
            }
            if (
                window._phantom ||
                window.callPhantom ||
                window.__nightmare ||
                window.Cypress ||
                window.__playwright ||
                window.__pw_manual ||
                window.__pwInitScripts ||
                window.__puppeteer_evaluation_script__ ||
                window.domAutomation ||
                window.domAutomationController ||
                window._Selenium_IDE_Recorder ||
                window.__webdriver_evaluate ||
                window.__selenium_evaluate ||
                window.__webdriver_script_function ||
                window.__webdriver_script_func ||
                window.__webdriver_script_fn ||
                window.__fxdriver_evaluate ||
                window.__driver_unwrapped ||
                window.__webdriver_unwrapped ||
                window.__driver_evaluate ||
                window.__selenium_unwrapped ||
                window.__fxdriver_unwrapped
            ) {
                return true;
            }
            if (typeof document === 'object' && document) {
                var docEl = document.documentElement;
                if (docEl && typeof docEl.getAttribute === 'function') {
                    if (
                        docEl.getAttribute('webdriver') !== null ||
                        docEl.getAttribute('selenium') !== null ||
                        docEl.getAttribute('driver') !== null
                    ) {
                        return true;
                    }
                }
                var docKeys = Object.keys(document);
                for (var di = 0; di < docKeys.length; di++) {
                    if (docKeys[di].indexOf('$cdc_') === 0 || docKeys[di].indexOf('$wdc_') === 0) {
                        return true;
                    }
                }
            }
        } catch (e) {
            // ignore
        }
        return false;
    }

    // Multi-signal 0-PII stealth headless detector (never blocks a real human on a single weak signal)
    function getStealthBotScore() {
        var score = 0;
        try {
            var isTopWin = true;
            try {
                isTopWin = (window.self === window.top);
            } catch (eTop) {
                isTopWin = false;
            }

            if (isTopWin && isPageVisible()) {
                // Default headless Chromium reports 0x0 outer window dimensions when visible
                if (
                    typeof window.outerWidth === 'number' &&
                    typeof window.outerHeight === 'number' &&
                    window.outerWidth === 0 &&
                    window.outerHeight === 0
                ) {
                    score += 2;
                }
                if (
                    window.screen &&
                    typeof window.screen.width === 'number' &&
                    typeof window.screen.height === 'number' &&
                    (window.screen.width === 0 || window.screen.height === 0)
                ) {
                    score += 2;
                }
            }

            if (navigator) {
                // Stealth plugins often patch navigator.webdriver via Object.defineProperty on the instance itself
                // (native browsers expose webdriver on Navigator.prototype, not as an own property of navigator)
                if (Object.prototype.hasOwnProperty.call(navigator, 'webdriver')) {
                    score += 1;
                }
                if ('languages' in navigator && (!navigator.languages || navigator.languages.length === 0)) {
                    score += 1;
                }
                var ua = typeof navigator.userAgent === 'string' ? navigator.userAgent : '';
                var claimsDesktopChrome =
                    ua.indexOf('Chrome/') !== -1 &&
                    ua.indexOf('Edg/') === -1 &&
                    ua.indexOf('OPR/') === -1 &&
                    ua.indexOf('Mobile') === -1 &&
                    ua.indexOf('Android') === -1 &&
                    ua.indexOf('CriOS') === -1 &&
                    ua.indexOf('Firefox/') === -1;
                if (claimsDesktopChrome && typeof window.chrome === 'undefined') {
                    score += 1;
                }
            }
        } catch (e2) {
            // ignore
        }
        return score;
    }

    function isAutomatedBrowser() {
        return hasHardAutomationSignals() || getStealthBotScore() >= 2;
    }

    var SKIP_TRACKING = isAutomatedBrowser() || parseBool(cfg.skipTracking);

    // -------------------------------------------------------------------------
    // 2. Page-Cache-Safe Storage Deduplication (0-PII, 7-day TTL, Incognito & Multi-Tab Safe)
    // -------------------------------------------------------------------------
    var memoryStore = {};

    function parseValidState(raw, now) {
        if (!raw) return null;
        try {
            var parsed = JSON.parse(raw);
            if (parsed && parsed.exp && parsed.exp > now && (parsed.v === 'v1' || parsed.v === 'v2')) {
                return parsed;
            }
        } catch (e) {
            // malformed json
        }
        return null;
    }

    function readSlotState(slotId) {
        var key = STORAGE_PREFIX + slotId;
        var now = Date.now();
        try {
            var raw = window.localStorage.getItem(key);
            if (raw) {
                var parsed = parseValidState(raw, now);
                if (parsed) {
                    memoryStore[slotId] = parsed;
                    return parsed;
                }
                window.localStorage.removeItem(key);
            }
        } catch (e1) {
            // localStorage blocked
        }
        // Always check sessionStorage too (covers QuotaExceededError on localStorage.setItem & legacy Safari Private Mode)
        try {
            var sraw = window.sessionStorage.getItem(key);
            if (sraw) {
                var sparsed = parseValidState(sraw, now);
                if (sparsed) {
                    memoryStore[slotId] = sparsed;
                    return sparsed;
                }
                window.sessionStorage.removeItem(key);
            }
        } catch (e2) {
            // ignore
        }
        var mem = memoryStore[slotId];
        if (mem && mem.exp > now) {
            return mem;
        }
        var early = (window.__clbEarlyState && window.__clbEarlyState[slotId]) ? window.__clbEarlyState[slotId] : null;
        if (early && early.exp > now && (early.v === 'v1' || early.v === 'v2')) {
            memoryStore[slotId] = early;
            return early;
        }
        return null;
    }

    function writeSlotState(slotId, state) {
        memoryStore[slotId] = state;
        var key = STORAGE_PREFIX + slotId;
        var serialized = JSON.stringify(state);
        try {
            window.localStorage.setItem(key, serialized);
            return;
        } catch (e1) {
            // fallback to sessionStorage for Incognito F5 dedup
        }
        try {
            window.sessionStorage.setItem(key, serialized);
        } catch (e2) {
            // ignore storage quota/privacy errors
        }
    }

    function cleanupExpiredStorage() {
        var now = Date.now();
        try {
            var keysToDelete = [];
            for (var i = 0; i < window.localStorage.length; i++) {
                var k = window.localStorage.key(i);
                if (!k || k.indexOf(STORAGE_PREFIX) !== 0) continue;
                if (!parseValidState(window.localStorage.getItem(k), now)) {
                    keysToDelete.push(k);
                }
            }
            for (var j = 0; j < keysToDelete.length; j++) {
                window.localStorage.removeItem(keysToDelete[j]);
            }
        } catch (e2) {
            // ignore
        }
    }

    // Keep memoryStore synchronized across sibling tabs
    try {
        window.addEventListener('storage', function (ev) {
            if (!ev || !ev.key || ev.key.indexOf(STORAGE_PREFIX) !== 0) return;
            var sid = ev.key.slice(STORAGE_PREFIX.length);
            if (!sid) return;
            var parsed = parseValidState(ev.newValue, Date.now());
            if (parsed) {
                memoryStore[sid] = parsed;
            }
        });
    } catch (eStorage) {
        // ignore
    }

    // -------------------------------------------------------------------------
    // 3. Direct Cloud Run Micro-Batch Transport + Same-Origin WP REST Fallback
    // -------------------------------------------------------------------------
    var viewQueue = [];
    var flushTimer = null;
    var DIRECT_BLOCKED_KEY = 'clb_direct_blocked';
    var DIRECT_BLOCKED_TTL_MS = 600000; // 10 minutes
    var directApiBlocked = (function () {
        try {
            var raw = window.sessionStorage.getItem(DIRECT_BLOCKED_KEY);
            if (raw) {
                var exp = Number(raw);
                if (isFinite(exp) && exp > Date.now()) {
                    return true;
                }
                window.sessionStorage.removeItem(DIRECT_BLOCKED_KEY);
            }
        } catch (eDb) {}
        return false;
    })();
    function markDirectApiBlocked() {
        directApiBlocked = true;
        try {
            window.sessionStorage.setItem(DIRECT_BLOCKED_KEY, String(Date.now() + DIRECT_BLOCKED_TTL_MS));
        } catch (eDb2) {}
    }
    var inFlightViews = {};
    var finishedSlots = {};
    var SLOTS_SYNC_KEY = 'clb_slots_sync';
    var SLOTS_SYNC_TTL_MS = 300000; // 5 minutes
    var STALE_HTML_AGE_SEC = 300;   // Refresh p1/finished only if page HTML is >5 min old (full-page cache)

    function dispatchToRestFallback(events, preferBeacon) {
        if (!cfg.eventUrl || !events || !events.length) {
            return Promise.resolve({ delivered: false, accepted: null });
        }
        var bodyStr = JSON.stringify({ events: events });
        if (preferBeacon && navigator.sendBeacon) {
            try {
                var blob = new Blob([bodyStr], { type: 'text/plain;charset=UTF-8' });
                if (navigator.sendBeacon(cfg.eventUrl, blob)) {
                    return Promise.resolve({ delivered: true, accepted: null });
                }
            } catch (eb) {
                // fallback to fetch below
            }
        }
        if (typeof fetch === 'function') {
            try {
                return fetch(cfg.eventUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: bodyStr,
                    keepalive: true,
                    credentials: 'same-origin'
                }).then(function (res) {
                    if (!res || !res.ok) {
                        return { delivered: false, accepted: null };
                    }
                    return res.json().then(function (data) {
                        var acc = (data && typeof data.accepted === 'number') ? data.accepted : null;
                        return { delivered: !data || data.ok !== false, accepted: acc };
                    }).catch(function () {
                        return { delivered: true, accepted: null };
                    });
                }).catch(function () {
                    return { delivered: false, accepted: null };
                });
            } catch (e) {
                return Promise.resolve({ delivered: false, accepted: null });
            }
        }
        return Promise.resolve({ delivered: false, accepted: null });
    }

    function dispatchBatch(events, mode) {
        if (SKIP_TRACKING || !events || !events.length) {
            return Promise.resolve({ delivered: false, accepted: null });
        }
        var isUrgent = (mode === 'click' || mode === 'unload' || mode === true);
        if (!batchUrl || directApiBlocked) {
            // Same-origin WP REST endpoint is not blocked by 3P ad-blockers; beacon is safe on click/unload.
            return dispatchToRestFallback(events, isUrgent);
        }

        var payload = JSON.stringify({ events: events });

        // Always prefer fetch(keepalive: true) over sendBeacon for direct external API calls (including clicks!):
        // fetch(keepalive) survives same-tab navigation AND rejects reliably on ad-blocker/CSP blocks so we can
        // rescue clicks via same-origin WP REST fallback (whereas sendBeacon silently returns true even when blocked).
        if (typeof fetch === 'function') {
            try {
                var p = fetch(batchUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'text/plain;charset=UTF-8' },
                    body: payload,
                    keepalive: true,
                    mode: 'cors'
                });
                if (p && typeof p.then === 'function') {
                    return p.then(function (res) {
                        if (!res || !res.ok) {
                            markDirectApiBlocked();
                            return dispatchToRestFallback(events, isUrgent);
                        }
                        return res.json().then(function (data) {
                            var acc = (data && typeof data.accepted === 'number') ? data.accepted : null;
                            return { delivered: true, accepted: acc };
                        }).catch(function () {
                            return { delivered: true, accepted: null };
                        });
                    }).catch(function () {
                        markDirectApiBlocked();
                        return dispatchToRestFallback(events, isUrgent);
                    });
                }
            } catch (e2) {
                markDirectApiBlocked();
                return dispatchToRestFallback(events, isUrgent);
            }
        }
        if (navigator.sendBeacon) {
            try {
                var fbBlob = new Blob([payload], { type: 'text/plain;charset=UTF-8' });
                if (navigator.sendBeacon(batchUrl, fbBlob)) {
                    return Promise.resolve({ delivered: true, accepted: null });
                }
            } catch (e3) {
                // fallback below
            }
        }
        return dispatchToRestFallback(events, isUrgent);
    }

    function flushViewQueue(mode) {
        if (flushTimer) {
            clearTimeout(flushTimer);
            flushTimer = null;
        }
        if (!viewQueue.length) {
            return;
        }
        var batch = viewQueue.slice(0);
        viewQueue.length = 0;
        var deliveryPromise = dispatchBatch(batch, mode || 'view');
        for (var i = 0; i < batch.length; i++) {
            if (batch[i].event === 'view' && batch[i].slot_id) {
                inFlightViews[batch[i].slot_id] = deliveryPromise;
            }
        }
        deliveryPromise.then(function (res) {
            for (var j = 0; j < batch.length; j++) {
                var sid = batch[j].slot_id;
                if (!sid) continue;
                if (inFlightViews[sid] === deliveryPromise) {
                    delete inFlightViews[sid];
                }
                // If delivery failed completely on both direct API and REST fallback, allow re-measurement instead of locking seen=1 for 7 days.
                if (!res || !res.delivered) {
                    var st = readSlotState(sid);
                    if (st && st.clicked !== 1) {
                        st.seen = 0;
                        writeSlotState(sid, st);
                    }
                }
            }
        });
    }

    function makeEphemeralEid() {
        try {
            if (window.crypto && typeof window.crypto.getRandomValues === 'function') {
                var buf = new Uint8Array(9);
                window.crypto.getRandomValues(buf);
                var out = '';
                for (var i = 0; i < buf.length; i++) {
                    out += ('0' + buf[i].toString(16)).slice(-2);
                }
                return out;
            }
        } catch (eCrypto) {}
        return (Math.random().toString(36).slice(2) + Math.random().toString(36).slice(2)).slice(0, 16);
    }

    function ensureStateEid(st) {
        if (!st) return makeEphemeralEid();
        if (typeof st.eid === 'string' && /^[A-Za-z0-9_-]{6,32}$/.test(st.eid)) {
            return st.eid;
        }
        st.eid = makeEphemeralEid();
        return st.eid;
    }

    function enqueueView(slotId, variant, propensity, eid) {
        if (SKIP_TRACKING || finishedSlots[slotId]) return;
        var evObj = {
            slot_id: slotId,
            variant: variant,
            event: 'view',
            p: propensity
        };
        if (eid) {
            evObj.eid = eid;
        }
        viewQueue.push(evObj);
        if (!flushTimer) {
            flushTimer = setTimeout(function () { flushViewQueue('view'); }, BATCH_DELAY_MS);
        }
    }

    function removeQueuedView(slotId) {
        var removed = false;
        for (var i = viewQueue.length - 1; i >= 0; i--) {
            if (viewQueue[i].slot_id === slotId && viewQueue[i].event === 'view') {
                viewQueue.splice(i, 1);
                removed = true;
            }
        }
        return removed;
    }

    // Flush queued views cleanly before page unload / backgrounding
    window.addEventListener('pagehide', function () { flushViewQueue('unload'); });
    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'hidden') {
            flushViewQueue('unload');
        }
    });

    // -------------------------------------------------------------------------
    // 4. Placeholder Detection, Fair Preload Swap & Fallback Card Discovery
    // -------------------------------------------------------------------------
    function isPlaceholderSrc(src) {
        if (!src) return true;
        var s = String(src).trim().toLowerCase();
        if (!s || s === '#none' || s.charAt(0) === '#') return true;
        if (s.indexOf('data:image/') === 0) return true;
        return false;
    }

    function isImgLoaded(img) {
        if (!img || !img.complete) return false;
        var nw = img.naturalWidth || 0;
        var nh = img.naturalHeight || 0;
        if (nw < 16 || nh < 16) return false;
        var effectiveSrc = img.currentSrc || img.getAttribute('src') || '';
        if (isPlaceholderSrc(effectiveSrc)) return false;
        return true;
    }

    function hasLazyCandidateAttr(img) {
        for (var i = 0; i < LAZY_ATTRS.length; i++) {
            var val = img.getAttribute(LAZY_ATTRS[i]);
            if (val && !isPlaceholderSrc(val)) {
                return true;
            }
        }
        return false;
    }

    function neutralizeLazyLoad(img) {
        var hadJetpack = img.classList && img.classList.contains('jetpack-lazy-image');
        var hadLazySizes = img.classList && img.classList.contains('lazyload');
        for (var i = 0; i < LAZY_ATTRS.length; i++) {
            if (img.hasAttribute(LAZY_ATTRS[i])) {
                img.removeAttribute(LAZY_ATTRS[i]);
            }
        }
        if (img.classList) {
            for (var j = 0; j < LAZY_CLASSES.length; j++) {
                img.classList.remove(LAZY_CLASSES[j]);
            }
            if (hadJetpack) {
                img.classList.add('jetpack-lazy-image--handled');
                img.setAttribute('data-lazy-loaded', '1');
            }
            if (hadLazySizes) {
                img.classList.add('lazyloaded');
            }
        }
    }

    function isSafeSrcset(srcset) {
        if (typeof srcset !== 'string') return false;
        var parts = srcset.split(',');
        var validCount = 0;
        for (var i = 0; i < parts.length; i++) {
            var seg = parts[i].trim();
            if (!seg) continue;
            var urlPart = seg.split(/\s+/)[0];
            if (!isSafeImageUrl(urlPart)) return false;
            validCount++;
        }
        return validCount > 0;
    }

    function syncPictureSourcesForV2(img, sources) {
        var pic = img.closest ? img.closest('picture') : null;
        if (!pic) return;
        var existing = pic.querySelectorAll('source');
        for (var i = 0; i < existing.length; i++) {
            if (existing[i].parentNode) {
                existing[i].parentNode.removeChild(existing[i]);
            }
        }
        if (!sources || !sources.length || typeof document.createElement !== 'function') {
            return;
        }
        for (var j = 0; j < sources.length; j++) {
            var item = sources[j];
            if (!item || typeof item.s !== 'string' || !isSafeSrcset(item.s)) continue;
            var srcEl = document.createElement('source');
            srcEl.setAttribute('srcset', item.s);
            if (typeof item.t === 'string' && /^image\/[a-z0-9.+-]{1,32}$/i.test(item.t)) {
                srcEl.setAttribute('type', item.t);
            }
            if (typeof item.z === 'string' && item.z) {
                srcEl.setAttribute('sizes', item.z);
            }
            if (typeof item.m === 'string' && item.m) {
                srcEl.setAttribute('media', item.m);
            }
            if (pic.insertBefore) {
                pic.insertBefore(srcEl, img);
            }
        }
    }

    function ensureNonStretchedFit(img, prevRect) {
        try {
            var cs = window.getComputedStyle(img);
            if (cs && cs.objectFit === 'fill') {
                img.style.objectFit = 'cover';
            }
            // A3: Preserve existing card box aspect ratio on v2 swap to prevent CLS (height jump)
            if (
                prevRect &&
                prevRect.width >= MIN_CARD_WIDTH &&
                prevRect.height >= MIN_CARD_HEIGHT &&
                img.style &&
                !img.style.aspectRatio
            ) {
                img.style.aspectRatio = Math.round(prevRect.width) + ' / ' + Math.round(prevRect.height);
                if (!img.style.objectFit) {
                    img.style.objectFit = 'cover';
                }
            }
        } catch (e) {
            // ignore
        }
    }

    function markImgReady(img, variant, onReady) {
        img.setAttribute('data-clickably-variant', variant);
        img.setAttribute('data-clickably-ready', '1');
        if (typeof onReady === 'function') {
            onReady();
        }
    }

    var PRELOAD_TIMEOUT_MS = 3200;
    var preloadIO = null;
    var preloadEntries = [];

    function startV1LoadGuard(img, onReady) {
        if (img.getAttribute('data-clickably-v1-guard') === '1') {
            return;
        }
        img.setAttribute('data-clickably-v1-guard', '1');
        if (isImgLoaded(img)) {
            markImgReady(img, 'v1', onReady);
            return;
        }
        var settled = false;
        var timeoutId = null;

        function cleanup() {
            if (timeoutId) {
                clearTimeout(timeoutId);
                timeoutId = null;
            }
            img.removeEventListener('load', onV1Load);
            img.removeEventListener('error', onV1Fail);
        }

        function onV1Load() {
            if (settled) return;
            if (isImgLoaded(img)) {
                settled = true;
                cleanup();
                markImgReady(img, 'v1', onReady);
            }
        }

        function onV1Fail() {
            if (settled) return;
            settled = true;
            cleanup();
            // Symmetric with v2 timeout/failure: keep v1 visible via CSS, exclude timed-out/broken load from telemetry
            img.setAttribute('data-clickably-variant', 'v1-timeout');
        }

        timeoutId = setTimeout(function () {
            if (!settled && isImgLoaded(img)) {
                onV1Load();
                return;
            }
            onV1Fail();
        }, PRELOAD_TIMEOUT_MS);

        img.addEventListener('load', onV1Load);
        img.addEventListener('error', onV1Fail);

        // Cached-image / dropped-load-event guards (mirrors v2 80ms + 250ms checks)
        var checkCachedV1 = function () {
            if (!settled && img.getAttribute('data-clickably-ready') !== '1' && isImgLoaded(img)) {
                onV1Load();
            }
        };
        setTimeout(checkCachedV1, 80);
        setTimeout(checkCachedV1, 250);
    }

    function isSafeImageUrl(url) {
        if (typeof url !== 'string') return false;
        var s = url.trim();
        if (!s || s.length > 2048 || /[\x00-\x1f\x7f\\]/.test(s)) return false;
        if (s.charAt(0) === '/' && s.charAt(1) !== '/') return true;
        try {
            var u = new URL(s, window.location.origin);
            return u.protocol === 'https:' || u.protocol === 'http:';
        } catch (e) {
            return false;
        }
    }

    function parseV2SourcesAttr(raw) {
        if (!raw || typeof raw !== 'string') return [];
        try {
            var parsed = JSON.parse(raw);
            return Array.isArray(parsed) ? parsed : [];
        } catch (e) {
            return [];
        }
    }

    function getImgVariantMedia(img, variant, fallbackMedia) {
        if (variant === 'v2' && img && typeof img.getAttribute === 'function') {
            var exactUrl = img.getAttribute('data-clickably-v2-src') || '';
            if (exactUrl && isSafeImageUrl(exactUrl)) {
                var attrSources = parseV2SourcesAttr(img.getAttribute('data-clickably-v2-sources'));
                var fbSources = (fallbackMedia && Array.isArray(fallbackMedia.sources)) ? fallbackMedia.sources : [];
                return {
                    url: exactUrl,
                    srcset: img.getAttribute('data-clickably-v2-srcset') || '',
                    sizes: img.getAttribute('data-clickably-v2-sizes') || img.getAttribute('sizes') || '',
                    sources: attrSources.length ? attrSources : fbSources
                };
            }
        }
        return fallbackMedia;
    }

    function runPreloadEntry(targetImg) {
        for (var i = preloadEntries.length - 1; i >= 0; i--) {
            if (preloadEntries[i].img === targetImg) {
                var job = preloadEntries.splice(i, 1)[0];
                if (preloadIO) {
                    try { preloadIO.unobserve(targetImg); } catch (eUn) {}
                }
                if (job.eagerV1) {
                    if (job.img.hasAttribute && job.img.hasAttribute('loading')) {
                        job.img.removeAttribute('loading');
                    }
                    startV1LoadGuard(job.img, job.onReady);
                } else {
                    preloadAndSwapImg(job.img, job.variant, job.media, job.onReady, false);
                }
                return;
            }
        }
    }

    function ensurePreloadObserver() {
        if (preloadIO || !('IntersectionObserver' in window)) {
            return preloadIO;
        }
        preloadIO = new IntersectionObserver(function (entries) {
            for (var i = 0; i < entries.length; i++) {
                if (entries[i].isIntersecting) {
                    runPreloadEntry(entries[i].target);
                }
            }
        }, { rootMargin: '600px 0px', threshold: 0 });
        return preloadIO;
    }

    function preloadAndSwapImg(img, variant, media, onReady, highPriority) {
        if (!media || !media.url || !isSafeImageUrl(media.url)) {
            // Missing or unsafe variant URL: reveal original cover visually, never record telemetry
            img.setAttribute('data-clickably-variant', 'v1-fallback');
            return;
        }

        var pre = new Image();
        var prePic = null;
        var settled = false;
        var timeoutId = setTimeout(onFailure, PRELOAD_TIMEOUT_MS);

        function clearStallTimer() {
            if (timeoutId) {
                clearTimeout(timeoutId);
                timeoutId = null;
            }
        }

        function onSuccess() {
            if (settled) return;
            settled = true;
            clearStallTimer();
            if ((pre.naturalWidth || 0) < 16 || (pre.naturalHeight || 0) < 16) {
                onFailure();
                return;
            }
            var prevRect = img.getBoundingClientRect ? img.getBoundingClientRect() : null;
            var inLivePic = !!(img.closest && img.closest('picture'));
            syncPictureSourcesForV2(img, media.sources || []);
            neutralizeLazyLoad(img);
            if (img.hasAttribute && img.hasAttribute('loading')) {
                img.removeAttribute('loading');
            }
            // Apply sizes -> srcset -> src in order using exact matching candidate so browser serves from preload cache without a blind second download
            var loadedSrc = (!inLivePic && pre.currentSrc && isSafeImageUrl(pre.currentSrc)) ? pre.currentSrc : media.url;
            if (media.sizes) {
                img.sizes = media.sizes;
            } else {
                img.removeAttribute('sizes');
            }
            if (media.srcset) {
                img.srcset = media.srcset;
            } else {
                img.removeAttribute('srcset');
            }
            img.src = loadedSrc;
            ensureNonStretchedFit(img, prevRect);
            if (isImgLoaded(img)) {
                markImgReady(img, variant, onReady);
            } else {
                img.setAttribute('data-clickably-variant', variant);
                var onLiveLoad = function () {
                    if (isImgLoaded(img)) {
                        img.removeEventListener('load', onLiveLoad);
                        markImgReady(img, variant, onReady);
                    }
                };
                img.addEventListener('load', onLiveLoad);
                // Safari/Chrome cached-srcset guard: mark ready immediately if complete becomes true without re-firing load.
                var checkCachedReady = function () {
                    if (img.getAttribute('data-clickably-ready') !== '1' && isImgLoaded(img)) {
                        img.removeEventListener('load', onLiveLoad);
                        markImgReady(img, variant, onReady);
                    }
                };
                setTimeout(checkCachedReady, 80);
                setTimeout(checkCachedReady, 250);
            }
        }

        function onFailure() {
            if (settled) return;
            settled = true;
            clearStallTimer();
            // Fair-loading rule: never display a broken/stalled v2 or attribute views/clicks to failed v2
            img.setAttribute('data-clickably-variant', 'v1-fallback');
        }

        pre.onload = onSuccess;
        pre.onerror = onFailure;
        if (highPriority) {
            try { pre.fetchPriority = 'high'; } catch (ePrio) {}
        }
        // Native <picture> preload handles AVIF -> WebP -> JPEG fallback cleanly with zero double-downloads and zero unsupported-format errors
        var hasValidSources = false;
        if (media.sources && media.sources.length && typeof document.createElement === 'function') {
            prePic = document.createElement('picture');
            for (var si = 0; si < media.sources.length; si++) {
                var sItem = media.sources[si];
                if (!sItem || typeof sItem.s !== 'string' || !isSafeSrcset(sItem.s)) continue;
                var pSrc = document.createElement('source');
                pSrc.setAttribute('srcset', sItem.s);
                if (typeof sItem.t === 'string' && /^image\/[a-z0-9.+-]{1,32}$/i.test(sItem.t)) {
                    pSrc.setAttribute('type', sItem.t);
                }
                if (typeof sItem.z === 'string' && sItem.z) {
                    pSrc.setAttribute('sizes', sItem.z);
                } else if (media.sizes) {
                    pSrc.setAttribute('sizes', media.sizes);
                }
                if (typeof sItem.m === 'string' && sItem.m) {
                    pSrc.setAttribute('media', sItem.m);
                }
                prePic.appendChild(pSrc);
                hasValidSources = true;
            }
            if (hasValidSources) {
                prePic.appendChild(pre);
            }
        }
        if (media.sizes) {
            pre.sizes = media.sizes;
        }
        if (media.srcset) {
            pre.srcset = media.srcset;
        }
        pre.src = media.url;

        if (pre.complete && pre.naturalWidth >= 16 && pre.naturalHeight >= 16) {
            onSuccess();
        }
    }

    function getLazyV1Media(img) {
        var urlAttrs = ['data-lazy-src', 'data-src', 'data-ll-src', 'data-opt-src', 'data-breeze-src'];
        var srcsetAttrs = ['data-lazy-srcset', 'data-srcset'];
        var sizesAttrs = ['data-lazy-sizes', 'data-sizes'];
        var url = '';
        for (var i = 0; i < urlAttrs.length; i++) {
            var v = img.getAttribute(urlAttrs[i]);
            if (v && !isPlaceholderSrc(v)) {
                url = v;
                break;
            }
        }
        if (!url) return null;
        var srcset = '';
        for (var j = 0; j < srcsetAttrs.length; j++) {
            var sv = img.getAttribute(srcsetAttrs[j]);
            if (sv) { srcset = sv; break; }
        }
        var sizes = '';
        for (var k = 0; k < sizesAttrs.length; k++) {
            var sz = img.getAttribute(sizesAttrs[k]);
            if (sz) { sizes = sz; break; }
        }
        if (!sizes) {
            sizes = img.getAttribute('sizes') || '';
        }
        return { url: url, srcset: srcset, sizes: sizes };
    }

    function scheduleViewportPreload(img, variant, effectiveMedia, onReady) {
        if (!effectiveMedia || !effectiveMedia.url) {
            img.setAttribute('data-clickably-variant', 'v1-fallback');
            return;
        }
        var rect = img.getBoundingClientRect ? img.getBoundingClientRect() : null;
        var vh = window.innerHeight || (document.documentElement && document.documentElement.clientHeight) || 800;
        var isNearViewport = !rect || rect.top < (vh + 600);
        if (isNearViewport || !('IntersectionObserver' in window)) {
            var isAboveFold = !!(rect && rect.top < vh && rect.bottom > 0);
            preloadAndSwapImg(img, variant, effectiveMedia, onReady, isAboveFold);
        } else {
            preloadEntries.push({ img: img, variant: variant, media: effectiveMedia, onReady: onReady });
            ensurePreloadObserver().observe(img);
        }
    }

    function applyVariantToImg(img, variant, media, onReady) {
        if (img.getAttribute('data-clickably-applied') === variant) {
            if (img.getAttribute('data-clickably-ready') === '1' && typeof onReady === 'function') {
                onReady();
            }
            return;
        }
        img.setAttribute('data-clickably-applied', variant);

        var effectiveMedia = getImgVariantMedia(img, variant, media);

        if (variant === 'v1') {
            var rawSrc = img.getAttribute('src') || '';
            var isPlaceholder = isPlaceholderSrc(rawSrc);
            if (isPlaceholder) {
                var lazyV1 = getLazyV1Media(img);
                if (lazyV1) {
                    // Hydrate third-party lazy-load placeholder v1 at the exact same 600px distance as v2 (zero lazy-load asymmetry!)
                    scheduleViewportPreload(img, 'v1', lazyV1, onReady);
                    return;
                }
                if (effectiveMedia && effectiveMedia.url) {
                    // Legacy [clickably_ab] shortcode with empty src=""
                    preloadAndSwapImg(img, 'v1', effectiveMedia, onReady, true);
                    return;
                }
            }
            // Keep theme's exact cropped/WebP/CDN v1 untouched — zero unnecessary re-download
            img.setAttribute('data-clickably-variant', 'v1');
            // Match v2's 600px eager-load window + symmetric 3200ms load timeout so slow networks never skew v1 vs v2
            var v1Rect = img.getBoundingClientRect ? img.getBoundingClientRect() : null;
            var v1Vh = window.innerHeight || (document.documentElement && document.documentElement.clientHeight) || 800;
            if (!v1Rect || v1Rect.top < (v1Vh + 600) || !('IntersectionObserver' in window)) {
                if (img.hasAttribute && img.hasAttribute('loading')) {
                    img.removeAttribute('loading');
                }
                startV1LoadGuard(img, onReady);
            } else {
                if (isImgLoaded(img)) {
                    markImgReady(img, 'v1', onReady);
                } else {
                    preloadEntries.push({ img: img, variant: 'v1', eagerV1: true, onReady: onReady });
                    ensurePreloadObserver().observe(img);
                }
            }
            return;
        }

        // v2: exact theme-sized media + identical 600px viewport-prioritized preload
        scheduleViewportPreload(img, variant, effectiveMedia, onReady);
    }

    function srcMatchesV1Base(src, v1Base) {
        if (!src || !v1Base) return false;
        var cleanUrl = String(src).split('?')[0].split('#')[0];
        var lastSlash = cleanUrl.lastIndexOf('/');
        var filename = lastSlash !== -1 ? cleanUrl.slice(lastSlash + 1) : cleanUrl;
        if (!filename) return false;
        var dot = filename.lastIndexOf('.');
        var stem = dot !== -1 ? filename.slice(0, dot) : filename;
        // Handle double extensions like photo-768x432.jpg.webp and WordPress size / -scaled suffixes
        var normalizedStem = stem
            .replace(/\.(jpe?g|png|gif|webp|avif)$/i, '')
            .replace(/-\d+x\d+$/, '')
            .replace(/-scaled$/, '');
        var normalizedBase = String(v1Base).replace(/-scaled$/, '');
        return normalizedStem !== '' && normalizedStem.toLowerCase() === normalizedBase.toLowerCase();
    }

    function imgBelongsToPostCard(img, slotMeta) {
        if (!slotMeta || (!slotMeta.post_path && !slotMeta.post_url)) {
            return true;
        }
        var targetRef = { postUrl: slotMeta.post_url || '', postPath: slotMeta.post_path || '' };
        var wrap = img.closest ? img.closest('a[href]') : null;
        if (wrap && isPostLink(wrap, targetRef)) {
            return true;
        }
        var cur = img.parentElement;
        for (var d = 0; cur && cur !== document.body && d < 5; d++) {
            if (cur.querySelectorAll) {
                var tagged = cur.querySelectorAll('img[data-clickably-slot]');
                if (tagged.length > 1) break;
                var links = cur.querySelectorAll('a[href]');
                for (var li = 0; li < links.length; li++) {
                    if (isPostLink(links[li], targetRef)) {
                        return true;
                    }
                }
            }
            cur = cur.parentElement;
        }
        return false;
    }

    function discoverUntaggedFallbackCards() {
        var slots = cfg.slots || [];
        if (!slots.length) return;
        var slotMap = cfg.slotMap || {};

        var imgs = document.querySelectorAll('img:not([data-clickably-slot])');
        for (var i = 0; i < imgs.length; i++) {
            var img = imgs[i];
            var inBody = img.closest && img.closest(IN_POST_BODY_SELECTOR);
            var inCardWidget = img.closest && img.closest(CARD_WIDGET_SELECTOR);
            if (inBody && !inCardWidget) {
                continue;
            }
            var src = img.getAttribute('data-src')
                || img.getAttribute('data-lazy-src')
                || img.getAttribute('data-ll-src')
                || img.getAttribute('src')
                || '';
            if (isPlaceholderSrc(src)) {
                src = img.currentSrc || '';
            }

            var isSingPage = parseBool(cfg.isSingular);
            var queriedId = parseInt(cfg.queriedPostId, 10) || 0;
            for (var j = 0; j < slots.length; j++) {
                var s = slots[j];
                if (isSingPage && queriedId > 0 && parseInt(s.post_id, 10) === queriedId && !inCardWidget) {
                    continue;
                }
                var byClass = !!(s.att_id && img.classList && img.classList.contains('wp-image-' + s.att_id));
                var byName = !!(src && !isPlaceholderSrc(src) && srcMatchesV1Base(src, s.v1_base));
                if ((byClass || byName) && imgBelongsToPostCard(img, slotMap[s.slot_id])) {
                    img.setAttribute('data-clickably-slot', s.slot_id);
                    img.setAttribute('data-clickably-post', String(s.post_id));
                    break;
                }
            }
        }
    }

    // -------------------------------------------------------------------------
    // 5. Client-Side p1 Arm Selection + Stale Page-Cache Live Sync
    // -------------------------------------------------------------------------
    function applySyncedSlotsData(remoteSlots) {
        if (!remoteSlots || typeof remoteSlots !== 'object') return;
        var slotMap = cfg.slotMap || {};
        var ids = Object.keys(remoteSlots);
        for (var i = 0; i < ids.length; i++) {
            var sid = ids[i];
            var info = remoteSlots[sid];
            if (!info || typeof info !== 'object') continue;
            if (info.finished || info.status === 'stopped') {
                finishedSlots[sid] = (info.winner === 'v1' || info.winner === 'v2') ? info.winner : 'v1';
                removeQueuedView(sid);
            } else if (slotMap[sid] && typeof info.p1 === 'number' && isFinite(info.p1)) {
                slotMap[sid].p1 = Math.max(0.05, Math.min(0.95, info.p1));
            }
        }
    }

    function readCachedSlotsSync() {
        try {
            var raw = window.sessionStorage.getItem(SLOTS_SYNC_KEY);
            if (!raw) return null;
            var parsed = JSON.parse(raw);
            if (parsed && parsed.exp && parsed.exp > Date.now() && parsed.slots) {
                return parsed.slots;
            }
            window.sessionStorage.removeItem(SLOTS_SYNC_KEY);
        } catch (e) {
            // ignore
        }
        return null;
    }

    function refreshStalePageCacheSlots() {
        if (SKIP_TRACKING || !cfg.slotsUrl || typeof fetch !== 'function') {
            return null;
        }
        var cached = readCachedSlotsSync();
        if (cached) {
            applySyncedSlotsData(cached);
            return null;
        }
        var genAt = parseNum(cfg.generatedAt, 0);
        if (genAt <= 0 || ((Date.now() / 1000) - genAt) < STALE_HTML_AGE_SEC) {
            // Freshly rendered HTML (<5 min old): zero extra requests.
            return null;
        }
        try {
            return fetch(cfg.slotsUrl, { method: 'GET', credentials: 'same-origin' })
                .then(function (r) { return (r && r.ok) ? r.json() : null; })
                .then(function (data) {
                    if (!data || !data.slots || typeof data.slots !== 'object') return;
                    applySyncedSlotsData(data.slots);
                    try {
                        window.sessionStorage.setItem(SLOTS_SYNC_KEY, JSON.stringify({
                            slots: data.slots,
                            exp: Date.now() + SLOTS_SYNC_TTL_MS
                        }));
                    } catch (eSave) {
                        // ignore
                    }
                })
                .catch(function () {
                    // ignore
                });
        } catch (eSync) {
            // ignore
            return null;
        }
    }

    function resolveSlot(slotId) {
        var slotMap = cfg.slotMap || {};
        var remoteCfg = slotMap[slotId];

        if (remoteCfg && (remoteCfg.v1 || remoteCfg.v2)) {
            if (finishedSlots[slotId]) {
                var winArm = finishedSlots[slotId];
                return Promise.resolve({
                    slotId: slotId,
                    postId: remoteCfg.post_id || 0,
                    postUrl: remoteCfg.post_url || '',
                    postPath: remoteCfg.post_path || '',
                    variant: winArm,
                    propensity: 1.0,
                    media: winArm === 'v2' ? remoteCfg.v2 : remoteCfg.v1,
                    state: null,
                    skipTelemetry: true
                });
            }
            var state = readSlotState(slotId);
            if (!state) {
                var p1 = typeof remoteCfg.p1 === 'number' ? remoteCfg.p1 : 0.5;
                p1 = Math.max(0.05, Math.min(0.95, p1));
                var chosen = Math.random() < p1 ? 'v1' : 'v2';
                var prop = chosen === 'v1' ? Number(p1.toFixed(2)) : Number((1 - p1).toFixed(2));
                state = {
                    v: chosen,
                    p: prop,
                    seen: 0,
                    clicked: 0,
                    eid: makeEphemeralEid(),
                    exp: Date.now() + TTL_MS
                };
                writeSlotState(slotId, state);
            } else if (!state.eid) {
                state.eid = makeEphemeralEid();
                writeSlotState(slotId, state);
            }
            // Never substitute v1 media when v2 URL is missing — let preloadAndSwapImg reveal v1-fallback with zero telemetry
            var media = state.v === 'v2' ? remoteCfg.v2 : remoteCfg.v1;
            return Promise.resolve({
                slotId: slotId,
                postId: remoteCfg.post_id || 0,
                postUrl: remoteCfg.post_url || '',
                postPath: remoteCfg.post_path || '',
                variant: state.v,
                propensity: typeof state.p === 'number' ? state.p : 0.5,
                media: media,
                state: state
            });
        }

        // Legacy fallback only for standalone [clickably_ab] shortcode not present in slotMap
        if (!cfg.chooseUrl) {
            return Promise.resolve(null);
        }
        var url = cfg.chooseUrl + (cfg.chooseUrl.indexOf('?') === -1 ? '?' : '&') + 'slot_id=' + encodeURIComponent(slotId);
        return fetch(url, { method: 'GET', credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (!data || !data.variant || !data.url) return null;
                var st = readSlotState(slotId) || {
                    v: data.variant,
                    p: typeof data.propensity === 'number' ? data.propensity : 0.5,
                    seen: 0,
                    clicked: 0,
                    exp: Date.now() + TTL_MS
                };
                writeSlotState(slotId, st);
                return {
                    slotId: slotId,
                    variant: st.v,
                    propensity: st.p,
                    media: { url: data.url, srcset: data.srcset || '', sizes: data.sizes || '' },
                    state: st
                };
            })
            .catch(function () { return null; });
    }

    // -------------------------------------------------------------------------
    // 6. 80% + 350ms Dwell Viewability, Real CSS & Occlusion Visibility & Clean Card Click
    // -------------------------------------------------------------------------
    function isElementActuallyVisible(img, container) {
        if (!img || img.isConnected === false) return false;
        var rect = img.getBoundingClientRect ? img.getBoundingClientRect() : null;
        // A4: Ignore tiny sidebar/widget mini-thumbnails (< 120x80) that add empty seen noise
        if (!rect || rect.width < MIN_CARD_WIDTH || rect.height < MIN_CARD_HEIGHT) return false;

        try {
            var el = img;
            var depth = 0;
            while (el && el.nodeType === 1 && depth < 12) {
                var cs = window.getComputedStyle(el);
                if (!cs) break;
                if (cs.display === 'none' || cs.visibility === 'hidden' || cs.visibility === 'collapse') {
                    return false;
                }
                var op = parseFloat(cs.opacity);
                if (!isNaN(op) && op <= 0.1) {
                    return false;
                }
                if (el === document.body) break;
                el = el.parentElement;
                depth++;
            }
        } catch (e) {
            // ignore style access issues
        }

        // Occlusion check: reject cards covered by GDPR cookie walls, modals, or fixed popups
        if (typeof document.elementFromPoint === 'function') {
            try {
                var vh = window.innerHeight || (document.documentElement && document.documentElement.clientHeight) || 0;
                var vw = window.innerWidth || (document.documentElement && document.documentElement.clientWidth) || 0;
                var ix1 = vw > 0 ? Math.max(0, rect.left) : rect.left;
                var iy1 = vh > 0 ? Math.max(0, rect.top) : rect.top;
                var ix2 = vw > 0 ? Math.min(vw, rect.right) : rect.right;
                var iy2 = vh > 0 ? Math.min(vh, rect.bottom) : rect.bottom;
                if (ix2 > ix1 && iy2 > iy1) {
                    var cx = ix1 + (ix2 - ix1) * 0.5;
                    var cy = iy1 + (iy2 - iy1) * 0.5;
                    var hit = document.elementFromPoint(cx, cy);
                    if (hit && hit.nodeType === 1) {
                        var safeContainer = (container && container !== document.body && container !== document.documentElement) ? container : null;
                        var isOwnOrInsideCard = (
                            hit === img ||
                            (typeof img.contains === 'function' && img.contains(hit)) ||
                            (typeof hit.contains === 'function' && hit.contains(img)) ||
                            (safeContainer && typeof safeContainer.contains === 'function' && safeContainer.contains(hit)) ||
                            (safeContainer && typeof hit.contains === 'function' && hit.contains(safeContainer))
                        );
                        if (!isOwnOrInsideCard) {
                            return false;
                        }
                    }
                }
            } catch (eOcc) {
                // ignore hit-test errors in restricted environments
            }
        }
        return true;
    }

    function isRectMeetingViewportThreshold(img) {
        if (!img || !img.getBoundingClientRect) return true;
        var rect = img.getBoundingClientRect();
        if (!rect || rect.width <= 0 || rect.height <= 0) return false;
        var vh = window.innerHeight || (document.documentElement && document.documentElement.clientHeight) || 0;
        var vw = window.innerWidth || (document.documentElement && document.documentElement.clientWidth) || 0;
        if (vh <= 0 || vw <= 0) return true;

        var ix1 = Math.max(0, rect.left);
        var iy1 = Math.max(0, rect.top);
        var ix2 = Math.min(vw, rect.right);
        var iy2 = Math.min(vh, rect.bottom);
        var iw = Math.max(0, ix2 - ix1);
        var ih = Math.max(0, iy2 - iy1);
        if (iw <= 0 || ih <= 0) return false;

        var ratio = (iw * ih) / (rect.width * rect.height);
        if (ratio >= VIEW_THRESHOLD) return true;
        if (rect.height > vh && ih >= vh * VIEW_THRESHOLD && (iw / rect.width) >= 0.5) return true;
        if (rect.width > vw && iw >= vw * VIEW_THRESHOLD && (ih / rect.height) >= 0.5) return true;
        return false;
    }

    function meetsVisibilityThreshold(entry) {
        if (!entry || !entry.isIntersecting) return false;
        if (entry.intersectionRatio >= VIEW_THRESHOLD) return true;
        var rect = entry.boundingClientRect;
        var iRect = entry.intersectionRect;
        if (!rect || !iRect) return false;
        // Edge case: giant cover taller than mobile viewport or wider than horizontal carousel viewport
        var vh = window.innerHeight || document.documentElement.clientHeight || 0;
        if (vh > 0 && rect.height > vh && iRect.height >= vh * VIEW_THRESHOLD) {
            return true;
        }
        var vw = window.innerWidth || document.documentElement.clientWidth || 0;
        if (vw > 0 && rect.width > vw && iRect.width >= vw * VIEW_THRESHOLD) {
            return true;
        }
        return false;
    }

    function normalizeHost(host) {
        if (!host) return '';
        var h = String(host).trim().toLowerCase().replace(/\.$/, '');
        if (h.indexOf('www.') === 0 && h.length > 4) {
            h = h.slice(4);
        }
        return h;
    }

    function normalizePath(p) {
        if (!p) return '/';
        var clean = String(p);
        try {
            clean = decodeURIComponent(clean);
        } catch (e) {
            // keep raw path if malformed encoding
        }
        clean = clean.replace(/\/+$/, '');
        return clean === '' ? '/' : clean.toLowerCase();
    }

    function isPostLink(anchor, resolved) {
        if (!anchor) return false;
        var rawHref = anchor.getAttribute('href') || '';
        if (!rawHref || rawHref.charAt(0) === '#') {
            return false;
        }
        var lowerHref = rawHref.toLowerCase();
        if (lowerHref.indexOf('mailto:') === 0 || lowerHref.indexOf('tel:') === 0 || lowerHref.indexOf('javascript:') === 0) {
            return false;
        }

        // Legacy standalone shortcode without post metadata: allow link
        if (!resolved.postPath && !resolved.postUrl) {
            return true;
        }

        try {
            var linkUrl = new URL(rawHref, window.location.origin);
            // Ignore external share buttons (Twitter/Facebook/etc.), allowing www vs non-www match
            if (normalizeHost(linkUrl.hostname) !== normalizeHost(window.location.hostname)) {
                return false;
            }
            // Ignore comment jump links (#comments, #respond)
            var hash = (linkUrl.hash || '').toLowerCase();
            if (hash === '#comments' || hash === '#respond') {
                return false;
            }
            // Plain WordPress permalinks (?p=123, ?page_id=123, or custom post type / WooCommerce ?product=slug)
            if (resolved.postUrl) {
                var targetUrl = new URL(resolved.postUrl, window.location.origin);
                var targetP = targetUrl.searchParams.get('p');
                if (targetP) {
                    return linkUrl.searchParams.get('p') === targetP;
                }
                var targetPageId = targetUrl.searchParams.get('page_id');
                if (targetPageId) {
                    return linkUrl.searchParams.get('page_id') === targetPageId;
                }
                if (normalizePath(targetUrl.pathname) === '/' && targetUrl.search && targetUrl.searchParams) {
                    var hasQueryKey = false;
                    var allQueryMatch = true;
                    targetUrl.searchParams.forEach(function (val, key) {
                        hasQueryKey = true;
                        if (linkUrl.searchParams.get(key) !== val) {
                            allQueryMatch = false;
                        }
                    });
                    if (hasQueryKey) {
                        return normalizePath(linkUrl.pathname) === '/' && allQueryMatch;
                    }
                }
            }
            // Standard pretty permalinks: decoded normalized path match (blocks /author/, /category/, /tag/)
            return normalizePath(linkUrl.pathname) === normalizePath(resolved.postPath);
        } catch (e) {
            return false;
        }
    }

    function findCardContainerForSlot(el, slotId, resolved) {
        function nodeHasOtherSlot(node) {
            if (!node || !node.querySelectorAll) return false;
            var slotImgs = node.querySelectorAll('img[data-clickably-slot]');
            for (var si = 0; si < slotImgs.length; si++) {
                if (slotImgs[si].getAttribute('data-clickably-slot') !== slotId) {
                    return true;
                }
            }
            return false;
        }

        function nodeHasSiblingPostLink(node, wrapLink) {
            if (!node || !node.querySelectorAll) return false;
            var links = node.querySelectorAll('a[href]');
            for (var li = 0; li < links.length; li++) {
                if (links[li] !== wrapLink && isPostLink(links[li], resolved)) {
                    return true;
                }
            }
            return false;
        }

        var wrapLink = el.closest ? el.closest('a[href]') : null;
        var bestSemantic = null;
        var bestStructural = null;
        var cur = el.parentElement;

        for (var depth = 0; cur && cur !== document.body && depth < 12; depth++) {
            if (nodeHasOtherSlot(cur)) {
                break;
            }
            var isSemantic = !!(el.closest && cur.closest && cur.closest(CARD_CONTAINER_SELECTOR) === cur);
            var hasSiblingLink = nodeHasSiblingPostLink(cur, wrapLink);

            if (isSemantic) {
                bestSemantic = cur;
                if (hasSiblingLink) {
                    return cur;
                }
            } else if (!bestStructural && depth < 8 && hasSiblingLink) {
                bestStructural = cur;
            }
            cur = cur.parentElement;
        }

        return bestStructural || bestSemantic || wrapLink || el.parentElement || el;
    }

    function isMeasurableCardTarget(container, img, resolved) {
        // 1. Legacy standalone [clickably_ab] shortcode without post metadata
        if (!resolved.postPath && !resolved.postUrl) {
            return true;
        }
        // 2. Singular post's own top featured image when cards_only mode is disabled
        var isSingPage = parseBool(cfg.isSingular);
        var queriedId = parseInt(cfg.queriedPostId, 10) || 0;
        var inCardWidget = !!(img.closest && img.closest(CARD_WIDGET_SELECTOR));
        if (isSingPage && queriedId > 0 && parseInt(resolved.postId, 10) === queriedId && !inCardWidget) {
            return true;
        }
        // 3. Wrapping link or any link inside card container navigates to THIS post
        var wrapLink = img.closest ? img.closest('a[href]') : null;
        if (wrapLink && isPostLink(wrapLink, resolved)) {
            return true;
        }
        var hasAnyAnchor = false;
        if (container) {
            if (container.tagName === 'A' && isPostLink(container, resolved)) {
                return true;
            }
            if (container.querySelectorAll) {
                var links = container.querySelectorAll('a[href]');
                hasAnyAnchor = links.length > 0;
                for (var i = 0; i < links.length; i++) {
                    if (isPostLink(links[i], resolved)) {
                        return true;
                    }
                }
            }
            var cRole = container.getAttribute ? (container.getAttribute('role') || '') : '';
            if (cRole === 'button' || cRole === 'link') {
                return true;
            }
        }
        if (img.getAttribute && img.getAttribute('role') === 'button') {
            return true;
        }
        // 4. JS-driven clickable card with no <a> tags at all (do NOT match if card has <a> tags pointing to a different post!)
        if (!hasAnyAnchor && !wrapLink) {
            try {
                var curStyle = window.getComputedStyle(img);
                if (curStyle && curStyle.cursor === 'pointer') {
                    return true;
                }
            } catch (eCur) {}
        }
        return false;
    }

    function bindViewAndClick(img, resolved, container) {
        if (SKIP_TRACKING) return null;
        if (img.getAttribute('data-clickably-bound') === '1') {
            return null;
        }
        img.setAttribute('data-clickably-bound', '1');

        var slotId = resolved.slotId;
        var variant = resolved.variant;
        var propensity = resolved.propensity;
        var inViewport80 = false;
        var io = null;
        var dwellTimer = null;
        var visRetryCount = 0;
        var onVisChange = null;

        function cancelDwell() {
            if (dwellTimer) {
                clearTimeout(dwellTimer);
                dwellTimer = null;
            }
        }

        function cleanupObservers() {
            cancelDwell();
            if (io) {
                io.disconnect();
                io = null;
            }
            if (onVisChange) {
                document.removeEventListener('visibilitychange', onVisChange);
                document.removeEventListener('prerenderingchange', onVisChange);
                onVisChange = null;
            }
        }

        function isReadyToMeasure() {
            if (img.getAttribute('data-clickably-ready') === '1' && isImgLoaded(img)) {
                return true;
            }
            // Symmetric self-heal for both v1 and v2 when image finished decoding from cache without re-firing load
            var curVar = img.getAttribute('data-clickably-variant');
            if ((curVar === 'v1' || curVar === 'v2') && isImgLoaded(img)) {
                img.setAttribute('data-clickably-ready', '1');
                return true;
            }
            return false;
        }

        var VIS_RETRY_DELAYS = [350, 500, 750];

        function commitView() {
            dwellTimer = null;
            if (SKIP_TRACKING || finishedSlots[slotId] || isAutomatedBrowser()) {
                if (!finishedSlots[slotId]) {
                    SKIP_TRACKING = true;
                }
                cleanupObservers();
                return;
            }
            var st = readSlotState(slotId) || resolved.state;
            if (st.seen === 1) {
                cleanupObservers();
                return;
            }
            if (!inViewport80 || !isPageVisible() || !isReadyToMeasure() || !isRectMeetingViewportThreshold(img)) {
                return;
            }
            if (!isElementActuallyVisible(img, container)) {
                // Progressive backoff retries for theme/builder entrance fade animations or dismissed popups (up to ~1.7s)
                if (visRetryCount < VIS_RETRY_DELAYS.length) {
                    var delayMs = VIS_RETRY_DELAYS[visRetryCount];
                    visRetryCount++;
                    dwellTimer = setTimeout(commitView, delayMs);
                }
                return;
            }
            var evEid = ensureStateEid(st);
            st.seen = 1;
            writeSlotState(slotId, st);
            enqueueView(slotId, variant, propensity, evEid);
            cleanupObservers();
        }

        function scheduleOrCancelView() {
            var st = readSlotState(slotId) || resolved.state;
            if (st.seen === 1) {
                cleanupObservers();
                return;
            }
            if (inViewport80 && isPageVisible() && isReadyToMeasure()) {
                if (!dwellTimer) {
                    visRetryCount = 0;
                    if (VIEW_DWELL_MS <= 0) {
                        commitView();
                    } else {
                        dwellTimer = setTimeout(commitView, VIEW_DWELL_MS);
                    }
                }
            } else {
                cancelDwell();
            }
        }

        var currentState = readSlotState(slotId) || resolved.state;
        if (currentState.seen !== 1) {
            onVisChange = function () {
                if (isPageVisible()) {
                    scheduleOrCancelView();
                } else {
                    cancelDwell();
                }
            };
            document.addEventListener('visibilitychange', onVisChange);
            document.addEventListener('prerenderingchange', onVisChange);

            if ('IntersectionObserver' in window) {
                io = new IntersectionObserver(function (entries) {
                    for (var i = 0; i < entries.length; i++) {
                        if (entries[i].isIntersecting) {
                            runPreloadEntry(img);
                        }
                        if (meetsVisibilityThreshold(entries[i])) {
                            inViewport80 = true;
                            scheduleOrCancelView();
                            return;
                        }
                    }
                    inViewport80 = false;
                    cancelDwell();
                }, { threshold: [0, 0.25, 0.5, VIEW_THRESHOLD, 1.0] });
                io.observe(img);
            } else {
                inViewport80 = isRectMeetingViewportThreshold(img);
                if (inViewport80) {
                    scheduleOrCancelView();
                }
            }
        }

        function handleCardClick(ev) {
            if (!ev || ev.isTrusted !== true) {
                return;
            }
            if (typeof ev.button === 'number' && ev.button > 1) {
                return;
            }
            if (SKIP_TRACKING || finishedSlots[slotId] || isAutomatedBrowser()) {
                if (!finishedSlots[slotId]) {
                    SKIP_TRACKING = true;
                }
                return;
            }
            // Fair-loading rule: never attribute a click to a cover that has not loaded & rendered yet or is a tiny sidebar thumbnail
            if (!isReadyToMeasure()) {
                return;
            }
            var clickRect = img.getBoundingClientRect ? img.getBoundingClientRect() : null;
            if (!clickRect || clickRect.width < MIN_CARD_WIDTH || clickRect.height < MIN_CARD_HEIGHT) {
                return;
            }
            var st = readSlotState(slotId) || resolved.state;
            if (st.clicked === 1) {
                return;
            }

            var targetLink = ev.target && ev.target.closest ? ev.target.closest('a[href]') : null;
            var isDirectImg = (ev.target === img);
            var roleTrigger = ev.target && ev.target.closest ? ev.target.closest('[role="button"], [role="link"]') : null;

            var isValidClick = false;
            if (targetLink) {
                // Image link, title link, or Read More link: count ONLY if it navigates to THIS post
                isValidClick = isPostLink(targetLink, resolved);
            } else if (isDirectImg) {
                // Direct click on a JS-driven cover image without <a> wrapper (ignore decorative dead clicks)
                var imgCursor = '';
                try {
                    imgCursor = window.getComputedStyle(img).cursor || '';
                } catch (eCursor) {
                    // ignore
                }
                isValidClick = (imgCursor === 'pointer') || !!roleTrigger || (container.getAttribute('role') === 'button');
            } else if (roleTrigger && (container.getAttribute('role') === 'button' || container.getAttribute('role') === 'link')) {
                // Full-card interactive wrapper (e.g. role="button" / role="link")
                isValidClick = true;
            }

            if (!isValidClick) {
                return;
            }

            var evEid = ensureStateEid(st);
            var immediateEvents = [];
            // Always pull any pending queued view into this atomic batch so view NEVER arrives after click!
            var hadQueuedView = removeQueuedView(slotId);
            var needsViewInBatch = (st.seen !== 1 || hadQueuedView);
            // MRC Early-Click Rule: if user clicked before dwell elapsed OR while view was still queued, send [view, click] together
            if (needsViewInBatch) {
                st.seen = 1;
                immediateEvents.push({
                    slot_id: slotId,
                    variant: variant,
                    event: 'view',
                    p: propensity,
                    eid: evEid
                });
                cleanupObservers();
            }
            st.clicked = 1;
            writeSlotState(slotId, st);

            var clickEvent = {
                slot_id: slotId,
                variant: variant,
                event: 'click',
                p: propensity,
                eid: evEid
            };
            immediateEvents.push(clickEvent);

            var pendingView = !needsViewInBatch ? inFlightViews[slotId] : null;
            var isNewTab = !!(
                ev.ctrlKey ||
                ev.metaKey ||
                ev.shiftKey ||
                ev.button === 1 ||
                (targetLink && targetLink.getAttribute('target') === '_blank')
            );
            function rollbackClickOnFailure(res) {
                if (res && res.delivered) return;
                var cur = readSlotState(slotId);
                if (!cur) return;
                cur.clicked = 0;
                if (needsViewInBatch) {
                    cur.seen = 0;
                }
                writeSlotState(slotId, cur);
            }

            if (pendingView && isNewTab) {
                // Page is not unloading: wait for the in-flight view request to settle before sending click (idempotent via eid).
                pendingView.then(function (viewRes) {
                    if (!viewRes || !viewRes.delivered) {
                        return dispatchBatch([{ slot_id: slotId, variant: variant, event: 'view', p: propensity, eid: evEid }, clickEvent], 'click');
                    }
                    return dispatchBatch([clickEvent], 'click');
                }).then(rollbackClickOnFailure);
            } else if (pendingView) {
                // Same-tab navigation while view is in-flight: send [view, click] atomically with the SAME ephemeral eid.
                // Backend 60s eid dedup guarantees exact 1 view + 1 click regardless of arrival order or unload timing!
                dispatchBatch([
                    { slot_id: slotId, variant: variant, event: 'view', p: propensity, eid: evEid },
                    clickEvent
                ], 'click').then(rollbackClickOnFailure);
            } else {
                dispatchBatch(immediateEvents, 'click').then(rollbackClickOnFailure);
            }
        }

        container.addEventListener('click', handleCardClick, { capture: true });
        container.addEventListener('auxclick', function (ev) {
            if (ev && ev.button === 1) {
                handleCardClick(ev);
            }
        }, { capture: true });

        return scheduleOrCancelView;
    }

    function processDom() {
        discoverUntaggedFallbackCards();

        var imgs = document.querySelectorAll('img[data-clickably-slot]:not([data-clickably-applied])');
        if (!imgs.length) return;

        var bySlot = {};
        for (var i = 0; i < imgs.length; i++) {
            var slotId = imgs[i].getAttribute('data-clickably-slot');
            if (!slotId) continue;
            if (!bySlot[slotId]) bySlot[slotId] = [];
            bySlot[slotId].push(imgs[i]);
        }

        Object.keys(bySlot).forEach(function (slotId) {
            resolveSlot(slotId).then(function (resolved) {
                if (!resolved) return;
                var list = bySlot[slotId];
                for (var k = 0; k < list.length; k++) {
                    var targetImg = list[k];
                    var container = findCardContainerForSlot(targetImg, slotId, resolved);
                    if (!isMeasurableCardTarget(container, targetImg, resolved)) {
                        // Unclickable decorative image or wrong post reusing the same attachment: reveal untouched, 0 telemetry
                        targetImg.setAttribute('data-clickably-applied', 'skip');
                        targetImg.setAttribute('data-clickably-variant', 'v1-fallback');
                        continue;
                    }
                    var triggerCheck = resolved.skipTelemetry ? null : bindViewAndClick(targetImg, resolved, container);
                    applyVariantToImg(targetImg, resolved.variant, resolved.media, triggerCheck);
                }
            });
        });
    }

    var mutationTimer = null;
    function startDynamicCardObserver() {
        if (!('MutationObserver' in window) || !document.body) return;
        try {
            var mo = new MutationObserver(function (mutations) {
                var hasAddedElements = false;
                for (var i = 0; i < mutations.length; i++) {
                    if (mutations[i].addedNodes && mutations[i].addedNodes.length > 0) {
                        for (var j = 0; j < mutations[i].addedNodes.length; j++) {
                            if (mutations[i].addedNodes[j].nodeType === 1) {
                                hasAddedElements = true;
                                break;
                            }
                        }
                    }
                    if (hasAddedElements) break;
                }
                if (!hasAddedElements) return;
                if (mutationTimer) clearTimeout(mutationTimer);
                mutationTimer = setTimeout(processDom, 120);
            });
            mo.observe(document.body, { childList: true, subtree: true });
        } catch (e) {
            // ignore
        }
    }

    function init() {
        cleanupExpiredStorage();
        var syncPromise = refreshStalePageCacheSlots();
        if (syncPromise && typeof syncPromise.then === 'function') {
            var started = false;
            var startNow = function () {
                if (started) return;
                started = true;
                processDom();
                startDynamicCardObserver();
            };
            var syncTimer = setTimeout(startNow, 350);
            syncPromise.then(function () {
                clearTimeout(syncTimer);
                startNow();
            });
        } else {
            processDom();
            startDynamicCardObserver();
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
