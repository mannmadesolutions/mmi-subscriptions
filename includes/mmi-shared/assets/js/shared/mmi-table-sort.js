/**
 * MMI Table Sort — every heading of every MMI admin table sorts.
 *
 * Loaded on every admin page by the shared library; acts only inside
 * body.mmi-page. Tables are picked up automatically, including ones rendered
 * later by AJAX, so a new table sorts with no code of its own.
 *
 * Which tables it handles, per table:
 *   - A table that already sorts some of its own headings (data-col,
 *     data-orderby, .sortable, .sort-icon, a WP orderby link, …) is owned by
 *     its plugin's code and left alone — that code sorts the columns it knows,
 *     usually server-side.
 *   - data-mmi-sort="server": a page-linked (?paged=) table. Headings with a
 *     data-sort-key ask for ?orderby=<key>&order=asc|desc, which that table's
 *     PHP applies to its query — so the sort covers every record, not just
 *     the page on screen. Inside an element marked data-mmi-sort-region (the
 *     table with its pager), the new order and the pager's pages are fetched
 *     and swapped into that element in place (load()); without one, the page
 *     reloads. Mark a region only when the table's own script binds its rows
 *     by delegation, since swapped rows carry no handlers bound to them (this
 *     file's headings and the shared column resizer are set up again). Two
 *     events on document let a plugin take part:
 *       mmi:table-sort (cancelable, detail {table, key, order, url}) before a
 *         server sort: a table with its own in-place loader cancels it and
 *         loads that order itself;
 *       mmi:sort-region-loaded (detail {region}) after a swap: redraw what a
 *         script drew into the region once (a JS pager), refresh counts.
 *   - data-mmi-sort="page": rows come one page at a time from somewhere that
 *     can't sort (e.g. a live third-party API). Sorted here, in the browser,
 *     with each heading's tooltip saying it sorts this page only.
 *   - data-mmi-sort="off": left alone.
 *   - Anything else with all its rows on the page: sorted here, in the
 *     browser. If pagination is found next to such a table it is skipped
 *     (sorting one page would mislead) until it's given data-mmi-sort="server".
 *
 * Classes match the suite's shared sortable-header CSS (mmi-suite-common.css
 * "Sortable column headers"): th.sortable / .sorted-asc / .sorted-desc.
 * A resize drag never sorts: mmi-resize-sort-guard.js swallows that click
 * before it reaches this handler.
 */
(function () {
    'use strict';

    if (window.MMITableSort) return;

    const ATTR = {
        READY: 'data-mmi-sort-ready',
        MODE:  'data-mmi-sort',
        KEY:   'data-sort-key',
        VALUE: 'data-sort-value',
    };

    const CSS = {
        SORTABLE: 'sortable',
        ASC:      'sorted-asc',
        DESC:     'sorted-desc',
        AUTO:     'mmi-sort-auto',
    };

    const REGION = '[data-mmi-sort-region]';
    const EVENTS = { SORT: 'mmi:table-sort', LOADED: 'mmi:sort-region-loaded' };
    // A pager link inside a region loads in place, like a sort.
    const REGION_PAGER = '.tablenav-pages a, a.page-numbers, .mmi-pagination a';

    // A heading its own plugin already sorts.
    const OWNED_HEADING = '[data-col], [data-sort], [data-orderby], .sortable, .sorted, .sorted-asc, .sorted-desc, .mmi-wb-sortable, .mmi-wb-job-sortable';
    const OWNED_INSIDE  = '.sort-icon, .sorting-indicator, a[href*="orderby="]';

    // Headings with nothing to sort by.
    const SKIP_HEADING_CLASS = /(^|\s)(check-column|column-cb|column-actions|column-thumb|mmi-no-sort)(\s|$)/;
    const SKIP_HEADING_TEXT  = /^(actions?|image|thumbnail|thumb|photo|select)$/i;

    // Pagination next to a client-sorted table means only one page is loaded.
    const PAGINATION = '.tablenav-pages .page-numbers, .tablenav-pages a, .mmi-pagination [data-dir], .mmi-pagination a';

    /* ── Setup ───────────────────────────────────────────────────────────── */

    /** The cells of the table's last header row (the one with the column headings). */
    function headerCells(table) {
        const row = table.tHead && table.tHead.rows[table.tHead.rows.length - 1];
        return row ? Array.from(row.cells) : [];
    }

    /** True when the table's plugin already sorts at least one heading itself. */
    function isOwned(table) {
        return headerCells(table).some(function (th) {
            return th.matches(OWNED_HEADING) || th.querySelector(OWNED_INSIDE);
        });
    }

    /** True for headings with nothing to sort by: checkbox, actions or image columns, empty headings, or data-mmi-sort="off". */
    function isSkippedHeading(th) {
        if (th.getAttribute(ATTR.MODE) === 'off') return true;
        if (SKIP_HEADING_CLASS.test(th.className)) return true;
        const text = th.textContent.trim();
        return text === '' || SKIP_HEADING_TEXT.test(text);
    }

    /** True when a pager sits in the table's own section, so only one page of rows is loaded. */
    function hasPagination(table) {
        // The table's own section only — a pager elsewhere on the page is
        // some other table's.
        const scope = table.closest('.mmi-section-content, .mmi-process-section, .mmi-card, .postbox')
            || (table.parentElement && table.parentElement.parentElement);
        return !!(scope && scope.querySelector(PAGINATION));
    }

    /** Makes a heading sortable by this script: classes, keyboard focus and aria-sort. */
    function markHeading(th) {
        th.classList.add(CSS.SORTABLE, CSS.AUTO);
        th.setAttribute('tabindex', '0');
        th.setAttribute('aria-sort', 'none');
    }

    /** Decides once how a table sorts (server, page, owned, paged or client) and marks its headings; a client table re-rendered by its plugin gets its new headings marked. */
    function setup(table) {
        if (!table.tHead) return;
        if (table.getAttribute(ATTR.READY) === 'client') {
            // Header row re-rendered by its plugin: mark the new headings.
            headerCells(table).forEach(function (th) {
                if (!th.classList.contains(CSS.AUTO) && !isSkippedHeading(th)) markHeading(th);
            });
            return;
        }
        if (table.hasAttribute(ATTR.READY)) return;
        const mode = table.getAttribute(ATTR.MODE);
        if (mode === 'off') return;

        if (mode === 'server') {
            table.setAttribute(ATTR.READY, 'server');
            const params  = new URLSearchParams(window.location.search);
            const current = params.get('orderby');
            const dir     = (params.get('order') || 'asc').toLowerCase() === 'desc' ? 'desc' : 'asc';
            headerCells(table).forEach(function (th) {
                const key = th.getAttribute(ATTR.KEY);
                if (!key) return;
                markHeading(th);
                if (key === current) setIndicator(table, th, dir);
            });
            return;
        }

        if (mode === 'page') {
            table.setAttribute(ATTR.READY, 'client');
            headerCells(table).forEach(function (th) {
                if (isSkippedHeading(th)) return;
                markHeading(th);
                if (!th.title) th.title = 'Sorts the rows on this page';
            });
            return;
        }

        if (isOwned(table)) {
            table.setAttribute(ATTR.READY, 'owned');
            return;
        }
        if (hasPagination(table)) {
            table.setAttribute(ATTR.READY, 'paged');
            return;
        }
        table.setAttribute(ATTR.READY, 'client');
        headerCells(table).forEach(function (th) {
            if (!isSkippedHeading(th)) markHeading(th);
        });
    }

    /** Shows the sort direction on th and clears it from the table's other headings. */
    function setIndicator(table, th, dir) {
        headerCells(table).forEach(function (cell) {
            cell.classList.remove(CSS.ASC, CSS.DESC);
            if (cell.classList.contains(CSS.AUTO)) cell.setAttribute('aria-sort', 'none');
        });
        th.classList.add(dir === 'desc' ? CSS.DESC : CSS.ASC);
        th.setAttribute('aria-sort', dir === 'desc' ? 'descending' : 'ascending');
    }

    /* ── Client sort ─────────────────────────────────────────────────────── */

    const state = new WeakMap(); // table => { index, dir }
    let reordering = false;

    /** The value a cell sorts by: data-sort-value, a lone form control's value, or its visible text, with placeholders such as "—" counted as empty. */
    function cellValue(cell) {
        if (!cell) return '';
        if (cell.hasAttribute(ATTR.VALUE)) return cell.getAttribute(ATTR.VALUE);
        const control = cell.querySelector('input, select, textarea');
        if (control && cell.textContent.trim() === '') {
            if (control.type === 'checkbox' || control.type === 'radio') return control.checked ? '1' : '0';
            if (control.tagName === 'SELECT') return control.selectedOptions.length ? control.selectedOptions[0].text : '';
            return control.value;
        }
        // innerText, not textContent: only what's visible — a cell may also
        // hold a hidden inline editor ("Save Cancel") or helper markup.
        const text = (cell.innerText !== undefined ? cell.innerText : cell.textContent).replace(/\s+/g, ' ').trim();
        // "—", "–", "-", "n/a": a placeholder for no value — sorts with the empties.
        return PLACEHOLDER.test(text) ? '' : text;
    }

    const PLACEHOLDER = /^(—|–|-|n\/a|none)$/i;
    const NUMBER = /^[-−+]?[$€£¥]?\s?[-−]?[\d,]*\.?\d+\s?%?$/;
    /** Parses a number from text that may hold a currency sign, thousands commas, a percent sign or a Unicode minus. */
    function toNumber(v) {
        return parseFloat(v.replace(/[−]/g, '-').replace(/[^0-9.\-]/g, ''));
    }

    /** 'number', 'date' or 'text' — whichever fits nearly every non-empty value. */
    function columnType(values) {
        const filled = values.filter(function (v) { return v !== ''; });
        if (!filled.length) return 'text';
        const share = function (test) { return filled.filter(test).length / filled.length; };
        if (share(function (v) { return NUMBER.test(v); }) >= 0.9) return 'number';
        if (share(function (v) { return /\d/.test(v) && !isNaN(Date.parse(v)); }) >= 0.9) return 'date';
        return 'text';
    }

    /**
     * Rows that belong to the row above them — an expandable detail row, or a
     * single cell spanning the table — move with it.
     */
    function isAttachedRow(tr, columns) {
        if (/(^|\s)[\w-]*(detail|child|expan|sub-row)[\w-]*(\s|$)/.test(tr.className)) return true;
        return tr.cells.length === 1 && tr.cells[0].colSpan > 1 && tr.cells[0].colSpan >= Math.ceil(columns / 2);
    }

    /** Sorts every tbody of the table in the browser by one column. Attached rows move with their parent row, empty values go last in both directions, and ties keep their order. */
    function sortClient(table, index, dir) {
        const columns = headerCells(table).length;
        reordering = true;
        Array.from(table.tBodies).forEach(function (tbody) {
            const groups = [];
            Array.from(tbody.rows).forEach(function (tr) {
                if (groups.length && isAttachedRow(tr, columns)) {
                    groups[groups.length - 1].rows.push(tr);
                } else {
                    groups.push({ rows: [tr], value: cellValue(tr.cells[index]) });
                }
            });
            if (groups.length < 2) return;
            const type = columnType(groups.map(function (g) { return g.value; }));
            const sign = dir === 'desc' ? -1 : 1;
            groups.forEach(function (g, i) { g.order = i; });
            groups.sort(function (a, b) {
                const ea = a.value === '', eb = b.value === '';
                if (ea !== eb) return ea ? 1 : -1; // empty values last, both directions
                let cmp;
                if (type === 'number')    cmp = toNumber(a.value) - toNumber(b.value);
                else if (type === 'date') cmp = Date.parse(a.value) - Date.parse(b.value);
                else cmp = a.value.localeCompare(b.value, undefined, { numeric: true, sensitivity: 'base' });
                return (cmp * sign) || (a.order - b.order);
            });
            const frag = document.createDocumentFragment();
            groups.forEach(function (g) { g.rows.forEach(function (tr) { frag.appendChild(tr); }); });
            tbody.appendChild(frag);
        });
        // Let the observer's callback for our own reorder pass before re-arming.
        setTimeout(function () { reordering = false; }, 0);
    }

    /** Sorts by the heading clicked or pressed: a server table asks for the new order (in place inside a region, else by page load), a client table sorts in the browser. Each press toggles asc/desc. */
    function onActivate(th) {
        const table = th.closest('table');
        if (!table) return;
        const mode = table.getAttribute(ATTR.READY);

        if (mode === 'server') {
            const params = new URLSearchParams(window.location.search);
            const key    = th.getAttribute(ATTR.KEY);
            const dir    = params.get('orderby') === key && (params.get('order') || 'asc') === 'asc' ? 'desc' : 'asc';
            params.set('orderby', key);
            params.set('order', dir);
            params.delete('paged');
            const url    = `${window.location.pathname}?${params.toString()}`;
            const claim  = new CustomEvent(EVENTS.SORT, { cancelable: true, detail: { table: table, key: key, order: dir, url: url } });
            if (!document.dispatchEvent(claim)) return;
            const region = table.closest(REGION);
            if (!region) {
                window.location.assign(url);
                return;
            }
            const refocus = th === document.activeElement;
            load(url, region).then(function (fresh) {
                // The swap replaces the pressed heading: focus its copy in the new table.
                const again = refocus && fresh && fresh.querySelector(`th[${ATTR.KEY}="${window.CSS.escape(key)}"]`);
                if (again) again.focus();
            });
            return;
        }

        if (mode !== 'client') return;
        const index = Array.from(th.parentNode.cells).indexOf(th);
        const prev  = state.get(table);
        const dir   = prev && prev.index === index && prev.dir === 'asc' ? 'desc' : 'asc';
        state.set(table, { index, dir });
        setIndicator(table, th, dir);
        sortClient(table, index, dir);
    }

    /* ── In-place loading of a server-sorted region ──────────────────────── */

    const requests = new WeakMap(); // region → AbortController of its load in flight
    const CF_EMAIL = { cell: '[data-cfemail]', link: 'a[href*="/cdn-cgi/l/email-protection#"]', hrefMark: '/cdn-cgi/l/email-protection#' };

    /** One address Cloudflare's Email Obfuscation encoded: hex bytes XORed with the first one. */
    function cfDecode(hex) {
        const key = parseInt(hex.substr(0, 2), 16);
        let out = '';
        for (let i = 2; i < hex.length; i += 2) {
            out += String.fromCharCode(parseInt(hex.substr(i, 2), 16) ^ key);
        }
        try {
            return decodeURIComponent(escape(out)); // its bytes are UTF-8
        } catch (e) {
            return out;
        }
    }

    /**
     * Put back the email addresses Cloudflare hid in fetched HTML. On a page load
     * its own script decodes them; nothing does for HTML swapped in later, so a
     * customer's address would read "[email protected]".
     */
    function revealEmails(root) {
        root.querySelectorAll(CF_EMAIL.cell).forEach(function (el) {
            el.replaceWith(document.createTextNode(cfDecode(el.getAttribute('data-cfemail'))));
        });
        root.querySelectorAll(CF_EMAIL.link).forEach(function (a) {
            a.setAttribute('href', `mailto:${cfDecode(a.getAttribute('href').split(CF_EMAIL.hrefMark)[1])}`);
        });
    }

    /**
     * Fetch url and swap the matching region of the page it returns into this
     * one, so a sort, a pager link or a filter changes the rows without a page
     * load. The address bar follows (before the swap: the new table reads its
     * sort from the URL), so a reload or a shared link shows the same rows.
     * A newer load of the same region cancels this one. Any failure loads url
     * the ordinary way.
     *
     * @param {string}  url    Same-origin URL of this screen with the new query.
     * @param {Element} region An element marked data-mmi-sort-region.
     * @return {Promise<Element|null>} The swapped-in region, or null when cancelled or reloading.
     */
    function load(url, region) {
        const index = Array.from(document.querySelectorAll(REGION)).indexOf(region);
        const prior = requests.get(region);
        if (prior) prior.abort();
        const ctrl = new AbortController();
        requests.set(region, ctrl);
        region.setAttribute('aria-busy', 'true');

        return fetch(url, { credentials: 'same-origin', signal: ctrl.signal })
            .then(function (response) {
                if (!response.ok) throw new Error(`HTTP ${response.status}`);
                return response.text();
            })
            .then(function (html) {
                const fresh = new DOMParser().parseFromString(html, 'text/html').querySelectorAll(REGION)[index];
                if (!fresh || !region.isConnected) throw new Error('no matching region');
                revealEmails(fresh);
                window.history.replaceState(window.history.state, '', url);
                region.replaceWith(fresh);
                scan(); // headings sortable (and focusable) now, not a frame later
                if (window.MMI_ColumnResizer) window.MMI_ColumnResizer.init(); // skips tables it already has
                document.dispatchEvent(new CustomEvent(EVENTS.LOADED, { detail: { region: fresh } }));
                return fresh;
            })
            .catch(function (err) {
                if (err.name === 'AbortError') return null;
                window.location.assign(url);
                return null;
            });
    }

    /* ── Events ──────────────────────────────────────────────────────────── */

    /** The heading this script sorts that an event landed on, or null when it landed on a control inside it. */
    function autoHeading(target) {
        if (!(target instanceof Element)) return null;
        if (target.closest('input, select, button, a, label, textarea')) return null;
        return target.closest('th.' + CSS.AUTO);
    }

    document.addEventListener('click', function (e) {
        const th = autoHeading(e.target);
        if (th) onActivate(th);
    });

    document.addEventListener('click', function (e) {
        if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
        const link   = e.target instanceof Element ? e.target.closest(REGION_PAGER) : null;
        const region = link && link.closest(REGION);
        if (!region || !link.href) return;
        const url = new URL(link.href, window.location.href);
        if (url.origin !== window.location.origin || url.pathname !== window.location.pathname) return;
        e.preventDefault();
        load(url.pathname + url.search, region);
    });

    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Enter' && e.key !== ' ') return;
        const th = autoHeading(e.target);
        if (!th) return;
        e.preventDefault();
        onActivate(th);
    });

    /* ── Discovery: now, and for tables added or re-rendered later ────────── */

    let scheduled = false;
    const resort = new Set();

    /** Sets up every table on the page and re-applies the sort of tables whose rows were re-rendered. */
    function scan() {
        scheduled = false;
        document.querySelectorAll('body.mmi-page table').forEach(setup);
        resort.forEach(function (table) {
            const s = state.get(table);
            const th = s && headerCells(table)[s.index];
            if (th) {
                setIndicator(table, th, s.dir);
                sortClient(table, s.index, s.dir);
            }
        });
        resort.clear();
    }

    /** Runs scan() on the next animation frame, once however many mutations arrive. */
    function schedule() {
        if (scheduled) return;
        scheduled = true;
        window.requestAnimationFrame(scan);
    }

    /** Scans now and watches the page for tables added or re-rendered later. Does nothing outside body.mmi-page. */
    function start() {
        if (!document.body || !document.body.classList.contains('mmi-page')) return;
        scan();
        new MutationObserver(function (mutations) {
            mutations.forEach(function (m) {
                const table = m.target instanceof Element ? m.target.closest('table') : null;
                // A table whose rows its plugin re-renders (AJAX) keeps its sort.
                if (table && !reordering && state.has(table) && m.target.closest('tbody')) resort.add(table);
            });
            schedule();
        }).observe(document.body, { childList: true, subtree: true });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }

    window.MMITableSort = { refresh: schedule, load: load };
}());
