(function (wp) {
    'use strict';

    if (!wp || !wp.hooks || !wp.element || !wp.components || !wp.data) {
        return;
    }

    var el = wp.element.createElement;
    var Fragment = wp.element.Fragment;
    var createPortal = wp.element.createPortal;
    var useState = wp.element.useState;
    var useEffect = wp.element.useEffect;
    var useMemo = wp.element.useMemo;
    var addFilter = wp.hooks.addFilter;
    var useSelect = wp.data.useSelect;
    var useDispatch = wp.data.useDispatch;
    var Spinner = wp.components.Spinner;

    var cfg = window.ClickablyEditor || {};
    var SPLIT_CHOICES = [66, 67, 68, 69, 70];

    function ajaxPost(payload) {
        var body = new URLSearchParams();
        Object.keys(payload).forEach(function (k) {
            var val = payload[k];
            if (Array.isArray(val)) {
                val.forEach(function (v) { body.append(k + '[]', v); });
            } else {
                body.append(k, val);
            }
        });
        return fetch(cfg.ajaxUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
            body: body.toString()
        }).then(function (r) { return r.json(); });
    }

    function ClickablyRankerWorkspace(props) {
        var isOpen = props.isOpen;
        var onClose = props.onClose;
        var postId = props.postId || 0;
        var picked = props.picked;
        var setPicked = props.setPicked;
        var ranked = props.ranked;
        var setRanked = props.setRanked;
        var activeSlot = props.activeSlot;
        var duelUrls = props.duelUrls;
        var busy = props.busy;
        var msg = props.msg;
        var err = props.err;
        var onRunRank = props.onRunRank;
        var onPromote = props.onPromote;
        var onStartMab = props.onStartMab;
        var onStopMab = props.onStopMab;

        var tabState = useState((ranked || activeSlot) ? 'rank' : 'select');
        var tab = tabState[0];
        var setTab = tabState[1];

        var itemsState = useState([]);
        var items = itemsState[0];
        var setItems = itemsState[1];

        var loadingState = useState(false);
        var loading = loadingState[0];
        var setLoading = loadingState[1];

        var uploadingState = useState(false);
        var uploading = uploadingState[0];
        var setUploading = uploadingState[1];

        var searchState = useState('');
        var search = searchState[0];
        var setSearch = searchState[1];

        var localErrState = useState('');
        var localErr = localErrState[0];
        var setLocalErr = localErrState[1];

        function loadMedia(query) {
            setLoading(true);
            setLocalErr('');
            ajaxPost({
                action: 'clickably_list_media',
                nonce: cfg.nonce,
                search: query || ''
            }).then(function (res) {
                setLoading(false);
                if (res && res.success && res.data && Array.isArray(res.data.items)) {
                    setItems(res.data.items);
                } else {
                    setLocalErr('Could not load Media Library.');
                }
            }).catch(function () {
                setLoading(false);
                setLocalErr('Connection error while loading media.');
            });
        }

        useEffect(function () {
            if (!isOpen) return;
            setTab((ranked || activeSlot) ? 'rank' : 'select');
            loadMedia('');
        }, [isOpen]);

        useEffect(function () {
            if (!isOpen) return;
            function onKey(e) {
                if (e.key === 'Escape') onClose();
            }
            window.addEventListener('keydown', onKey);
            return function () { window.removeEventListener('keydown', onKey); };
        }, [isOpen]);

        if (!isOpen) {
            return null;
        }

        function toggleItem(item) {
            setLocalErr('');
            var exists = picked.some(function (s) { return s.id === item.id; });
            if (exists) {
                setPicked(picked.filter(function (s) { return s.id !== item.id; }));
                setRanked(null);
                return;
            }
            if (picked.length >= 10) {
                setLocalErr('Maximum 10 candidate covers allowed.');
                return;
            }
            setPicked(picked.concat([item]));
            setRanked(null);
        }

        function handleFileUpload(ev) {
            var files = ev.target.files;
            if (!files || !files.length) return;
            var allowedTypes = { 'image/jpeg': true, 'image/png': true, 'image/webp': true, 'image/gif': true };
            var maxBytes = 15 * 1024 * 1024;
            var slice = Array.prototype.slice.call(files, 0, Math.max(1, 10 - picked.length));
            var validFiles = [];
            for (var fi = 0; fi < slice.length; fi++) {
                var f = slice[fi];
                if (f.type && !allowedTypes[f.type]) {
                    setLocalErr('Only JPEG, PNG, WebP, and GIF images are supported.');
                    ev.target.value = '';
                    return;
                }
                if (typeof f.size === 'number' && f.size > maxBytes) {
                    setLocalErr('Image exceeds the 15 MB size limit.');
                    ev.target.value = '';
                    return;
                }
                validFiles.push(f);
            }
            if (!validFiles.length) return;
            setUploading(true);
            setLocalErr('');

            var uploads = validFiles.map(function (file) {
                var fd = new FormData();
                fd.append('action', 'clickably_upload_media');
                fd.append('nonce', cfg.nonce);
                fd.append('post_id', String(postId));
                fd.append('file', file);
                return fetch(cfg.ajaxUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    body: fd
                }).then(function (r) { return r.json(); });
            });

            Promise.all(uploads).then(function (results) {
                setUploading(false);
                var added = [];
                results.forEach(function (res) {
                    if (res && res.success && res.data && res.data.id) {
                        added.push(res.data);
                    }
                });
                if (added.length > 0) {
                    setItems(added.concat(items));
                    setPicked(picked.concat(added).slice(0, 10));
                    setRanked(null);
                    setTab('select');
                } else {
                    setLocalErr('Upload failed.');
                }
            }).catch(function () {
                setUploading(false);
                setLocalErr('Upload connection error.');
            });
            ev.target.value = '';
        }

        function triggerRank() {
            onRunRank(function (ok) {
                if (ok) {
                    setTab('rank');
                }
            });
        }

        function triggerApply() {
            onStartMab(function (ok) {
                if (ok) {
                    setTab('rank');
                }
            });
        }

        var f1Obj = (ranked && ranked.finalists && ranked.finalists[0]) ? picked[ranked.finalists[0].original_index] : null;
        var f2Obj = (ranked && ranked.finalists && ranked.finalists[1]) ? picked[ranked.finalists[1].original_index] : null;
        var finAOrig = (ranked && ranked.finalists && ranked.finalists[0]) ? ranked.finalists[0].original_index : -1;
        var finBOrig = (ranked && ranked.finalists && ranked.finalists[1]) ? ranked.finalists[1].original_index : -1;
        var otherRanked = (ranked && ranked.ranked) ? ranked.ranked.filter(function (r) {
            return r.original_index !== finAOrig && r.original_index !== finBOrig;
        }) : [];
        var displayErr = localErr || err;

        var cover1Url = f1Obj ? (f1Obj.preview || f1Obj.thumb || f1Obj.url) : duelUrls.v1;
        var cover2Url = f2Obj ? (f2Obj.preview || f2Obj.thumb || f2Obj.url) : duelUrls.v2;
        var cover1Title = f1Obj ? (f1Obj.title || ('ID #' + f1Obj.id)) : 'Active Cover 1';
        var cover2Title = f2Obj ? (f2Obj.title || ('ID #' + f2Obj.id)) : 'Active Cover 2';

        var modalNode = el(
            'div',
            {
                className: 'clb-ed-overlay',
                onClick: function (e) {
                    if (e.target === e.currentTarget) onClose();
                }
            },
            el(
                'div',
                { className: 'clb-ed-shell' },
                // Close button only (no Gutenberg/Clickably breadcrumb, no Standby)
                el(
                    'div',
                    { className: 'clb-ed-auth-row' },
                    el('button', { type: 'button', className: 'clb-ed-close', onClick: onClose }, '× CLOSE')
                ),
                // Main device frame
                el(
                    'div',
                    { className: 'clb-ed-device' },
                    // 2-tab pipeline header (no 01/02, no STANDBY)
                    el(
                        'nav',
                        { className: 'clb-ed-pipe' },
                        el(
                            'button',
                            {
                                type: 'button',
                                className: 'clb-ed-step' + (tab === 'select' ? ' active' : ''),
                                onClick: function () { setTab('select'); }
                            },
                            el('div', { style: { fontSize: '13.5px' } }, 'Select Covers'),
                            el('span', { className: 'clb-ed-badge' }, picked.length + ' / 10')
                        ),
                        el(
                            'button',
                            {
                                type: 'button',
                                className: 'clb-ed-step' + (tab === 'rank' ? ' active' : ''),
                                onClick: function () { setTab('rank'); }
                            },
                            el('div', { style: { fontSize: '13.5px' } }, 'Rank & Apply'),
                            activeSlot
                                ? el('span', { className: 'clb-ed-badge', style: { background: '#16A34A', color: '#FFFFFF' } }, 'ACTIVE')
                                : (ranked ? el('span', { className: 'clb-ed-badge' }, 'READY') : null)
                        )
                    ),
                    // Status / Error / Busy banner
                    busy ? el(
                        'div',
                        { className: 'clb-ed-banner info' },
                        el('span', { style: { display: 'inline-flex', alignItems: 'center', gap: '8px', fontFamily: 'monospace' } }, el(Spinner, null), msg || 'Working...')
                    ) : null,
                    (!busy && displayErr) ? el(
                        'div',
                        { className: 'clb-ed-banner err' },
                        el('span', null, displayErr)
                    ) : null,
                    (!busy && !displayErr && msg) ? el(
                        'div',
                        { className: 'clb-ed-banner ok' },
                        el('span', null, msg)
                    ) : null,

                    // TAB 1: SELECT COVERS
                    tab === 'select' ? el(
                        'div',
                        { className: 'clb-ed-panel' },
                        el(
                            'div',
                            { className: 'clb-ed-toolbar' },
                            el('div', null,
                                el('div', { className: 'clb-ed-title' }, 'Candidate Cover Pool'),
                                el('div', { className: 'clb-ed-sub' }, 'SINGLE-CLICK TO SELECT 2 TO 10 COVERS')
                            ),
                            el(
                                'div',
                                { style: { display: 'flex', alignItems: 'center', gap: '8px', flexWrap: 'wrap' } },
                                el('input', {
                                    type: 'text',
                                    className: 'clb-ed-input',
                                    value: search,
                                    placeholder: 'Search Media Library...',
                                    onChange: function (e) { setSearch(e.target.value); },
                                    onKeyDown: function (e) { if (e.key === 'Enter') loadMedia(search); }
                                }),
                                el('button', { type: 'button', className: 'clb-ed-btn-sec', onClick: function () { loadMedia(search); } }, 'Search'),
                                el(
                                    'label',
                                    { className: 'clb-ed-btn', style: { cursor: uploading ? 'wait' : 'pointer' } },
                                    uploading ? 'Uploading...' : '+ Upload Images',
                                    el('input', {
                                        type: 'file',
                                        accept: 'image/jpeg,image/png,image/webp,image/gif',
                                        multiple: true,
                                        disabled: uploading,
                                        onChange: handleFileUpload,
                                        style: { display: 'none' }
                                    })
                                )
                            )
                        ),
                        loading ? el(
                            'div',
                            { style: { padding: '56px 24px', textAlign: 'center', fontFamily: 'monospace', fontSize: '12px', color: '#52525B' } },
                            'LOADING MEDIA LIBRARY...'
                        ) : items.length === 0 ? el(
                            'div',
                            { style: { padding: '56px 24px', textAlign: 'center', fontSize: '13px', color: '#52525B' } },
                            'No images found. Upload images above.'
                        ) : el(
                            'div',
                            { className: 'clb-ed-grid' },
                            items.map(function (item) {
                                var selIdx = -1;
                                for (var i = 0; i < picked.length; i++) {
                                    if (picked[i].id === item.id) { selIdx = i; break; }
                                }
                                var isSel = selIdx !== -1;
                                return el(
                                    'div',
                                    {
                                        key: item.id,
                                        className: 'clb-ed-card' + (isSel ? ' selected' : ''),
                                        onClick: function () { toggleItem(item); }
                                    },
                                    el('div', { className: 'clb-ed-card-img' },
                                        el('img', { src: item.thumb, alt: item.title, loading: 'lazy', decoding: 'async' })
                                    ),
                                    isSel ? el('span', { className: 'clb-ed-card-num' }, '#' + (selIdx + 1)) : null,
                                    el('div', { className: 'clb-ed-card-foot' }, item.title || ('Image #' + item.id))
                                );
                            })
                        )
                    ) : null,

                    // TAB 2: RANK & APPLY (Cover 1 & Cover 2 large + others below + Apply)
                    tab === 'rank' ? el(
                        'div',
                        { className: 'clb-ed-panel' },
                        (ranked && f1Obj && f2Obj) || (activeSlot && cover1Url && cover2Url) ? el(
                            Fragment,
                            null,
                            // Top Large Cover 1 & Cover 2
                            el(
                                'div',
                                { className: 'clb-ed-duel-wrap' },
                                el(
                                    'div',
                                    { style: { display: 'flex', alignItems: 'center', justifyContent: 'space-between', marginBottom: '16px', flexWrap: 'wrap', gap: '10px' } },
                                    el('div', null,
                                        el('div', { className: 'clb-ed-title' }, 'Cover 1 & Cover 2'),
                                        activeSlot ? el('div', { className: 'clb-ed-sub' }, 'ACTIVE ON CARDS • SLOT: ' + activeSlot) : null
                                    ),
                                    el(
                                        'div',
                                        { style: { display: 'flex', alignItems: 'center', gap: '8px' } },
                                        (ranked && f1Obj && f2Obj) ? el('button', {
                                            type: 'button',
                                            className: 'clb-ed-btn',
                                            disabled: busy,
                                            onClick: triggerApply,
                                            style: { padding: '11px 30px', fontSize: '14px', fontWeight: '700', letterSpacing: '0.02em' }
                                        }, 'Apply') : null
                                    )
                                ),
                                el(
                                    'div',
                                    { className: 'clb-ed-duel-grid' },
                                    el(
                                        'div',
                                        { className: 'clb-ed-duel-card fin-a' },
                                        el('div', { className: 'clb-ed-duel-head' },
                                            el('span', null, 'COVER 1'),
                                            el('span', { className: 'clb-ed-pill active' }, '#1')
                                        ),
                                        el('div', { className: 'clb-ed-duel-img' },
                                            el('img', { src: cover1Url, alt: 'Cover 1', decoding: 'async' })
                                        ),
                                        el('div', { style: { padding: '9px 14px 9px 16px', fontFamily: 'monospace', fontSize: '11.5px', color: '#111111', borderTop: '1px solid #E4E4E7' } }, cover1Title)
                                    ),
                                    el('div', { className: 'clb-ed-duel-vs' }, '&'),
                                    el(
                                        'div',
                                        { className: 'clb-ed-duel-card fin-b' },
                                        el('div', { className: 'clb-ed-duel-head' },
                                            el('span', null, 'COVER 2'),
                                            el('span', { className: 'clb-ed-pill running' }, '#2')
                                        ),
                                        el('div', { className: 'clb-ed-duel-img' },
                                            el('img', { src: cover2Url, alt: 'Cover 2', decoding: 'async' })
                                        ),
                                        el('div', { style: { padding: '9px 14px 9px 16px', fontFamily: 'monospace', fontSize: '11.5px', color: '#111111', borderTop: '1px solid #E4E4E7' } }, cover2Title)
                                    )
                                )
                            ),
                            // Other ranked candidates behind/below Cover 1 & Cover 2
                            otherRanked.length > 0 ? el(
                                'div',
                                { className: 'clb-ed-others-wrap' },
                                el('div', { className: 'clb-ed-others-head' }, 'Other Ranked Candidates (' + otherRanked.length + ')'),
                                el(
                                    'div',
                                    { className: 'clb-ed-others-grid' },
                                    otherRanked.map(function (r) {
                                        var obj = picked[r.original_index] || {};
                                        return el(
                                            'div',
                                            { key: r.original_index + '-' + r.rank, className: 'clb-ed-other-card' },
                                            el('div', { className: 'clb-ed-other-img' },
                                                obj.thumb ? el('img', { src: obj.thumb, alt: obj.title || '', loading: 'lazy', decoding: 'async' }) : null,
                                                el('span', { className: 'clb-ed-other-rank' }, '#' + r.rank)
                                            ),
                                            el('div', { className: 'clb-ed-other-body' },
                                                el('div', { className: 'clb-ed-other-title' }, obj.title || r.label || ('Image #' + obj.id)),
                                                el('div', { className: 'clb-ed-other-acts' },
                                                    el('button', { type: 'button', className: 'clb-ed-act-btn', onClick: function () { onPromote(r, 'A'); } }, 'Set Cover 1'),
                                                    el('button', { type: 'button', className: 'clb-ed-act-btn', onClick: function () { onPromote(r, 'B'); } }, 'Set Cover 2')
                                                )
                                            )
                                        );
                                    })
                                )
                            ) : null
                        ) : el(
                            'div',
                            { style: { padding: '48px 24px' } },
                            el(
                                'div',
                                { style: { padding: '32px', textAlign: 'center', background: '#F2F1ED', border: '1px solid #111111' } },
                                el('p', { style: { margin: '0 0 8px', fontSize: '15px', fontWeight: '700' } }, 'No Ranking Results Yet'),
                                el('p', { style: { margin: '0 0 16px', fontSize: '12.5px', color: '#52525B' } },
                                    picked.length >= 2
                                        ? (picked.length + ' candidate covers selected. Click Run to score and pick Cover 1 & Cover 2.')
                                        : 'Select 2 to 10 candidate covers first.'
                                ),
                                picked.length >= 2
                                    ? el('button', { type: 'button', className: 'clb-ed-btn', disabled: busy, onClick: triggerRank }, 'Run Ranker')
                                    : el('button', { type: 'button', className: 'clb-ed-btn', onClick: function () { setTab('select'); } }, '← Select Covers')
                            )
                        )
                    ) : null,

                    // Footer bar (only on Select Covers tab; removed completely on Rank & Apply tab)
                    tab === 'select' ? el(
                        'div',
                        { className: 'clb-ed-footer' },
                        el('span', { style: { fontFamily: 'monospace', fontSize: '11.5px', fontWeight: '600', color: '#52525B' } },
                            picked.length + ' of 10 selected (min 2)'
                        ),
                        el(
                            'div',
                            { style: { display: 'flex', gap: '8px', alignItems: 'center' } },
                            picked.length > 0 ? el('button', {
                                type: 'button',
                                className: 'clb-ed-btn-sec',
                                onClick: function () { setPicked([]); setRanked(null); }
                            }, 'Clear') : null,
                            el('button', {
                                type: 'button',
                                className: 'clb-ed-btn',
                                disabled: picked.length < 2 || busy,
                                onClick: triggerRank
                            }, 'Run (' + picked.length + ') →')
                        )
                    ) : null
                )
            )
        );

        return createPortal(modalNode, document.body);
    }

    function ClickablyFeaturedABPanel(panelProps) {
        var OriginalComponent = panelProps.OriginalComponent;
        var originalProps = panelProps.originalProps;

        var postId = useSelect(function (select) {
            return select('core/editor').getCurrentPostId() || 0;
        }, []);
        var slotId = useSelect(function (select) {
            var meta = select('core/editor').getEditedPostAttribute('meta');
            return (meta && meta._clickably_mab_slot) ? meta._clickably_mab_slot : '';
        }, []);
        var v1Id = useSelect(function (select) {
            var meta = select('core/editor').getEditedPostAttribute('meta');
            return parseInt((meta && meta._clickably_v1_id) || 0, 10);
        }, []);
        var v2Id = useSelect(function (select) {
            var meta = select('core/editor').getEditedPostAttribute('meta');
            return parseInt((meta && meta._clickably_v2_id) || 0, 10);
        }, []);
        var lockedWinner = useSelect(function (select) {
            var meta = select('core/editor').getEditedPostAttribute('meta');
            return (meta && meta._clickably_locked_winner) ? meta._clickably_locked_winner : '';
        }, []);
        var postData = {
            postId: postId,
            slotId: slotId,
            v1Id: v1Id,
            v2Id: v2Id,
            lockedWinner: lockedWinner
        };

        var dispatch = useDispatch('core/editor');
        var editPost = dispatch.editPost;

        var workspaceOpenState = useState(false);
        var workspaceOpen = workspaceOpenState[0];
        var setWorkspaceOpen = workspaceOpenState[1];

        var pickedState = useState([]);
        var picked = pickedState[0];
        var setPicked = pickedState[1];

        var rankedState = useState(null);
        var ranked = rankedState[0];
        var setRanked = rankedState[1];

        var busyState = useState(false);
        var busy = busyState[0];
        var setBusy = busyState[1];

        var msgState = useState('');
        var msg = msgState[0];
        var setMsg = msgState[1];

        var errState = useState('');
        var err = errState[0];
        var setErr = errState[1];

        var activeSlotState = useState(postData.slotId || '');
        var activeSlot = activeSlotState[0];
        var setActiveSlot = activeSlotState[1];

        var pickedWinnerState = useState(postData.lockedWinner || '');
        var pickedWinner = pickedWinnerState[0];
        var setPickedWinner = pickedWinnerState[1];

        var duelUrlsState = useState({ v1: '', v2: '' });
        var duelUrls = duelUrlsState[0];
        var setDuelUrls = duelUrlsState[1];

        var splitPct = useMemo(function () {
            return SPLIT_CHOICES[Math.floor(Math.random() * SPLIT_CHOICES.length)];
        }, [activeSlot, postData.v1Id, postData.v2Id]);

        useEffect(function () {
            if (postData.slotId && postData.slotId !== activeSlot) {
                setActiveSlot(postData.slotId);
            }
        }, [postData.slotId]);

        useEffect(function () {
            if (postData.lockedWinner !== pickedWinner) {
                setPickedWinner(postData.lockedWinner || '');
            }
        }, [postData.lockedWinner]);

        useEffect(function () {
            if (!activeSlot || !postData.v1Id || !postData.v2Id || !wp.media || !wp.media.attachment) {
                return;
            }
            var a1 = wp.media.attachment(postData.v1Id);
            var a2 = wp.media.attachment(postData.v2Id);
            Promise.all([a1.fetch(), a2.fetch()]).then(function () {
                var s1 = a1.get('sizes') || {};
                var s2 = a2.get('sizes') || {};
                var u1 = (s1.large && s1.large.url) || (s1.medium_large && s1.medium_large.url) || (s1.medium && s1.medium.url) || a1.get('url') || '';
                var u2 = (s2.large && s2.large.url) || (s2.medium_large && s2.medium_large.url) || (s2.medium && s2.medium.url) || a2.get('url') || '';
                if (u1 || u2) {
                    setDuelUrls({ v1: u1, v2: u2 });
                }
            }).catch(function () {
                // ignore
            });
        }, [activeSlot, postData.v1Id, postData.v2Id]);

        if (!cfg.connected) {
            return el(
                Fragment,
                null,
                el(
                    'div',
                    { className: 'clb-ed-sidebar' },
                    el('div', { className: 'clb-ed-sb-head', onClick: function () { window.location.href = cfg.settingsUrl; } },
                        el('span', { className: 'clb-ed-sb-title' },
                            cfg.logoUrl ? el('img', { src: cfg.logoUrl, alt: '', className: 'clb-ed-logo' }) : null,
                            'Clickably'
                        ),
                        el('span', { className: 'clb-ed-pill idle' }, 'OFFLINE')
                    ),
                    el('div', { className: 'clb-ed-sb-body' },
                        el('p', { style: { margin: '0 0 10px', fontSize: '12px', color: '#52525B' } },
                            'Connect once in WP Admin to open the Cover Ranker workspace.'
                        ),
                        el('a', { href: cfg.settingsUrl, className: 'clb-ed-btn', style: { width: '100%' } },
                            'Connect Clickably →'
                        )
                    )
                ),
                OriginalComponent ? el(OriginalComponent, originalProps) : null
            );
        }

        function runRank(doneCb) {
            if (picked.length < 2) {
                setErr('Select at least 2 images.');
                if (doneCb) doneCb(false);
                return;
            }
            setBusy(true);
            setErr('');
            setMsg('Scoring candidates...');
            ajaxPost({
                action: 'clickably_rank_media',
                nonce: cfg.nonce,
                attachment_ids: picked.map(function (x) { return x.id; })
            }).then(function (res) {
                setBusy(false);
                if (!res || !res.success) {
                    setErr((res && res.data) ? String(res.data) : 'Ranking failed.');
                    setMsg('');
                    if (doneCb) doneCb(false);
                    return;
                }
                setRanked(res.data);
                setMsg('Cover 1 & Cover 2 selected.');
                if (doneCb) doneCb(true);
            }).catch(function () {
                setBusy(false);
                setErr('Connection error.');
                setMsg('');
                if (doneCb) doneCb(false);
            });
        }

        function promoteToFinalist(rankItem, slotRole) {
            if (!ranked || !ranked.ranked || !ranked.finalists) return;
            var currentFinalists = ranked.finalists.slice();
            var idxInRanked = ranked.ranked.findIndex(function (r) { return r.original_index === rankItem.original_index; });
            if (idxInRanked === -1) return;

            var targetIdx = (slotRole === 'A') ? 0 : 1;
            var oldItem = currentFinalists[targetIdx];
            if (!oldItem || oldItem.original_index === rankItem.original_index) return;

            currentFinalists[targetIdx] = rankItem;

            var newRanked = ranked.ranked.slice();
            newRanked[targetIdx] = Object.assign({}, rankItem, { rank: targetIdx + 1, is_finalist: true });
            newRanked[idxInRanked] = Object.assign({}, oldItem, { rank: idxInRanked + 1, is_finalist: false });

            setRanked({
                total: ranked.total,
                finalists: currentFinalists,
                ranked: newRanked
            });
            setMsg('Updated Cover ' + (slotRole === 'A' ? '1' : '2') + '.');
        }

        function startMab(doneCb) {
            if (!ranked || !ranked.finalists || ranked.finalists.length < 2) {
                if (doneCb) doneCb(false);
                return;
            }
            var f1 = picked[ranked.finalists[0].original_index];
            var f2 = picked[ranked.finalists[1].original_index];
            setBusy(true);
            setErr('');
            setMsg('Applying Cover 1 & Cover 2...');
            ajaxPost({
                action: 'clickably_start_mab',
                nonce: cfg.nonce,
                post_id: postData.postId || 0,
                v1_id: f1.id,
                v1_url: f1.url,
                v2_id: f2.id,
                v2_url: f2.url
            }).then(function (res) {
                setBusy(false);
                if (!res || !res.success) {
                    setErr((res && res.data) ? String(res.data) : 'Failed to apply.');
                    setMsg('');
                    if (doneCb) doneCb(false);
                    return;
                }
                var newSlot = res.data.slot_id;
                setActiveSlot(newSlot);
                setPickedWinner('');
                setDuelUrls({ v1: f1.url, v2: f2.url });
                setMsg(
                    (res.data && res.data.warning)
                        ? ('Applied! ' + String(res.data.warning))
                        : 'Applied! Cover optimization is active on post cards.'
                );
                editPost({
                    featured_media: f1.id,
                    meta: {
                        _clickably_mab_slot: newSlot,
                        _clickably_v1_id: f1.id,
                        _clickably_v2_id: f2.id,
                        _clickably_locked_winner: null
                    }
                });
                if (doneCb) doneCb(true);
            }).catch(function () {
                setBusy(false);
                setErr('Connection error.');
                setMsg('');
                if (doneCb) doneCb(false);
            });
        }

        function stopMab() {
            setBusy(true);
            setErr('');
            ajaxPost({
                action: 'clickably_stop_mab',
                nonce: cfg.nonce,
                post_id: postData.postId || 0
            }).then(function () {
                setBusy(false);
                setActiveSlot('');
                setPickedWinner('');
                setDuelUrls({ v1: '', v2: '' });
                setRanked(null);
                setPicked([]);
                setMsg('Cover optimization stopped.');
                editPost({
                    meta: {
                        _clickably_mab_slot: null,
                        _clickably_v1_id: 0,
                        _clickably_v2_id: 0,
                        _clickably_locked_winner: null
                    }
                });
            }).catch(function () {
                setBusy(false);
                setErr('Failed to stop.');
            });
        }

        var rightPct = 100 - splitPct;
        var isPicked = Boolean(activeSlot && (pickedWinner === 'v1' || pickedWinner === 'v2'));
        var isActivelyRunning = Boolean(activeSlot && !isPicked);

        if (!isActivelyRunning) {
            return el(
                Fragment,
                null,
                isPicked ? el(
                    'div',
                    { style: { display: 'flex', alignItems: 'center', justifyContent: 'space-between', marginBottom: '6px', padding: '5px 8px', background: '#F0FDF4', border: '1px solid #16A34A', fontFamily: 'monospace', fontSize: '10.5px', fontWeight: '700', color: '#166534' } },
                    el('span', null, 'COVER PICKED'),
                    el('span', { className: 'clb-ed-pill active', style: { padding: '1px 6px' } }, 'PICKED')
                ) : null,
                el(
                    'button',
                    {
                        type: 'button',
                        className: 'clb-ed-single-btn',
                        onClick: function () { setWorkspaceOpen(true); }
                    },
                    cfg.logoUrl ? el('span', { className: 'clb-ed-logo-badge' },
                        el('img', { src: cfg.logoUrl, alt: '' })
                    ) : el('span', null),
                    el('span', { style: { display: 'inline-flex', alignItems: 'center', gap: '6px' } },
                        picked.length ? ('Optimize featured image (' + picked.length + ')') : 'Optimize featured image',
                        el('span', { className: 'clb-ed-arrow' }, '→')
                    )
                ),
                OriginalComponent ? el(OriginalComponent, originalProps) : null,
                el(ClickablyRankerWorkspace, {
                    isOpen: workspaceOpen,
                    onClose: function () { setWorkspaceOpen(false); },
                    postId: postData.postId || 0,
                    picked: picked,
                    setPicked: setPicked,
                    ranked: ranked,
                    setRanked: setRanked,
                    activeSlot: isActivelyRunning ? activeSlot : '',
                    duelUrls: duelUrls,
                    busy: busy,
                    msg: msg,
                    err: err,
                    onRunRank: runRank,
                    onPromote: promoteToFinalist,
                    onStartMab: startMab,
                    onStopMab: stopMab
                })
            );
        }

        // Hide the default WP Featured Image box while a cover test is active (#1 cover remains saved for SEO).
        return el(
            'div',
            { className: 'clb-ed-sidebar' },
            el(
                'div',
                {
                    className: 'clb-ed-sb-head',
                    onClick: function () { setWorkspaceOpen(true); },
                    title: 'Open Clickably Ranker Workspace'
                },
                el('span', { className: 'clb-ed-sb-title' },
                    cfg.logoUrl ? el('img', { src: cfg.logoUrl, alt: '', className: 'clb-ed-logo' }) : null,
                    'Clickably'
                ),
                el('span', { className: 'clb-ed-pill active' }, 'ACTIVE')
            ),
            el(
                'div',
                { className: 'clb-ed-sb-body' },
                (duelUrls.v1 && duelUrls.v2) ? el(
                    'div',
                    {
                        onClick: function () { setWorkspaceOpen(true); },
                        style: { display: 'flex', width: '100%', height: '96px', border: '1px solid #111111', overflow: 'hidden', marginBottom: '10px', cursor: 'pointer' }
                    },
                    el('div', { style: { width: splitPct + '%', height: '100%', position: 'relative', borderRight: '2px solid #111111', overflow: 'hidden' } },
                        el('img', { src: duelUrls.v1, alt: 'A', style: { width: '100%', height: '100%', objectFit: 'cover', display: 'block' } }),
                        el('span', { style: { position: 'absolute', bottom: '4px', left: '4px', background: '#111111', color: '#FFFFFF', fontFamily: 'monospace', fontSize: '9.5px', fontWeight: '700', padding: '1px 5px' } }, '1')
                    ),
                    el('div', { style: { width: rightPct + '%', height: '100%', position: 'relative', overflow: 'hidden' } },
                        el('img', { src: duelUrls.v2, alt: 'B', style: { width: '100%', height: '100%', objectFit: 'cover', display: 'block' } }),
                        el('span', { style: { position: 'absolute', bottom: '4px', right: '4px', background: '#111111', color: '#FFFFFF', fontFamily: 'monospace', fontSize: '9.5px', fontWeight: '700', padding: '1px 5px' } }, '2')
                    )
                ) : null,
                el('div', { style: { fontFamily: 'monospace', fontSize: '10.5px', color: '#52525B', marginBottom: '10px', display: 'flex', justifyContent: 'space-between', alignItems: 'center' } },
                    el('span', null, 'SLOT: ' + activeSlot),
                    el('button', {
                        type: 'button',
                        onClick: stopMab,
                        disabled: busy,
                        style: { background: 'none', border: 'none', color: '#991B1B', fontFamily: 'monospace', fontSize: '10.5px', fontWeight: '700', cursor: 'pointer', textDecoration: 'underline', padding: 0 }
                    }, 'STOP')
                ),
                el('button', {
                    type: 'button',
                    className: 'clb-ed-btn-sec',
                    style: { width: '100%' },
                    onClick: function () { setWorkspaceOpen(true); }
                }, 'Open Ranker Workspace →')
            ),
            el(ClickablyRankerWorkspace, {
                isOpen: workspaceOpen,
                onClose: function () { setWorkspaceOpen(false); },
                postId: postData.postId || 0,
                picked: picked,
                setPicked: setPicked,
                ranked: ranked,
                setRanked: setRanked,
                activeSlot: activeSlot,
                duelUrls: duelUrls,
                busy: busy,
                msg: msg,
                err: err,
                onRunRank: runRank,
                onPromote: promoteToFinalist,
                onStartMab: startMab,
                onStopMab: stopMab
            })
        );
    }

    function wrapPostFeaturedImage(OriginalComponent) {
        return function (props) {
            return el(ClickablyFeaturedABPanel, {
                OriginalComponent: OriginalComponent,
                originalProps: props
            });
        };
    }

    addFilter(
        'editor.PostFeaturedImage',
        'clickably/featured-image-ab',
        wrapPostFeaturedImage,
        999
    );
})(window.wp);
