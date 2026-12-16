/**
 * Term select: every <select class="mmi-term-select"> opens a searchable list, indented as a tree where its terms have parents.
 *
 * For any select whose options are terms (a category, a brand, a campaign). The <select> itself stays the
 * control: it shows and holds the value, posts with its form and fires its own change event, so a script (or
 * React) that fills it, reads it or sets it needs no change. Only the list it opens is replaced.
 *
 * The list is flat unless the data has levels. They come from the terms' own parents, in the markup: data-depth="1"
 * on an <option>, or the level-1 class wp_dropdown_categories() writes. Never add a level the data doesn't hold.
 * Options must be in tree order, a parent before its children (PHP: MMI_Taxonomy_Filter_Handler::tree()). An
 * <optgroup> is a heading over its options, not their parent: no arrow, no indent. data-keywords on an <option>
 * holds other words that find it. A long tree opens with its branches closed; a search looks through all of
 * it, by a term's own words and its parents', and keeps the parents of a match in view.
 *
 * Listeners are on the document, so selects drawn later work without a call. A <select multiple> has no closed
 * state to open from, so it gets a button: call MMITermSelect.enhance( root ) after drawing one, and
 * MMITermSelect.refresh( select ) after setting its value from a script.
 *
 * A touch keeps the phone's own picker. Styles: mmi-suite-common.css, "Dropdown lists".
 */
( function () {
	'use strict';

	if ( window.MMITermSelect ) {
		return;
	}

	const SELECTORS = {
		select: 'select.mmi-term-select',
		single: 'select.mmi-term-select:not([multiple])',
		multiple: 'select.mmi-term-select[multiple]',
		dialog: 'dialog, [role="dialog"]',
		row: '.mmi-ts-row',
		toggle: '.mmi-ts-toggle',
	};
	const CSS = {
		panel: 'mmi-ts-panel',
		search: 'mmi-ts-search',
		list: 'mmi-ts-list',
		row: 'mmi-ts-row',
		toggle: 'mmi-ts-toggle',
		label: 'mmi-ts-label',
		check: 'mmi-ts-check',
		empty: 'mmi-ts-empty',
		active: 'is-active',
		selected: 'is-selected',
		parent: 'is-parent',
		context: 'is-context',
		heading: 'is-heading',
		open: 'is-open',
		native: 'mmi-ts-native',
		button: 'mmi-ts-button',
	};
	const MESSAGES = {
		search: 'Search…',
		none: 'Nothing matches “%q%”',
		empty: 'Nothing to choose from',
		expand: 'Show what is under %t%',
		choose: 'Choose…',
		count: '%n% selected',
	};
	const THRESHOLDS = {
		openBranches: 100, // a tree with more choices than this opens with its branches closed
		minWidth: 280,
		maxWidth: 520,
		maxHeight: 420,
		minHeight: 200,
		gap: 4, // between the select and the panel
		edge: 8, // kept clear of the window's edge
		touchMs: 1000, // a mousedown this soon after a touch is the browser's own echo of it
	};
	const OPEN_KEYS = [ ' ', 'ArrowDown', 'ArrowUp', 'F4' ];

	const fill = ( tpl, vars ) => Object.entries( vars ).reduce( ( s, [ k, v ] ) => s.split( `%${ k }%` ).join( v ), tpl );
	/** Lower case, accents off, so "beyonce" finds "Beyoncé". */
	const plain = ( s ) => String( s ).normalize( 'NFD' ).replace( /[̀-ͯ]/g, '' ).toLowerCase();

	/** An element with a class name, attributes and children. */
	function el( tag, className, attrs, children ) {
		const node = document.createElement( tag );
		node.className = className;
		Object.entries( attrs || {} ).forEach( ( [ k, v ] ) => node.setAttribute( k, v ) );
		node.append( ...( children || [] ) );
		return node;
	}

	let state = null; // the open list: { select, anchor, panel, search, list, rows, shown, active, closed, watcher }
	let lastTouch = 0;
	let ids = 0;

	/* ── Reading the select ── */

	/** An option's level: data-depth, else WordPress's level-N class. */
	function depthOf( option ) {
		const level = /(?:^|\s)level-(\d+)/.exec( option.className );
		return parseInt( option.dataset.depth || ( level ? level[ 1 ] : '0' ), 10 ) || 0;
	}

	/**
	 * Items in tree order ({ text, depth }) with their place in the tree added: parent (a row's index, -1 at the top),
	 * kids (whether it has any), own (its text to search) and path (its parents', its own and its keywords). A heading's
	 * options (grouped) have it as their parent, so a search keeps it over them, but it has no kids: it never folds.
	 */
	function linkRows( items ) {
		const rows = [];
		const trail = []; // the row index last seen at each level
		let heading = -1;
		items.forEach( ( item ) => {
			const depth = Math.min( item.depth, trail.length ); // a level that skips one hangs under the last parent there is
			if ( ! item.grouped ) {
				heading = item.heading ? rows.length : -1;
			}
			const parent = depth > 0 ? trail[ depth - 1 ] : ( item.grouped ? heading : -1 );
			const own = plain( item.text );
			trail.length = depth;
			if ( ! item.heading ) {
				trail.push( rows.length );
			}
			if ( depth > 0 ) {
				rows[ parent ].kids = true;
			}
			const words = item.keywords ? `${ own } ${ plain( item.keywords ) }` : own;
			rows.push( { ...item, depth, parent, kids: false, own, path: parent >= 0 ? `${ rows[ parent ].path } ${ words }` : words } );
		} );
		return rows;
	}

	/** The rows a search keeps: Map of row index → whether it is there only as the parent of a match. */
	function matchRows( rows, query ) {
		const words = plain( query ).split( /\s+/ ).filter( Boolean );
		const hit = rows.map( ( r ) => words.every( ( w ) => r.path.includes( w ) ) );
		const keep = new Set();
		hit.forEach( ( on, i ) => {
			for ( let p = on ? i : -1; p >= 0 && ! keep.has( p ); p = rows[ p ].parent ) {
				keep.add( p );
			}
		} );
		return new Map( rows.map( ( r, i ) => [ i, ! hit[ i ] ] ).filter( ( [ i ] ) => keep.has( i ) ) );
	}

	/** The select's options as rows. An <optgroup> is a heading: a row without an option. */
	function readRows( select ) {
		const items = [];
		const add = ( option, grouped ) => items.push( { option, text: option.text.trim(), depth: depthOf( option ), keywords: option.dataset.keywords, grouped } );
		Array.from( select.children ).forEach( ( child ) => {
			if ( child.hidden ) {
				return;
			}
			if ( child.tagName === 'OPTGROUP' ) {
				items.push( { option: null, text: child.label, depth: 0, heading: true } );
				Array.from( child.children ).filter( ( o ) => ! o.hidden ).forEach( ( o ) => add( o, true ) );
			} else if ( child.tagName === 'OPTION' ) {
				add( child, false );
			}
		} );
		return linkRows( items );
	}

	/** Rows whose branch is closed at first: every parent of a long tree, except those above a selected choice. */
	function closedAtFirst( rows ) {
		if ( rows.length <= THRESHOLDS.openBranches ) {
			return new Set();
		}
		const closed = new Set( rows.map( ( r, i ) => ( r.kids ? i : -1 ) ).filter( ( i ) => i >= 0 ) );
		rows.filter( ( r ) => r.option && r.option.selected ).forEach( ( r ) => {
			for ( let p = r.parent; p >= 0; p = rows[ p ].parent ) {
				closed.delete( p );
			}
		} );
		return closed;
	}

	/* ── Drawing the list ── */

	/** The rows to show, as matchRows() gives them: a search's matches, else every row whose branch is open. */
	function visibleRows() {
		const { rows, closed } = state;
		if ( state.search.value.trim() ) {
			return matchRows( rows, state.search.value );
		}
		const shown = new Map();
		rows.forEach( ( r, i ) => {
			if ( r.parent < 0 || ( shown.has( r.parent ) && ! closed.has( r.parent ) ) ) {
				shown.set( i, false );
			}
		} );
		return shown;
	}

	/** One row's element. */
	function drawRow( row, index, context, searching ) {
		const { select, closed, tree } = state;
		if ( row.heading ) {
			return el( 'div', `${ CSS.row } ${ CSS.heading }`, { role: 'presentation', 'data-index': index }, [ el( 'span', CSS.label, {}, [ row.text ] ) ] );
		}
		const selected = !! row.option && row.option.selected;
		const node = el( 'div', CSS.row, { id: `${ state.list.id }-${ index }`, role: tree ? 'treeitem' : 'option', 'data-index': index, 'aria-selected': String( selected ) } );
		node.classList.toggle( CSS.selected, selected );
		node.classList.toggle( CSS.parent, row.kids );
		node.classList.toggle( CSS.context, context );
		if ( ! row.option || row.option.disabled ) {
			node.setAttribute( 'aria-disabled', 'true' );
		}
		if ( tree ) {
			node.setAttribute( 'aria-level', String( row.depth + 1 ) );
			node.style.setProperty( '--mmi-ms-depth', String( row.depth ) );
			// <i>, not <span>: WordPress floats a [role="treeitem"] span[aria-hidden] over the text and stops its clicks.
			const toggle = el( 'i', CSS.toggle, { 'aria-hidden': 'true' } );
			if ( row.kids ) {
				node.setAttribute( 'aria-expanded', String( searching || ! closed.has( index ) ) );
				toggle.title = fill( MESSAGES.expand, { t: row.text } );
			}
			node.append( toggle );
		}
		if ( select.multiple && row.option ) {
			node.append( el( 'i', CSS.check, { 'aria-hidden': 'true' } ) );
		}
		node.append( el( 'span', CSS.label, {}, [ row.text ] ) );
		return node;
	}

	/** Draws the rows that pass the search, keeping the marked row when it is still there. */
	function draw() {
		const query = state.search.value.trim();
		state.shown = visibleRows();
		const nodes = Array.from( state.shown, ( [ i, context ] ) => drawRow( state.rows[ i ], i, context, query !== '' ) );
		if ( ! nodes.length ) {
			nodes.push( el( 'div', CSS.empty, { role: 'presentation' }, [ query ? fill( MESSAGES.none, { q: query } ) : MESSAGES.empty ] ) );
		}
		state.list.replaceChildren( ...nodes );
		mark( state.shown.has( state.active ) && ! state.shown.get( state.active ) ? state.active : firstMatch( query ) );
	}

	const canPick = ( i ) => !! state.rows[ i ].option && ! state.rows[ i ].option.disabled;

	/** The row to mark after a search: the first whose own words start with it, else hold it, else any match. */
	function firstMatch( query ) {
		const q = plain( query );
		const pickable = Array.from( state.shown.keys() ).filter( ( i ) => canPick( i ) && ! state.shown.get( i ) );
		const by = ( test ) => pickable.find( ( i ) => test( state.rows[ i ].own ) );
		return by( ( own ) => own.startsWith( q ) ) ?? by( ( own ) => own.includes( q ) ) ?? pickable[ 0 ] ?? -1;
	}

	/** Marks the row the arrow keys are on and scrolls it into the list's view. */
	function mark( index ) {
		state.list.querySelector( `.${ CSS.active }` )?.classList.remove( CSS.active );
		state.active = index;
		const node = index >= 0 ? document.getElementById( `${ state.list.id }-${ index }` ) : null;
		if ( ! node ) {
			state.search.removeAttribute( 'aria-activedescendant' );
			return;
		}
		node.classList.add( CSS.active );
		state.search.setAttribute( 'aria-activedescendant', node.id );
		node.scrollIntoView( { block: 'nearest' } );
	}

	/** Moves the mark by steps rows, stopping at either end. */
	function move( steps ) {
		const order = Array.from( state.shown.keys() ).filter( canPick );
		if ( order.length ) {
			const at = order.indexOf( state.active );
			mark( order[ Math.max( 0, Math.min( order.length - 1, at + steps ) ) ] );
		}
	}

	/** Opens or closes a branch (want: true opens, false closes, undefined flips). */
	function toggleBranch( index, want ) {
		const row = state.rows[ index ];
		if ( ! row || ! row.kids || state.search.value.trim() ) {
			return false;
		}
		const open = want === undefined ? state.closed.has( index ) : want;
		if ( open === ! state.closed.has( index ) ) {
			return false;
		}
		state.closed[ open ? 'delete' : 'add' ]( index );
		const top = state.list.scrollTop;
		state.active = canPick( index ) ? index : state.active;
		draw();
		state.list.scrollTop = top;
		return true;
	}

	/* ── Choosing ── */

	/** The select's own events, as if its native list had been used. */
	function fireChange( select ) {
		select.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		select.dispatchEvent( new Event( 'change', { bubbles: true } ) );
	}

	/** Takes a row: a multiple select ticks it and stays open; any other takes the value and closes. */
	function choose( index ) {
		const row = state.rows[ index ];
		if ( ! row || ! canPick( index ) ) {
			return;
		}
		const { select } = state;
		if ( select.multiple ) {
			row.option.selected = ! row.option.selected;
			state.active = index;
			draw();
			fireChange( select );
			refresh( select );
			return;
		}
		const changed = ! row.option.selected;
		close( true ); // first: a change handler may redraw or remove the select
		if ( changed ) {
			select.selectedIndex = row.option.index;
			fireChange( select );
		}
	}

	/* ── Opening, placing and closing ── */

	/** Puts the panel under the select, or above it when there is more room there; closes it once the select is gone. */
	function place() {
		if ( ! state ) {
			return;
		}
		const box = state.anchor.getBoundingClientRect();
		const { gap, edge, minWidth, maxWidth, maxHeight, minHeight } = THRESHOLDS;
		if ( ! state.anchor.isConnected || ! box.width || box.bottom < 0 || box.top > window.innerHeight ) {
			close( false );
			return;
		}
		const width = Math.min( Math.max( box.width, minWidth ), Math.max( box.width, maxWidth ), window.innerWidth - 2 * edge );
		const below = window.innerHeight - box.bottom - gap - edge;
		const above = box.top - gap - edge;
		const up = below < minHeight && above > below;
		const set = ( name, px ) => state.panel.style.setProperty( name, `${ Math.round( px ) }px` );
		set( '--mmi-ts-width', width );
		set( '--mmi-ts-left', Math.max( edge, Math.min( box.left, window.innerWidth - width - edge ) ) );
		set( '--mmi-ts-height', Math.min( up ? above : below, maxHeight ) );
		set( '--mmi-ts-top', up ? box.top - gap - state.panel.offsetHeight : box.bottom + gap );
	}

	/** Opens a select's list, with a first letter already typed when it was opened by typing. */
	function open( select, typed ) {
		if ( state ) {
			close( false );
		}
		if ( select.disabled ) {
			return;
		}
		const anchor = select.multiple ? select.nextElementSibling : select;
		const rows = readRows( select );
		const tree = rows.some( ( r ) => r.depth > 0 );
		const id = `mmi-ts-${ ++ids }`;
		const name = select.getAttribute( 'aria-label' ) || ( select.labels && select.labels[ 0 ] && select.labels[ 0 ].firstChild ? select.labels[ 0 ].firstChild.textContent.trim() : '' );
		const search = el( 'input', CSS.search, {
			type: 'search', role: 'combobox', autocomplete: 'off', spellcheck: 'false', placeholder: select.dataset.searchPlaceholder || MESSAGES.search,
			'aria-label': name ? `${ MESSAGES.search } ${ name }` : MESSAGES.search, 'aria-autocomplete': 'list', 'aria-expanded': 'true', 'aria-haspopup': tree ? 'tree' : 'listbox', 'aria-controls': id,
		} );
		const list = el( 'div', CSS.list, { id, role: tree ? 'tree' : 'listbox' } );
		if ( select.multiple ) {
			list.setAttribute( 'aria-multiselectable', 'true' );
		}
		const panel = el( 'div', CSS.panel, {}, [ search, list ] );
		state = { select, anchor, panel, search, list, rows, tree, shown: new Map(), active: rows.findIndex( ( r ) => r.option && r.option.selected ), closed: closedAtFirst( rows ) };
		search.value = typed || '';

		// In the modal it was opened from, so the modal's focus handling counts it as inside; a popover is drawn over
		// everything wherever it sits.
		( select.closest( SELECTORS.dialog ) || document.body ).append( panel );
		if ( typeof panel.showPopover === 'function' ) {
			panel.setAttribute( 'popover', 'manual' );
			panel.showPopover();
		}
		anchor.classList.add( CSS.open );
		wirePanel();
		draw();
		place();
		search.focus( { preventScroll: true } );
		mark( state.active ); // again now that the panel has its height

		// A script that refills or disables the select while it is open.
		state.watcher = new MutationObserver( () => {
			if ( select.disabled || ! select.isConnected ) {
				close( false );
				return;
			}
			state.rows = readRows( select );
			state.closed = closedAtFirst( state.rows );
			state.active = -1;
			draw();
		} );
		state.watcher.observe( select, { childList: true, subtree: true, attributes: true, attributeFilter: [ 'disabled' ] } );
	}

	/** Closes the open list; refocus puts the keyboard back on the select. */
	function close( refocus ) {
		if ( ! state ) {
			return;
		}
		const { anchor, panel, watcher } = state;
		state = null; // first: removing the panel fires its focusout
		watcher?.disconnect();
		anchor.classList.remove( CSS.open );
		if ( refocus && anchor.isConnected ) {
			anchor.focus( { preventScroll: true } );
		}
		panel.remove();
	}

	/** The panel's own events. None reach the page: a menu or modal around the select would read them as clicks outside it. */
	function wirePanel() {
		const { panel, search, list } = state;
		const rowOf = ( e ) => {
			const node = e.target.closest( SELECTORS.row );
			return node ? Number( node.dataset.index ) : -1;
		};
		[ 'mousedown', 'mouseup', 'click', 'input', 'change', 'keyup', 'keypress' ].forEach( ( type ) => panel.addEventListener( type, ( e ) => e.stopPropagation() ) );
		list.addEventListener( 'mousedown', ( e ) => e.preventDefault() ); // the search box keeps the focus
		list.addEventListener( 'click', ( e ) => {
			const index = rowOf( e );
			if ( index < 0 || ( ( e.target.closest( SELECTORS.toggle ) || ! state.rows[ index ].option ) && toggleBranch( index ) ) ) {
				return;
			}
			choose( index );
		} );
		list.addEventListener( 'mousemove', ( e ) => {
			const index = rowOf( e );
			if ( index >= 0 && index !== state.active && canPick( index ) ) {
				mark( index );
			}
		} );
		search.addEventListener( 'input', () => {
			state.active = -1;
			draw();
			place();
		} );
		search.addEventListener( 'keydown', onSearchKey );
		panel.addEventListener( 'focusout', ( e ) => {
			// A multiple select's own button closes the list itself, on its click.
			if ( state && e.relatedTarget && ! panel.contains( e.relatedTarget ) && e.relatedTarget !== state.anchor ) {
				close( false );
			}
		} );
	}

	/** Keys in the search box: arrows move, right and left open and close a branch, Enter takes, Escape closes. */
	function onSearchKey( e ) {
		const page = 10;
		const steps = { ArrowDown: 1, ArrowUp: -1, PageDown: page, PageUp: -page }[ e.key ];
		if ( e.isComposing ) {
			return;
		}
		if ( e.key === 'Tab' ) {
			close( true ); // the browser then moves on from the select
			return;
		}
		e.stopPropagation();
		if ( steps ) {
			e.preventDefault();
			move( steps );
		} else if ( e.key === 'Enter' ) {
			e.preventDefault();
			choose( state.active );
		} else if ( e.key === 'Escape' ) {
			e.preventDefault();
			close( true );
		} else if ( ( e.key === 'ArrowRight' || e.key === 'ArrowLeft' ) && state.active >= 0 && ! state.search.value ) {
			e.preventDefault();
			if ( ! toggleBranch( state.active, e.key === 'ArrowRight' ) && e.key === 'ArrowLeft' && state.rows[ state.active ].parent >= 0 && canPick( state.rows[ state.active ].parent ) ) {
				mark( state.rows[ state.active ].parent );
			}
		}
	}

	/* ── Multiple selects ── */

	/** Puts a multiple select's choices on its button. */
	function refresh( select ) {
		const button = select.nextElementSibling;
		if ( ! button || ! button.classList.contains( CSS.button ) ) {
			return;
		}
		const picked = Array.from( select.selectedOptions ).map( ( o ) => o.text.trim() );
		const hint = Array.from( select.options ).find( ( o ) => o.value === '' ); // "Select a taxonomy first…"
		button.textContent = picked.length > 1 ? fill( MESSAGES.count, { n: picked.length } ) : picked[ 0 ] || ( hint ? hint.text.trim() : MESSAGES.choose );
		button.title = picked.join( ', ' );
		button.disabled = select.disabled;
	}

	/** Gives every multiple term select under root its button, once. */
	function enhance( root ) {
		( root || document ).querySelectorAll( SELECTORS.multiple ).forEach( ( select ) => {
			if ( ! select.classList.contains( CSS.native ) ) {
				const button = el( 'button', CSS.button, { type: 'button', 'aria-haspopup': 'listbox' } );
				const label = select.getAttribute( 'aria-label' );
				if ( label ) {
					button.setAttribute( 'aria-label', label );
				}
				select.classList.add( CSS.native );
				select.tabIndex = -1;
				select.after( button );
				button.addEventListener( 'click', () => ( state && state.select === select ? close( true ) : open( select ) ) );
				// Its options and disabled state follow the select; a value set by a script needs refresh().
				new MutationObserver( () => refresh( select ) ).observe( select, { childList: true, attributes: true, attributeFilter: [ 'disabled' ] } );
				select.addEventListener( 'change', () => refresh( select ) );
				select.addEventListener( 'focus', () => button.focus() ); // its <label>, or a script pointing at a missing choice
			}
			refresh( select );
		} );
	}

	/* ── Page-wide listeners ── */

	document.addEventListener( 'touchstart', () => {
		lastTouch = Date.now();
	}, { capture: true, passive: true } );

	document.addEventListener( 'mousedown', ( e ) => {
		const target = e.target instanceof Element ? e.target : null;
		const select = target && target.closest( SELECTORS.single );
		if ( select && e.button === 0 && ! select.disabled && Date.now() - lastTouch > THRESHOLDS.touchMs ) {
			e.preventDefault(); // keeps the browser's own list shut
			if ( state && state.select === select ) {
				close( true );
			} else {
				open( select );
			}
			return;
		}
		if ( state && ! state.panel.contains( target ) && ! state.anchor.contains( target ) ) {
			close( false );
		}
	}, true );

	document.addEventListener( 'keydown', ( e ) => {
		const select = e.target instanceof Element && e.target.matches( SELECTORS.single ) ? e.target : null;
		const typed = e.key.length === 1 && e.key !== ' ';
		if ( ! select || select.disabled || e.ctrlKey || e.metaKey || ( e.altKey && typed ) || ! ( typed || OPEN_KEYS.includes( e.key ) ) ) {
			return;
		}
		e.preventDefault();
		open( select, typed ? e.key : '' );
	}, true );

	window.addEventListener( 'resize', place );
	document.addEventListener( 'scroll', ( e ) => {
		if ( state && ! state.panel.contains( e.target ) ) {
			place();
		}
	}, { capture: true, passive: true } );

	window.MMITermSelect = {
		enhance,
		refresh,
		/** For a list drawn some other way: the indexes of the items ({ text, depth } in tree order) a search keeps. */
		search: ( items, query ) => new Set( matchRows( linkRows( items ), query ).keys() ),
	};

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', () => enhance() );
	} else {
		enhance();
	}
}() );
