/**
 * MMI Condition Builder — the suite-wide condition builder's behavior.
 * Markup: MMI_Condition_Builder (class-condition-builder.php). Styles:
 * mmi-suite-common.css → "Condition builder".
 *
 * Drives every .mmi-cb on the page, including ones inserted later by AJAX.
 * Saved rows are restored lazily, when their builder first becomes visible
 * (a collapsed rule or field costs nothing), and the cascade's AJAX runs at
 * most 2 at a time with identical requests shared — AGENTS.md's page-load
 * fan-out limit. collect() works on a not-yet-restored builder too: the
 * server renders each saved value as the selected option.
 *   - the Source → Field → Operator → Value cascade, the "is any of" value
 *     checklist, the equals/not-equals value picker and Match case;
 *   - a hierarchical taxonomy's terms shown as a tree in both pickers, and
 *     "Include N child terms" once a picked term has terms below it;
 *   - Add Condition / remove, and the empty hint;
 *   - "Load saved conditions": every condition set saved anywhere in the
 *     suite (the 'mmi_condition_library' PHP filter), copied in with
 *     Replace or Add.
 *
 * Any change that could change what matches fires a bubbling
 * `mmi:conditions-change` event from the row (or from the .mmi-cb root when
 * a row is removed or a set is loaded). Consumers listen on their own
 * container and read conditions back with MMIConditionBuilder.collect().
 *
 * AJAX for the cascade comes from window.mmiConditionBuilder
 * ({ajaxUrl, nonce, actions: {fields, values, terms}}), localized by the
 * consuming plugin, or a builder's own data-cb-endpoints override.
 *
 * Exposes window.MMIConditionBuilder.
 */

(function($) {
    'use strict';

    const SELECTORS = {
        ROOT:                         '.mmi-cb',
        LIST:                         '.mmi-conditions-list',
        CONDITION_ROW:                '.mmi-condition-row',
        ROW_TEMPLATE:                 'template.mmi-cb-row-template',
        LEGACY_TEMPLATE:              '#mmi-condition-row-template',
        ADD_BTN:                      '.mmi-add-condition-btn',
        REMOVE_BTN:                   '.mmi-remove-condition-btn',
        EMPTY_HINT:                   '.mmi-cb-empty-hint',
        MATCH_LOGIC:                  '.mmi-cb-match-logic',
        NOTICE:                       '.mmi-cb-notice',
        LIBRARY_BTN:                  '.mmi-cb-library-btn',
        LIBRARY:                      '.mmi-cb-library',
        LIBRARY_SEARCH:               '.mmi-cb-library-search',
        LIBRARY_LIST:                 '.mmi-cb-library-list',
        LIBRARY_ITEM:                 '.mmi-cb-library-item',
        LIBRARY_APPLY:                '.mmi-cb-library-apply',
        LIBRARY_DELETE:               '.mmi-cb-library-delete',

        COND_JOIN:                    '.mmi-cond-join',
        COND_SOURCE_SEL:              '.mmi-cond-source',
        COND_FIELD_SEL:               '.mmi-cond-field',
        COND_FIELD_CUSTOM:            '.mmi-cond-field-custom',
        COND_OPERATOR_SEL:            '.mmi-cond-operator',
        COND_VALUE_SEL:               '.mmi-cond-value',
        COND_VALUE_SELECT:            '.mmi-cond-value-select',
        COND_CASE:                    '.mmi-cond-case',
        COND_CASE_INPUT:              '.mmi-cond-case-input',
        COND_CHILDREN:                '.mmi-cond-children',
        COND_CHILDREN_INPUT:          '.mmi-cond-children-input',
        COND_CHILDREN_LABEL:          '.mmi-cond-children-label',
        COND_VALUE_CHECKLIST:         '.mmi-cond-value-checklist',
        COND_VALUE_CHECKLIST_TRIGGER: '.mmi-cvc-trigger',
        COND_VALUE_CHECKLIST_LABEL:   '.mmi-cvc-label',
        COND_VALUE_CHECKLIST_PANEL:   '.mmi-cvc-panel',
        COND_VALUE_CHECKLIST_SEARCH:  '.mmi-cvc-search',
        COND_VALUE_CHECKLIST_OPTIONS: '.mmi-cvc-options',
        COND_VALUE_CHECKLIST_OPTION:  '.mmi-cvc-option',
        COND_ORIGIN_BADGE:            '.mmi-cond-origin-badge',
    };

    // Mirror MMI_Condition_Builder::TAXONOMY_SOURCE/POSTMETA_SOURCE.
    const TAXONOMY_SOURCE = 'wp_taxonomy';
    const POSTMETA_SOURCE = 'wp_postmeta';
    const WP_APP_SOURCES  = [ TAXONOMY_SOURCE, POSTMETA_SOURCE ];

    const LIST_OPERATORS       = [ 'in_list', 'not_in_list' ];
    const PICK_OPERATORS       = [ 'equals', 'not_equals' ];
    const LIST_VALUE_DELIMITER = '|';

    // Operators that pick terms, so "Include child terms" applies.
    const CHILDREN_OPERATORS = PICK_OPERATORS.concat(LIST_OPERATORS);
    // One level of indent in the value picker (a <select> can't pad options;
    // plain spaces collapse, no-break spaces don't — wp_dropdown_categories' way).
    const TREE_INDENT = '\u00a0\u00a0\u00a0';
    // Row data: the loaded value items, for the child-terms toggle.
    const ITEMS_DATA = 'cbValueItems';

    // Mirror MMI_Condition_Builder::NO_VALUE_OPERATORS / PATTERNS.
    const NO_VALUE_OPERATORS = [ 'is_empty', 'is_not_empty', 'term_default_only' ];
    const PATTERN_OPERATOR   = 'matches_pattern';
    const PATTERNS = { all_caps: 'ALL CAPS', numeric_only: 'only numbers', brand_not_first: 'doesn’t start with its brand' };
    // A product's brand only comes with the post field/meta source.
    const POSTMETA_ONLY_PATTERNS = [ 'brand_not_first' ];

    // Operators that only make sense for one kind of source.
    const TAXONOMY_ONLY_OPERATORS = [ 'term_default_only' ];
    const TEXT_ONLY_OPERATORS     = [ 'length_less_than', 'length_greater_than', 'matches_pattern' ];

    // The Field option that reveals a box for typing any meta key.
    const CUSTOM_FIELD_VALUE = '__mmi_custom_meta_key__';

    // Mirror MMI_Condition_Builder::CASE_OPERATORS.
    const CASE_OPERATORS = [ 'equals', 'not_equals', 'contains', 'not_contains', 'starts_with', 'ends_with', 'in_list', 'not_in_list' ];

    const OPERATOR_WORDS = {
        equals: 'equals', not_equals: 'not equals', contains: 'contains', not_contains: 'doesn’t contain',
        starts_with: 'starts with', ends_with: 'ends with', in_list: 'is any of', not_in_list: 'is none of',
        is_empty: 'is empty', is_not_empty: 'is not empty', greater_than: '>', less_than: '<',
        length_less_than: 'is shorter than', length_greater_than: 'is longer than',
        term_default_only: 'is only default term', matches_pattern: 'looks like',
    };

    const ORIGIN = { SOURCE: 'source', APP: 'app' };

    const CSS = {
        HIDDEN:          'mmi-hidden',
        CASCADE_LOADING: 'mmi-cascade-loading',
        CASE_NA:         'mmi-cond-case--na',
        ROW_OR:          'mmi-condition-row--or',
        ON:              'is-on',
        MATCH_ANY:       'mmi-cb--any',
        READY_ATTR:      'data-cb-ready',
    };

    const CHANGE_EVENT = 'mmi:conditions-change';

    const MAX_CONCURRENT_REQUESTS = 2;

    /* ── AJAX: at most MAX_CONCURRENT_REQUESTS in flight; identical requests
       share one response. ── */

    const requestQueue = [];
    const inFlight     = {};
    let activeRequests = 0;

    /** Starts queued requests until MAX_CONCURRENT_REQUESTS are in flight. */
    function pumpQueue() {
        while (activeRequests < MAX_CONCURRENT_REQUESTS && requestQueue.length) {
            requestQueue.shift()();
        }
    }

    /** $.post through the queue; returns a promise. */
    function queuedPost(url, data) {
        const key = url + '?' + $.param(data);
        if (inFlight[key]) return inFlight[key];
        const deferred = $.Deferred();
        requestQueue.push(function() {
            activeRequests++;
            $.post(url, data)
                .done(deferred.resolve)
                .fail(deferred.reject)
                .always(function() {
                    activeRequests--;
                    delete inFlight[key];
                    pumpQueue();
                });
        });
        inFlight[key] = deferred.promise();
        pumpQueue();
        return inFlight[key];
    }

    /** Escapes text for HTML, through the shared MMIEscapeHtml when it is loaded. */
    function escHtml(str) {
        return window.MMIEscapeHtml ? window.MMIEscapeHtml(str)
            : String(str == null ? '' : str).replace(/[&<>"']/g, function(c) {
                return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
            });
    }

    // WordPress stores a term name's "&" as "&amp;". Decoded for display
    // only; the value stays as stored, which is what the evaluator matches.
    const entityDecoder = document.createElement('textarea');
    /** Decodes HTML entities in a term name for display. */
    function decodeEntities(str) {
        entityDecoder.innerHTML = String(str == null ? '' : str);
        return entityDecoder.value;
    }

    /* ── Endpoints ───────────────────────────────────────────────────────── */

    /** The page-wide config localized by the consuming plugin (window.mmiConditionBuilder), or {}. */
    function globalConfig() {
        return window.mmiConditionBuilder || {};
    }

    /** {ajaxUrl, nonce, fields, values, terms} for the builder owning $el. */
    function endpoints($el) {
        const g       = globalConfig();
        const actions = g.actions || {};
        let own = {};
        const raw = $el.closest(SELECTORS.ROOT).attr('data-cb-endpoints');
        if (raw) {
            try { own = JSON.parse(raw) || {}; } catch (e) { own = {}; }
        }
        return {
            ajaxUrl: own.ajaxUrl || g.ajaxUrl || (window.mmiGlobal && window.mmiGlobal.ajaxUrl) || window.ajaxurl || '/wp-admin/admin-ajax.php',
            nonce:   own.nonce   || g.nonce   || '',
            fields:  own.fields  || actions.fields || '',
            values:  own.values  || actions.values || '',
            terms:   own.terms   || actions.terms  || '',
        };
    }

    /** The Field select's empty-option text for a source. */
    function fieldPlaceholder(source) {
        if (!source) return 'What to check…';
        if (source === TAXONOMY_SOURCE) return 'Taxonomy…';
        if (source === POSTMETA_SOURCE) return 'Field or meta key…';
        return 'Feed field…';
    }

    /** The .mmi-cb builder root containing $el. */
    function rootOf($el) {
        return $el.closest(SELECTORS.ROOT);
    }

    /** Fires the bubbling mmi:conditions-change event from $el. */
    function notifyChange($el) {
        $el.trigger(CHANGE_EVENT);
    }

    /* ── Source→Field→Operator cascade ───────────────────────────────────── */

    const sourceFieldsCache = {};

    /** The row's Source <option> for a source value (empty jQuery set when this builder doesn't offer it). */
    function sourceOption($condRow, source) {
        return $condRow.find(SELECTORS.COND_SOURCE_SEL + ' option').filter(function() {
            return this.value === source;
        }).first();
    }

    /** Label a row Source Data vs WP/WC Data from its Source option. */
    function updateOriginBadge($condRow, source) {
        let origin = '';
        if (source) {
            origin = sourceOption($condRow, source).attr('data-cb-origin')
                || (WP_APP_SOURCES.indexOf(source) !== -1 ? ORIGIN.APP : ORIGIN.SOURCE);
        }
        $condRow.find(SELECTORS.COND_ORIGIN_BADGE)
            .attr('data-origin', origin)
            .toggleClass('error', origin === ORIGIN.APP)
            .toggleClass('info', origin === ORIGIN.SOURCE);
    }

    /** Marks a row ready and sets up its cascade: picks the saved source, then loads its fields (and with them the saved field, operator and value). With no source, Field, Operator and Value stay disabled. */
    function initConditionCascade($condRow, savedSource, savedField, savedOperator, savedValue) {
        $condRow.attr(CSS.READY_ATTR, '1');
        const $sourceSel   = $condRow.find(SELECTORS.COND_SOURCE_SEL);
        const $fieldSel    = $condRow.find(SELECTORS.COND_FIELD_SEL);
        const $operatorSel = $condRow.find(SELECTORS.COND_OPERATOR_SEL);
        const $valueInput  = $condRow.find(SELECTORS.COND_VALUE_SEL);

        if (savedSource) {
            $sourceSel.val(savedSource);
        }

        const source = $sourceSel.val() || '';
        updateOriginBadge($condRow, source);

        if (!source) {
            $fieldSel.html(`<option value="">${fieldPlaceholder('')}</option>`).prop('disabled', true);
            $operatorSel.prop('disabled', true).val('equals');
            $valueInput.prop('disabled', true).val('').show();
            return;
        }

        loadCascadeFields($condRow, source, savedField, savedOperator, savedValue);
    }

    /** Fills the row's Field select for a source, from the option's own data-cb-fields, the page cache or the fields endpoint, keeping the field already picked or saved even when the list doesn't offer it. Once a field is picked, enables Operator and Value. */
    function loadCascadeFields($condRow, source, savedField, savedOperator, savedValue) {
        const $fieldSel    = $condRow.find(SELECTORS.COND_FIELD_SEL);
        const $operatorSel = $condRow.find(SELECTORS.COND_OPERATOR_SEL);
        const $valueInput  = $condRow.find(SELECTORS.COND_VALUE_SEL);

        $operatorSel.prop('disabled', true);
        $valueInput.prop('disabled', true).show();

        const preservedField = $fieldSel.val() || savedField || '';
        if (!preservedField) {
            $fieldSel.html('<option value="">Loading…</option>');
        }
        $fieldSel.prop('disabled', true).addClass(CSS.CASCADE_LOADING);

        const applyFields = function(fields) {
            $fieldSel.removeClass(CSS.CASCADE_LOADING);
            if (fields && fields.length > 0) {
                // A source with exactly one field (e.g. Field Mapping's
                // "This field's value") picks it for you.
                const selectField = preservedField || savedField || (fields.length === 1 ? String(typeof fields[0] === 'object' ? fields[0].value : fields[0]) : '');
                let opts = `<option value="">${fieldPlaceholder(source)}</option>`;
                let listed = false;
                fields.forEach(function(f) {
                    // Supplier fields are plain strings (value === label);
                    // WP/WC and static fields are {value, label}.
                    const isObj  = f !== null && typeof f === 'object';
                    const fValue = String(isObj ? f.value : f);
                    const fLabel = isObj ? f.label : f;
                    if (fValue === selectField) listed = true;
                    opts += '<option value="' + escHtml(fValue) + '"' + (fValue === selectField ? ' selected' : '') + '>' + escHtml(fLabel) + '</option>';
                });
                // A saved or loaded field this list doesn't offer (a typed
                // meta key, a taxonomy hidden from menus) stays selectable
                // rather than silently dropping the condition.
                if (selectField && !listed) {
                    opts += '<option value="' + escHtml(selectField) + '" selected>' + escHtml(selectField) + '</option>';
                }
                if (source === POSTMETA_SOURCE) {
                    opts += `<option value="${CUSTOM_FIELD_VALUE}">Other meta key…</option>`;
                }
                $fieldSel.html(opts).prop('disabled', false);
                if (selectField) {
                    if (savedOperator) {
                        $operatorSel.val(savedOperator);
                    }
                    $operatorSel.prop('disabled', false);
                    if (savedValue !== undefined) {
                        $valueInput.val(savedValue);
                    }
                    updateValueVisibility($condRow);
                    $valueInput.prop('disabled', false);
                }
            } else {
                $fieldSel.html('<option value="">No fields available</option>').prop('disabled', true);
            }
            notifyChange($condRow);
        };

        // A source option may carry its own field list (no AJAX needed).
        const staticFields = sourceOption($condRow, source).attr('data-cb-fields');
        if (staticFields) {
            let parsed = [];
            try { parsed = JSON.parse(staticFields) || []; } catch (e) { parsed = []; }
            applyFields(parsed);
            return;
        }

        const ep       = endpoints($condRow);
        const cacheKey = ep.fields + '::' + source;
        if (Object.prototype.hasOwnProperty.call(sourceFieldsCache, cacheKey)) {
            applyFields(sourceFieldsCache[cacheKey]);
            return;
        }
        if (!ep.fields) {
            applyFields([]);
            return;
        }

        queuedPost(ep.ajaxUrl, {
            action:   ep.fields,
            supplier: source,
            nonce:    ep.nonce,
        }).done(function(response) {
            const fields = (response && response.success && response.data.fields) ? response.data.fields : [];
            sourceFieldsCache[cacheKey] = fields;
            applyFields(fields);
        }).fail(function() {
            $fieldSel.removeClass(CSS.CASCADE_LOADING)
                     .html(`<option value="">${fieldPlaceholder(source)}</option>`).prop('disabled', true);
        });
    }

    /**
     * Disable operators the row's source can't evaluate — "is only the
     * default term" is taxonomy-only; length and pattern checks are for
     * text — and fall back to equals if the current one just became one.
     */
    function syncOperatorOptions($condRow) {
        const source = $condRow.find(SELECTORS.COND_SOURCE_SEL).val() || '';
        const isTax  = source === TAXONOMY_SOURCE;
        const $op    = $condRow.find(SELECTORS.COND_OPERATOR_SEL);
        $op.find('option').each(function() {
            this.disabled = isTax ? TEXT_ONLY_OPERATORS.indexOf(this.value) !== -1
                                  : TAXONOMY_ONLY_OPERATORS.indexOf(this.value) !== -1;
        });
        if ($op.find('option:selected').prop('disabled')) {
            $op.val('equals');
        }
    }

    /** The pattern picker for "looks like"; writes into the value input. */
    function showPatternPicker($condRow, source) {
        const $valueInput = $condRow.find(SELECTORS.COND_VALUE_SEL);
        const current     = String($valueInput.val() || '');
        let opts = '<option value="">Select…</option>';
        Object.keys(PATTERNS).forEach(function(key) {
            if (source !== POSTMETA_SOURCE && POSTMETA_ONLY_PATTERNS.indexOf(key) !== -1) return;
            opts += `<option value="${key}"${key === current ? ' selected' : ''}>${escHtml(PATTERNS[key])}</option>`;
        });
        $valueInput.hide();
        $condRow.find(SELECTORS.COND_VALUE_SELECT).html(opts)
            .prop('disabled', $valueInput.prop('disabled')).removeClass(CSS.HIDDEN);
    }

    /** Shows the value control the row's operator needs: none, the pattern picker, the value picker, the checklist, or the plain text input (a delimiter-joined list for a supplier feed's "is any of"). */
    function updateValueVisibility($condRow) {
        syncOperatorOptions($condRow);
        const op          = $condRow.find(SELECTORS.COND_OPERATOR_SEL).val() || '';
        $condRow.find(SELECTORS.COND_CASE).toggleClass(CSS.CASE_NA, CASE_OPERATORS.indexOf(op) === -1);
        const $valueInput = $condRow.find(SELECTORS.COND_VALUE_SEL);
        const $checklist  = $condRow.find(SELECTORS.COND_VALUE_CHECKLIST);
        const noValue     = NO_VALUE_OPERATORS.indexOf(op) !== -1;

        $condRow.find(SELECTORS.COND_VALUE_SELECT).addClass(CSS.HIDDEN);
        // The picker/checklist below reload the items and sync it again.
        $condRow.removeData(ITEMS_DATA);
        syncChildrenToggle($condRow);

        if (noValue) {
            $valueInput.hide().val('');
            closeChecklist($condRow);
            $checklist.addClass(CSS.HIDDEN);
            return;
        }

        const source = $condRow.find(SELECTORS.COND_SOURCE_SEL).val() || '';
        const field  = $condRow.find(SELECTORS.COND_FIELD_SEL).val()  || '';
        const isApp  = !!(source && field && WP_APP_SOURCES.indexOf(source) !== -1);

        if (op === PATTERN_OPERATOR) {
            closeChecklist($condRow);
            $checklist.addClass(CSS.HIDDEN);
            showPatternPicker($condRow, source);
            return;
        }

        if (PICK_OPERATORS.indexOf(op) !== -1 && isApp) {
            closeChecklist($condRow);
            $checklist.addClass(CSS.HIDDEN);
            loadValuePicker($condRow, source, field);
            return;
        }

        if (LIST_OPERATORS.indexOf(op) === -1) {
            closeChecklist($condRow);
            $checklist.addClass(CSS.HIDDEN);
            $valueInput.show().attr('placeholder', op.indexOf('length_') === 0 ? 'Characters…' : 'Value…');
            return;
        }

        // 'is any of' / 'is none of' — only WP/WC sources have a real,
        // boundable set of values to check off; a supplier feed keeps the
        // plain input and takes a delimiter-joined list.
        if (isApp) {
            loadFieldValuesForChecklist($condRow, source, field);
            return;
        }

        closeChecklist($condRow);
        $checklist.addClass(CSS.HIDDEN);
        $valueInput.show().attr('placeholder', 'value1' + LIST_VALUE_DELIMITER + 'value2' + LIST_VALUE_DELIMITER + '…');
    }

    /* ── Value checklist / picker. The text input stays the single source of
       truth for the value; the checklist and picker only write into it. ── */

    const conditionFieldValuesCache = {};

    /** The non-empty, trimmed items of a delimiter-joined list value. */
    function splitListValue(str) {
        return String(str || '').split(LIST_VALUE_DELIMITER)
            .map(function(v) { return v.trim(); })
            .filter(function(v) { return v !== ''; });
    }

    /** Joins checklist values into the stored list value. */
    function joinListValue(values) {
        return values.join(LIST_VALUE_DELIMITER);
    }

    /** Closes the row's checklist dropdown panel. */
    function closeChecklist($condRow) {
        $condRow.find(SELECTORS.COND_VALUE_CHECKLIST_PANEL).addClass(CSS.HIDDEN);
    }

    /** Sets the checklist button's text to the number of values picked. */
    function syncChecklistLabel($condRow) {
        const n = splitListValue($condRow.find(SELECTORS.COND_VALUE_SEL).val()).length;
        $condRow.find(SELECTORS.COND_VALUE_CHECKLIST_LABEL).text(n > 0 ? (n + ' selected') : 'Select values…');
    }

    /** Draws the checklist's options, ticking the values already in the text input (case-insensitive). */
    function renderChecklistOptions($condRow, items) {
        const $options = $condRow.find(SELECTORS.COND_VALUE_CHECKLIST_OPTIONS);
        const selected = splitListValue($condRow.find(SELECTORS.COND_VALUE_SEL).val())
            .map(function(v) { return v.toLowerCase(); });

        if (!items.length) {
            $options.html('<span class="mmi-cvc-empty">No values found</span>');
            return;
        }

        let html = '';
        items.forEach(function(item) {
            const checked = selected.indexOf(item.value.toLowerCase()) !== -1 ? ' checked' : '';
            // The indent is data (the term's depth), so it rides on a custom property.
            const depth   = item.depth ? ' style="--mmi-cvc-depth:' + item.depth + '"' : '';
            html += '<label class="mmi-cvc-option" data-depth="' + item.depth + '"' + depth + '><input type="checkbox" value="' + escHtml(item.value) + '"' + checked + '> <span>' + escHtml(item.label) + '</span></label>';
        });
        $options.html(html);
    }

    /**
     * Terms in tree order — each parent followed by its children, A–Z at
     * every level (the endpoint sends them A–Z) — as value items. A term whose
     * parent isn't in the list (or loops back to it) shows at the top level.
     */
    function termTreeItems(terms) {
        const ids = {};
        terms.forEach(function(t) { ids[t.id] = true; });
        const byParent = {};
        terms.forEach(function(t) {
            const parent = t.parent && ids[t.parent] && t.parent !== t.id ? t.parent : 0;
            (byParent[parent] = byParent[parent] || []).push(t);
        });
        const items = [];
        const seen  = {};
        const add   = function(t, depth) {
            seen[t.id] = true;
            const item = { value: t.name, label: decodeEntities(t.name), depth: depth, index: items.length, end: 0 };
            items.push(item);
            (byParent[t.id] || []).forEach(function(child) {
                if (!seen[child.id]) add(child, depth + 1);
            });
            item.end = items.length;
        };
        (byParent[0] || []).forEach(function(t) { add(t, 0); });
        terms.forEach(function(t) { if (!seen[t.id]) add(t, 0); });
        return items;
    }

    /**
     * The real values a WP/WC field can hold — a taxonomy's terms, or a post
     * field's / meta key's distinct values when that set is bounded. Cached
     * per endpoint+source+field; calls done(items, unsupported), items being
     * {value, label, depth, index, end} — the ones from index+1 up to end sit below
     * it (only a taxonomy has any).
     */
    function fetchFieldValues($condRow, source, field, done) {
        const ep       = endpoints($condRow);
        const cacheKey = ep.terms + '|' + ep.values + '::' + source + '::' + field;
        if (Object.prototype.hasOwnProperty.call(conditionFieldValuesCache, cacheKey)) {
            const cached = conditionFieldValuesCache[cacheKey];
            done(cached.items, cached.unsupported);
            return;
        }
        const store = function(items, unsupported) {
            conditionFieldValuesCache[cacheKey] = { items: items, unsupported: unsupported };
            done(items, unsupported);
        };
        if (source === TAXONOMY_SOURCE) {
            if (!ep.terms) { done([], true); return; }
            queuedPost(ep.ajaxUrl, { action: ep.terms, taxonomy: field, nonce: ep.nonce })
                .done(function(response) {
                    const terms = (response && response.success && response.data.terms) ? response.data.terms : [];
                    const items = termTreeItems(terms);
                    store(items, items.length === 0);
                })
                .fail(function() { done([], true); });
        } else {
            if (!ep.values) { done([], true); return; }
            queuedPost(ep.ajaxUrl, { action: ep.values, field: field, nonce: ep.nonce })
                .done(function(response) {
                    const data   = (response && response.success && response.data) ? response.data : {};
                    const values = data.values || [];
                    const items  = values.map(function(v, i) { return { value: String(v), label: String(v), depth: 0, index: i, end: i + 1 }; });
                    store(items, !!data.unsupported || !!data.truncated || items.length === 0);
                })
                .fail(function() { done([], true); });
        }
    }

    /** Swaps the text input for a select of the field's real values (equals/not equals on a WP/WC field). A current value not in the list stays as an option; an unbounded or empty set keeps the text input. */
    function loadValuePicker($condRow, source, field) {
        const $valueInput = $condRow.find(SELECTORS.COND_VALUE_SEL);
        const $select     = $condRow.find(SELECTORS.COND_VALUE_SELECT);
        fetchFieldValues($condRow, source, field, function(items, unsupported) {
            const op = $condRow.find(SELECTORS.COND_OPERATOR_SEL).val() || '';
            if (PICK_OPERATORS.indexOf(op) === -1) return; // operator changed while loading
            if (unsupported || !items.length) {
                $select.addClass(CSS.HIDDEN);
                $valueInput.show().attr('placeholder', 'Value…');
                return;
            }
            const current = String($valueInput.val() || '');
            const match   = items.find(function(item) { return item.value.toLowerCase() === current.toLowerCase(); });
            let opts = '<option value="">Select…</option>';
            if (current && match === undefined) {
                opts += `<option value="${escHtml(current)}">${escHtml(current)}</option>`;
            }
            items.forEach(function(item) {
                opts += `<option value="${escHtml(item.value)}">${TREE_INDENT.repeat(item.depth)}${escHtml(item.label)}</option>`;
            });
            $select.html(opts).val(match !== undefined ? match.value : current).prop('disabled', $valueInput.prop('disabled'));
            $valueInput.hide();
            $select.removeClass(CSS.HIDDEN);
            $condRow.data(ITEMS_DATA, items);
            syncChildrenToggle($condRow);
        });
    }

    /** Swaps the text input for a checklist of the field's real values ("is any of"/"is none of" on a WP/WC field); an unbounded or empty set keeps the delimiter-joined text input. */
    function loadFieldValuesForChecklist($condRow, source, field) {
        const $valueInput = $condRow.find(SELECTORS.COND_VALUE_SEL);
        const $checklist  = $condRow.find(SELECTORS.COND_VALUE_CHECKLIST);
        fetchFieldValues($condRow, source, field, function(items, unsupported) {
            if (unsupported || !items || !items.length) {
                closeChecklist($condRow);
                $checklist.addClass(CSS.HIDDEN);
                $valueInput.show().attr('placeholder', 'value1' + LIST_VALUE_DELIMITER + 'value2' + LIST_VALUE_DELIMITER + '…');
                return;
            }
            const op = $condRow.find(SELECTORS.COND_OPERATOR_SEL).val() || '';
            if (LIST_OPERATORS.indexOf(op) === -1) return; // operator changed while loading
            renderChecklistOptions($condRow, items);
            syncChecklistLabel($condRow);
            $valueInput.hide();
            $checklist.removeClass(CSS.HIDDEN);
            $condRow.data(ITEMS_DATA, items);
            syncChildrenToggle($condRow);
        });
    }

    /** Check or uncheck "Include child terms", keeping its look in step. */
    function setChildren($condRow, on) {
        $condRow.find(SELECTORS.COND_CHILDREN_INPUT).prop('checked', !!on);
        $condRow.find(SELECTORS.COND_CHILDREN).toggleClass(CSS.ON, !!on);
    }

    /**
     * "Include N child terms": offered on a taxonomy row once a picked term
     * has terms below it, and switched off (and hidden) once none does, so a
     * saved condition never carries a flag it can't use. Before the terms
     * load, a saved "on" stays visible so it can still be turned off.
     */
    function syncChildrenToggle($condRow) {
        const $toggle = $condRow.find(SELECTORS.COND_CHILDREN);
        if (!$toggle.length) return;
        const $input = $toggle.find(SELECTORS.COND_CHILDREN_INPUT);
        const source = $condRow.find(SELECTORS.COND_SOURCE_SEL).val() || '';
        const op     = $condRow.find(SELECTORS.COND_OPERATOR_SEL).val() || '';
        const hide   = function() {
            setChildren($condRow, false);
            $toggle.addClass(CSS.HIDDEN);
        };
        if (source !== TAXONOMY_SOURCE || CHILDREN_OPERATORS.indexOf(op) === -1) {
            hide();
            return;
        }
        const items = $condRow.data(ITEMS_DATA);
        if (!items) {
            $toggle.toggleClass(CSS.HIDDEN, !$input.prop('checked'));
            return;
        }
        const value  = String($condRow.find(SELECTORS.COND_VALUE_SEL).val() || '');
        const picked = (LIST_OPERATORS.indexOf(op) !== -1 ? splitListValue(value) : [ value.trim() ])
            .map(function(v) { return v.toLowerCase(); });
        const below = {};
        items.forEach(function(item) {
            if (picked.indexOf(item.value.toLowerCase()) === -1) return;
            for (let i = item.index + 1; i < item.end; i++) below[i] = true;
        });
        const n = Object.keys(below).length;
        if (!n) {
            hide();
            return;
        }
        $toggle.find(SELECTORS.COND_CHILDREN_LABEL).text('Include ' + n + ' child term' + (n === 1 ? '' : 's'));
        $toggle.removeClass(CSS.HIDDEN);
    }

    /* ── Reading conditions back out ────────────────────────────────────── */

    /** True when a condition row has both a Source and a Field picked. */
    function isConditionComplete($condRow) {
        return !!($condRow.find(SELECTORS.COND_SOURCE_SEL).val() && $condRow.find(SELECTORS.COND_FIELD_SEL).val());
    }

    /**
     * Every complete condition inside $scope, in row order:
     * {source, field, operator, value, case_sensitive?, include_children?, or?}. Incomplete rows are
     * skipped — callers that must not silently drop one check
     * isConditionComplete() first.
     */
    function collectConditions($scope) {
        const conditions = [];
        $scope.find(SELECTORS.CONDITION_ROW).each(function() {
            const $row = $(this);
            if (!isConditionComplete($row)) return;
            const cond = {
                source:   $row.find(SELECTORS.COND_SOURCE_SEL).val(),
                field:    $row.find(SELECTORS.COND_FIELD_SEL).val(),
                operator: $row.find(SELECTORS.COND_OPERATOR_SEL).val() || 'equals',
                value:    $row.find(SELECTORS.COND_VALUE_SEL).val() || '',
            };
            if ($row.find(SELECTORS.COND_CASE_INPUT).is(':checked')) {
                cond.case_sensitive = 1;
            }
            if ($row.find(SELECTORS.COND_CHILDREN_INPUT).is(':checked')) {
                cond.include_children = 1;
            }
            // The first row has nothing above it to join, and under "any"
            // every row is already or'd.
            if (conditions.length && isOrRow($row) && !rootOf($row).hasClass(CSS.MATCH_ANY)) {
                cond.or = 1;
            }
            conditions.push(cond);
        });
        return conditions;
    }

    /** {match_logic, conditions} for one builder root. */
    function collect($root) {
        const $ml = $root.find(SELECTORS.MATCH_LOGIC);
        return {
            match_logic: $ml.length ? ($ml.val() || 'all') : null,
            conditions:  collectConditions($root.find(SELECTORS.LIST)),
        };
    }

    /* ── Rows ────────────────────────────────────────────────────────────── */

    /** True when the row joins the one above it with "or". */
    function isOrRow($condRow) {
        return $condRow.find(SELECTORS.COND_JOIN).attr('aria-pressed') === 'true';
    }

    /** Set how a row joins the one above it: "and" (default) or "or". */
    function setJoin($condRow, or) {
        $condRow.toggleClass(CSS.ROW_OR, !!or)
            .find(SELECTORS.COND_JOIN).attr('aria-pressed', or ? 'true' : 'false').text(or ? 'or' : 'and');
    }

    /** The row <template> of $list's builder, or the page-wide #mmi-condition-row-template when the builder has none. */
    function rowTemplate($list) {
        const own = rootOf($list).children(SELECTORS.ROW_TEMPLATE)[0];
        return own || document.querySelector(SELECTORS.LEGACY_TEMPLATE);
    }

    /** Append a blank condition row to $list (from its builder's template). */
    function appendConditionRow($list) {
        const tpl = rowTemplate($list);
        if (!tpl || !tpl.content.firstElementChild) return null;
        const $row = $(tpl.content.firstElementChild.cloneNode(true));
        $row.attr(CSS.READY_ATTR, '1');
        $list.append($row);
        updateEmptyHint(rootOf($list));
        return $row;
    }

    /** Shows the builder's empty hint only while it has no condition rows. */
    function updateEmptyHint($root) {
        if (!$root.length) return;
        const n = $root.find(SELECTORS.LIST + ' ' + SELECTORS.CONDITION_ROW).length;
        $root.find(SELECTORS.EMPTY_HINT).toggleClass(CSS.HIDDEN, n > 0);
    }

    /** Restore every server-rendered saved row inside $scope not yet restored. */
    function initSavedConditions($scope) {
        $scope.find(SELECTORS.CONDITION_ROW + '[data-saved-source]:not([' + CSS.READY_ATTR + '])').each(function() {
            // Rows inside a <template> are inert clones-to-be, never live.
            if ($(this).closest('template').length) return;
            const $row = $(this);
            initConditionCascade($row, $row.data('saved-source') || '', String($row.data('saved-field') || ''),
                $row.data('saved-operator') || 'equals', String($row.data('saved-value') ?? ''));
        });
    }

    /** Replace or extend a builder's conditions with a saved set. */
    function loadConditions($root, conditions, matchLogic, replace) {
        const $list = $root.find(SELECTORS.LIST).first();
        if (replace) {
            $list.children(SELECTORS.CONDITION_ROW).remove();
        }
        let loaded = 0;
        const skipped = [];
        // Added to a builder that already has rows, an "any" set keeps its
        // meaning by becoming one or-group: (A or B) and what was there.
        const groupAny = !replace && matchLogic === 'any' && $list.children(SELECTORS.CONDITION_ROW).length > 0;
        (conditions || []).forEach(function(cond) {
            const $row = appendConditionRow($list);
            if (!$row) return;
            if (!sourceOption($row, cond.source).length) {
                // This builder doesn't offer that Source (e.g. a supplier
                // not configured here) — say so rather than load a row that
                // silently matches nothing.
                $row.remove();
                skipped.push(cond.field);
                return;
            }
            $row.find(SELECTORS.COND_CASE_INPUT).prop('checked', !!cond.case_sensitive);
            setChildren($row, cond.include_children);
            setJoin($row, groupAny ? loaded > 0 : !!cond.or);
            initConditionCascade($row, cond.source, cond.field, cond.operator || 'equals', cond.value || '');
            loaded++;
        });
        if (replace && matchLogic) {
            $root.find(SELECTORS.MATCH_LOGIC).val(matchLogic).trigger('change');
        }
        updateEmptyHint($root);
        notifyChange($root);
        return { loaded: loaded, skipped: skipped };
    }

    /* ── Passing notice beside the builder's buttons ───────────────────── */

    /** Shows a passing notice beside the builder's buttons for a few seconds. */
    function showNotice($root, text) {
        const $n = $root.find(SELECTORS.NOTICE).first();
        clearTimeout($n.data('timer'));
        $n.text(text).addClass('is-visible');
        $n.data('timer', setTimeout(function() { $n.removeClass('is-visible'); }, 6000));
    }

    /* ── Saved-conditions library ───────────────────────────────────────── */

    let librarySets = null; // one fetch per page view; reopened panels reuse it

    /** One saved condition in words, for the library list and its search. */
    function describeCondition(c, i) {
        const noValue = NO_VALUE_OPERATORS.indexOf(c.operator) !== -1;
        const value   = c.operator === PATTERN_OPERATOR ? (PATTERNS[c.value] || c.value) : '"' + c.value + '"';
        return (i > 0 && c.or ? 'or ' : '') + c.field + ' ' + (OPERATOR_WORDS[c.operator] || c.operator) + (noValue ? '' : ' ' + value)
            + (c.include_children ? ' or a child term' : '');
    }

    /** Draws the saved-conditions library, filtered by its search box and grouped, with Replace, Add and (where allowed) Delete per set. */
    function renderLibrary($root) {
        const $list   = $root.find(SELECTORS.LIBRARY_LIST);
        const term    = ($root.find(SELECTORS.LIBRARY_SEARCH).val() || '').toLowerCase();
        const context = $root.attr('data-cb-context') || '';
        const sets    = (librarySets || []).filter(function(s) {
            if (!term) return true;
            const hay = (s.group + ' ' + s.label + ' ' + s.conditions.map(describeCondition).join(' ')).toLowerCase();
            return hay.indexOf(term) !== -1;
        });

        if (!sets.length) {
            $list.html('<p class="mmi-cb-library-empty">' + (librarySets && librarySets.length ? 'No saved conditions match that search.' : 'No saved conditions anywhere yet.') + '</p>');
            return;
        }

        let html = '';
        let group = null;
        sets.forEach(function(s) {
            if (s.group !== group) {
                group = s.group;
                html += '<div class="mmi-cb-library-group">' + escHtml(group) + '</div>';
            }
            const idx     = librarySets.indexOf(s);
            const isSelf  = context && s.id === context;
            const logic   = s.conditions.length > 1 ? (s.match_logic === 'any' ? ' · any' : ' · all') : '';
            html += '<div class="mmi-cb-library-item" data-index="' + idx + '">' +
                '<div class="mmi-cb-library-text">' +
                    '<span class="mmi-cb-library-name">' + escHtml(s.label) + (isSelf ? ' <em>(this one)</em>' : '') + '</span>' +
                    '<span class="mmi-cb-library-summary">' + escHtml(s.conditions.map(describeCondition).join('; ')) +
                        ' <span class="mmi-cb-library-meta">(' + s.conditions.length + ' condition' + (s.conditions.length === 1 ? '' : 's') + logic + ')</span></span>' +
                '</div>' +
                '<button type="button" class="button button-small mmi-cb-library-apply" data-mode="replace" title="Clear this builder\'s conditions and use these">Replace</button>' +
                '<button type="button" class="button button-small mmi-cb-library-apply" data-mode="add" title="Keep this builder\'s conditions and add these">Add</button>' +
                (s.deletable ? '<button type="button" class="button-link mmi-cb-library-delete" title="Delete this saved search">Delete</button>' : '') +
            '</div>';
        });
        $list.html(html);
    }

    /** Toggles the builder's saved-conditions panel, closing any other open one. The library is fetched once per page view. */
    function openLibrary($root) {
        const $panel = $root.find(SELECTORS.LIBRARY);
        const $btn   = $root.find(SELECTORS.LIBRARY_BTN);
        const wasOpen = !$panel.hasClass(CSS.HIDDEN);
        $(SELECTORS.LIBRARY).addClass(CSS.HIDDEN);
        $(SELECTORS.LIBRARY_BTN).attr('aria-expanded', 'false');
        if (wasOpen) return;

        $panel.removeClass(CSS.HIDDEN);
        $btn.attr('aria-expanded', 'true');
        $panel.find(SELECTORS.LIBRARY_SEARCH).val('').trigger('focus');

        if (librarySets) {
            renderLibrary($root);
            return;
        }
        const $list = $panel.find(SELECTORS.LIBRARY_LIST).html('<p class="mmi-cb-library-empty">Loading…</p>');
        $.post(endpoints($root).ajaxUrl, { action: 'mmi_condition_library', nonce: $root.attr('data-cb-library-nonce') || '' })
            .done(function(response) {
                if (response && response.success) {
                    librarySets = response.data.sets || [];
                    renderLibrary($root);
                } else {
                    $list.html('<p class="mmi-cb-library-empty">' + escHtml((response && response.data && response.data.message) || 'Could not load saved conditions.') + '</p>');
                }
            })
            .fail(function() {
                $list.html('<p class="mmi-cb-library-empty">Network error — please try again.</p>');
            });
    }

    /* ── Init: restore a builder's saved rows the first time it's visible ── */

    /** Restores a builder's saved rows and its empty hint. */
    function initRoot(root) {
        const $root = $(root);
        initSavedConditions($root);
        updateEmptyHint($root);
    }

    let visibilityObserver = null;

    /** Registers a builder once: restored when it first scrolls into view, or at once when IntersectionObserver is unavailable. Builders inside a <template> are skipped. */
    function watchRoot(root) {
        if (root.hasAttribute('data-cb-watched') || $(root).closest('template').length) return;
        root.setAttribute('data-cb-watched', '1');
        updateEmptyHint($(root));
        if (!visibilityObserver) {
            initRoot(root);
            return;
        }
        visibilityObserver.observe(root);
    }

    /** Watches every builder in el (or the document), el itself included. */
    function initWithin(el) {
        const scope = el || document;
        $(scope).find(SELECTORS.ROOT).addBack(SELECTORS.ROOT).each(function() { watchRoot(this); });
    }

    /** Sets up the visibility observer and watches the page for builders added later. */
    function observe() {
        if (window.IntersectionObserver) {
            visibilityObserver = new IntersectionObserver(function(entries) {
                entries.forEach(function(entry) {
                    if (!entry.isIntersecting) return;
                    visibilityObserver.unobserve(entry.target);
                    initRoot(entry.target);
                });
            });
        }
        if (window.MutationObserver && document.body) {
            new MutationObserver(function(mutations) {
                mutations.forEach(function(m) {
                    Array.prototype.forEach.call(m.addedNodes, function(n) {
                        if (n.nodeType === 1) initWithin(n);
                    });
                });
            }).observe(document.body, { childList: true, subtree: true });
        }
    }

    /* ── Event bindings (document-delegated) ────────────────────────────── */

    let bound = false;
    /** Binds the builder's document-delegated event handlers, once. */
    function bind() {
        if (bound) return;
        bound = true;
        $(document)
            .on('click', SELECTORS.ROOT + ' ' + SELECTORS.ADD_BTN, function() {
                const $root = rootOf($(this));
                const $row  = appendConditionRow($root.find(SELECTORS.LIST).first());
                if ($row) {
                    initConditionCascade($row);
                    $row.find(SELECTORS.COND_SOURCE_SEL).trigger('focus');
                }
                notifyChange($root);
            })

            .on('click', SELECTORS.ROOT + ' ' + SELECTORS.REMOVE_BTN, function() {
                const $root = rootOf($(this));
                $(this).closest(SELECTORS.CONDITION_ROW).remove();
                updateEmptyHint($root);
                notifyChange($root);
            })

            .on('change', SELECTORS.ROOT + ' ' + SELECTORS.MATCH_LOGIC, function() {
                const $root = rootOf($(this));
                $root.toggleClass(CSS.MATCH_ANY, $(this).val() === 'any');
                notifyChange($root);
            })

            .on('change', SELECTORS.COND_SOURCE_SEL, function() {
                const $row   = $(this).closest(SELECTORS.CONDITION_ROW);
                const source = $(this).val() || '';
                updateOriginBadge($row, source);
                $row.find(SELECTORS.COND_FIELD_SEL).val('');
                $row.removeData(ITEMS_DATA);
                syncChildrenToggle($row);
                if (source) {
                    loadCascadeFields($row, source);
                } else {
                    $row.find(SELECTORS.COND_FIELD_SEL).html(`<option value="">${fieldPlaceholder('')}</option>`).prop('disabled', true);
                    $row.find(SELECTORS.COND_OPERATOR_SEL).prop('disabled', true).val('equals');
                    $row.find(SELECTORS.COND_VALUE_SEL).val('').prop('disabled', true).show();
                    $row.find(SELECTORS.COND_VALUE_SELECT).addClass(CSS.HIDDEN);
                    closeChecklist($row);
                    $row.find(SELECTORS.COND_VALUE_CHECKLIST).addClass(CSS.HIDDEN);
                }
                notifyChange($row);
            })

            .on('click', SELECTORS.COND_JOIN, function() {
                const $row = $(this).closest(SELECTORS.CONDITION_ROW);
                setJoin($row, !isOrRow($row));
                notifyChange($row);
            })

            .on('change', SELECTORS.COND_FIELD_SEL, function() {
                const $row  = $(this).closest(SELECTORS.CONDITION_ROW);
                if ($(this).val() === CUSTOM_FIELD_VALUE) {
                    // Swap in a box for typing the key; Enter or leaving it commits.
                    $(this).val('');
                    let $box = $row.find(SELECTORS.COND_FIELD_CUSTOM);
                    if (!$box.length) {
                        $box = $('<input type="text" class="mmi-cond-field-custom" placeholder="meta_key, then Enter" aria-label="Meta key">');
                        $(this).after($box);
                    }
                    $(this).addClass(CSS.HIDDEN);
                    $box.removeClass(CSS.HIDDEN).val('').trigger('focus');
                    return;
                }
                const field = $(this).val() || '';
                const $op   = $row.find(SELECTORS.COND_OPERATOR_SEL);
                const $val  = $row.find(SELECTORS.COND_VALUE_SEL);
                if (field) {
                    $op.prop('disabled', false);
                    $val.prop('disabled', false);
                    updateValueVisibility($row);
                } else {
                    $op.prop('disabled', true).val('equals');
                    $val.val('').prop('disabled', true).show();
                    $row.find(SELECTORS.COND_VALUE_SELECT).addClass(CSS.HIDDEN);
                    closeChecklist($row);
                    $row.find(SELECTORS.COND_VALUE_CHECKLIST).addClass(CSS.HIDDEN);
                    syncChildrenToggle($row);
                }
                notifyChange($row);
            })

            .on('keydown', SELECTORS.COND_FIELD_CUSTOM, function(e) {
                if (e.key === 'Enter') { e.preventDefault(); $(this).trigger('blur'); }
                if (e.key === 'Escape') { $(this).val('').trigger('blur'); }
            })

            .on('blur', SELECTORS.COND_FIELD_CUSTOM, function() {
                const $row = $(this).closest(SELECTORS.CONDITION_ROW);
                const $sel = $row.find(SELECTORS.COND_FIELD_SEL);
                // Kept as typed (meta keys and feed columns can have capitals
                // and spaces); the server only strips tags and line breaks.
                const key  = String($(this).val() || '').replace(/[\u0000-\u001f<>]/g, '').trim();
                $(this).addClass(CSS.HIDDEN);
                $sel.removeClass(CSS.HIDDEN);
                if (!key) return;
                if (!$sel.find('option').filter(function() { return this.value === key; }).length) {
                    $sel.find(`option[value="${CUSTOM_FIELD_VALUE}"]`).before(`<option value="${escHtml(key)}">Meta: ${escHtml(key)}</option>`);
                }
                $sel.val(key).trigger('change');
            })

            .on('change', SELECTORS.COND_OPERATOR_SEL, function() {
                const $row = $(this).closest(SELECTORS.CONDITION_ROW);
                updateValueVisibility($row);
                notifyChange($row);
            })

            .on('change', SELECTORS.COND_VALUE_SELECT, function() {
                const $row = $(this).closest(SELECTORS.CONDITION_ROW);
                $row.find(SELECTORS.COND_VALUE_SEL).val($(this).val());
                // Before 'input' fires the change event, so listeners read the toggle's new state.
                syncChildrenToggle($row);
                $row.find(SELECTORS.COND_VALUE_SEL).trigger('input');
            })

            .on('input', SELECTORS.COND_VALUE_SEL, function() {
                notifyChange($(this).closest(SELECTORS.CONDITION_ROW));
            })

            .on('change', SELECTORS.COND_CASE_INPUT, function() {
                notifyChange($(this).closest(SELECTORS.CONDITION_ROW));
            })

            .on('change', SELECTORS.COND_CHILDREN_INPUT, function() {
                const $row = $(this).closest(SELECTORS.CONDITION_ROW);
                setChildren($row, this.checked);
                notifyChange($row);
            })

            // Value checklist — one open at a time on the page.
            .on('click', SELECTORS.COND_VALUE_CHECKLIST_TRIGGER, function(e) {
                e.stopPropagation();
                const $condRow = $(this).closest(SELECTORS.CONDITION_ROW);
                const $panel   = $condRow.find(SELECTORS.COND_VALUE_CHECKLIST_PANEL);
                const wasOpen  = !$panel.hasClass(CSS.HIDDEN);
                $(SELECTORS.COND_VALUE_CHECKLIST_PANEL).addClass(CSS.HIDDEN);
                if (!wasOpen) {
                    $panel.removeClass(CSS.HIDDEN);
                    $panel.find(SELECTORS.COND_VALUE_CHECKLIST_SEARCH).val('').trigger('input');
                }
            })

            .on('change', SELECTORS.COND_VALUE_CHECKLIST_OPTIONS + ' input[type="checkbox"]', function() {
                const $condRow = $(this).closest(SELECTORS.CONDITION_ROW);
                const checked  = [];
                $condRow.find(SELECTORS.COND_VALUE_CHECKLIST_OPTIONS + ' input[type="checkbox"]:checked').each(function() {
                    checked.push($(this).val());
                });
                $condRow.find(SELECTORS.COND_VALUE_SEL).val(joinListValue(checked));
                syncChildrenToggle($condRow);
                $condRow.find(SELECTORS.COND_VALUE_SEL).trigger('input');
                syncChecklistLabel($condRow);
            })

            .on('input', SELECTORS.COND_VALUE_CHECKLIST_SEARCH, function() {
                const term  = $(this).val().toLowerCase();
                const $opts = $(this).closest(SELECTORS.COND_VALUE_CHECKLIST_PANEL).find(SELECTORS.COND_VALUE_CHECKLIST_OPTION);
                // A match keeps its parent terms in view, so it's clear which
                // "Accessories" it is. Walking up from the bottom, the first
                // shallower option above a shown one is its parent.
                let need = -1;
                for (let i = $opts.length - 1; i >= 0; i--) {
                    const $opt  = $opts.eq(i);
                    const depth = parseInt($opt.attr('data-depth'), 10) || 0;
                    const hit   = $opt.text().toLowerCase().indexOf(term) !== -1;
                    const show  = hit || depth < need;
                    if (show) need = depth;
                    $opt.toggle(show);
                }
            })

            // Saved-conditions library.
            .on('click', SELECTORS.ROOT + ' ' + SELECTORS.LIBRARY_BTN, function(e) {
                e.stopPropagation();
                openLibrary(rootOf($(this)));
            })

            .on('input', SELECTORS.LIBRARY_SEARCH, function() {
                renderLibrary(rootOf($(this)));
            })

            .on('click', SELECTORS.LIBRARY_APPLY, function() {
                const $root = rootOf($(this));
                const set   = (librarySets || [])[parseInt($(this).closest(SELECTORS.LIBRARY_ITEM).data('index'), 10)];
                if (!set) return;
                const result = loadConditions($root, set.conditions, set.match_logic, $(this).data('mode') === 'replace');
                $root.find(SELECTORS.LIBRARY).addClass(CSS.HIDDEN);
                $root.find(SELECTORS.LIBRARY_BTN).attr('aria-expanded', 'false');
                let msg = 'Loaded ' + result.loaded + ' condition' + (result.loaded === 1 ? '' : 's') + ' from “' + set.label + '”.';
                if (result.skipped.length) {
                    msg += ' Skipped ' + result.skipped.length + ' (' + result.skipped.join(', ') + ') — that source isn’t available here.';
                }
                showNotice($root, msg);
            })

            .on('click', SELECTORS.LIBRARY_DELETE, function(e) {
                e.stopPropagation();
                const $root = rootOf($(this));
                const set   = (librarySets || [])[parseInt($(this).closest(SELECTORS.LIBRARY_ITEM).data('index'), 10)];
                if (!set || !set.delete_action) return;
                const $btn = $(this).prop('disabled', true);
                const ep   = endpoints($root);
                $.post(ep.ajaxUrl, { action: set.delete_action, id: set.id, nonce: ep.nonce })
                    .done(function(response) {
                        if (response && response.success) {
                            librarySets.splice(librarySets.indexOf(set), 1);
                            renderLibrary($root);
                            showNotice($root, 'Deleted “' + set.label + '”.');
                        } else {
                            $btn.prop('disabled', false);
                            showNotice($root, (response && response.data && response.data.message) || 'Could not delete that saved search.');
                        }
                    })
                    .fail(function() {
                        $btn.prop('disabled', false);
                        showNotice($root, 'Network error — please try again.');
                    });
            })

            // Click outside closes an open checklist / library panel.
            .on('click', function(e) {
                if (!$(e.target).closest(SELECTORS.COND_VALUE_CHECKLIST).length) {
                    $(SELECTORS.COND_VALUE_CHECKLIST_PANEL).addClass(CSS.HIDDEN);
                }
                if (!$(e.target).closest(SELECTORS.LIBRARY).length) {
                    $(SELECTORS.LIBRARY).addClass(CSS.HIDDEN);
                    $(SELECTORS.LIBRARY_BTN).attr('aria-expanded', 'false');
                }
            })
            ;
    }

    window.MMIConditionBuilder = {
        SELECTORS,
        CHANGE_EVENT,
        bind,
        init: initWithin,
        initRoot,
        collect,
        collectConditions,
        isConditionComplete,
        appendConditionRow,
        initConditionCascade,
        initSavedConditions,
        loadConditions,
        updateEmptyHint,
        updateOriginBadge,
        updateValueVisibility,
        setJoin,
        showNotice,
        /** Drop the cached library so the next "Load saved conditions" refetches it. */
        refreshLibrary: function() { librarySets = null; },
        splitListValue,
        joinListValue,
    };

    bind();
    $(function() {
        observe();
        initWithin(document);
    });

}(jQuery));
