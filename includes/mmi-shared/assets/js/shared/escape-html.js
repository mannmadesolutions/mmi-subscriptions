/**
 * Canonical HTML-content escape, shared across the MMI Suite.
 *
 * The one place this behavior is decided: null/undefined give '', and &, <,
 * >, " and ' are all escaped. Every plugin's local escapeHtml()/escHtml()/
 * esc() delegates to it, so a correction only has to happen here.
 *
 * Deliberately NOT consolidated with the plugins' escAttr() helpers —
 * that name covers two genuinely different jobs in different plugins (a
 * quote-only partial escape in one, a full content escape in another) and
 * merging them would silently change behavior at call sites nobody has
 * re-verified against.
 */
window.MMIEscapeHtml = function (str) {
    if (str === null || str === undefined) {
        return '';
    }
    return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
};
