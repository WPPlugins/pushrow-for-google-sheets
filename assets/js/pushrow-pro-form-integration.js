/**
 * PushRow Pro — Shared Form Integration Picker JS.
 *
 * Provides spreadsheet/tab picker UI for all form integrations
 * (Gravity Forms, WPForms, Contact Form 7, Elementor).
 *
 * Uses class-based selectors so multiple picker instances can coexist.
 * Each picker lives inside a `.pushrow-pro-picker-wrap` container.
 *
 * @package PushRowPro
 */
(function ( $ ) {
	'use strict';

	/* ─── Helpers ──────────────────────────────────────────────────── */

	function extractSpreadsheetId( input ) {
		if ( ! input ) {
			return '';
		}
		input = input.trim();
		var match = input.match( /\/spreadsheets\/d\/([a-zA-Z0-9_-]+)/ );
		if ( match ) {
			return match[1];
		}
		if ( /^[a-zA-Z0-9_-]{20,}$/.test( input ) ) {
			return input;
		}
		return input;
	}

	function getWrap( el ) {
		return $( el ).closest( '.pushrow-pro-picker-wrap' );
	}

	function ajaxUrl( $wrap ) {
		return $wrap.attr( 'data-ajax-url' ) || window.ajaxurl;
	}

	function ajaxNonce( $wrap ) {
		return $wrap.attr( 'data-nonce' ) || '';
	}

	function showStatus( $wrap, msg, type ) {
		var color = type === 'error' ? '#d63638' : ( type === 'success' ? '#00a32a' : '#2271b1' );
		$wrap.find( '.pushrow-pro-sheet-status' ).html( '<span style="color:' + color + '">' + msg + '</span>' );
	}

	function clearStatus( $wrap ) {
		$wrap.find( '.pushrow-pro-sheet-status' ).html( '' );
	}

	function getHiddenSsId( $wrap ) {
		return $wrap.find( '.pushrow-pro-hidden-ss-id' );
	}

	function getHiddenSsName( $wrap ) {
		return $wrap.find( '.pushrow-pro-hidden-ss-name' );
	}

	function getHiddenTab( $wrap ) {
		return $wrap.find( '.pushrow-pro-hidden-tab' );
	}

	function getSsId( $wrap ) {
		return getHiddenSsId( $wrap ).val() || '';
	}

	/* ─── Load Spreadsheets ────────────────────────────────────────── */

	$( document ).on( 'click', '.pushrow-pro-load-sheets', function () {
		var $wrap   = getWrap( this );
		var $btn    = $( this );
		var $select = $wrap.find( '.pushrow-pro-sheet-select' );
		var currentId = getSsId( $wrap );

		$btn.prop( 'disabled', true ).text( 'Loading…' );
		clearStatus( $wrap );

		$.post( ajaxUrl( $wrap ), {
			action: 'pushrow_pro_form_get_sheets',
			nonce:  ajaxNonce( $wrap ),
		}, function ( res ) {
			$btn.prop( 'disabled', false ).text( 'Load Sheets' );

			if ( res.success && res.data.sheets ) {
				var html = '<option value="">— Select a Spreadsheet —</option>';
				html += '<option value="__new__">+ Create New Spreadsheet</option>';

				$.each( res.data.sheets, function ( _, sheet ) {
					var sel = sheet.id === currentId ? ' selected' : '';
					html += '<option value="' + sheet.id + '" data-name="' + $( '<span>' ).text( sheet.name ).html() + '"' + sel + '>' + sheet.name + '</option>';
				} );

				$select.html( html );
				showStatus( $wrap, res.data.sheets.length + ' spreadsheet(s) loaded.', 'success' );
			} else {
				var msg = ( res.data && res.data.message ) ? res.data.message : 'Error loading spreadsheets.';
				console.error( 'PushRow Pro: Load sheets error:', msg );
				showStatus( $wrap, msg, 'error' );
			}
		} ).fail( function ( jqXHR, textStatus ) {
			$btn.prop( 'disabled', false ).text( 'Load Sheets' );
			console.error( 'PushRow Pro: Load sheets AJAX failed:', textStatus, jqXHR.responseText );
			showStatus( $wrap, 'Request failed (' + textStatus + ').', 'error' );
		} );
	} );

	/* ─── Spreadsheet Select Change ────────────────────────────────── */

	$( document ).on( 'change', '.pushrow-pro-sheet-select', function () {
		var $wrap  = getWrap( this );
		var val    = $( this ).val();
		var $opt   = $( this ).find( 'option:selected' );
		var name   = $opt.data( 'name' ) || $opt.text();

		clearStatus( $wrap );

		if ( val === '__new__' ) {
			triggerCreateSpreadsheet( $wrap );
			return;
		}

		if ( ! val ) {
			getHiddenSsId( $wrap ).val( '' );
			getHiddenSsName( $wrap ).val( '' );
			$wrap.find( '.pushrow-pro-sheet-url' ).val( '' );
			resetTabs( $wrap );
			return;
		}

		getHiddenSsId( $wrap ).val( val );
		getHiddenSsName( $wrap ).val( name );
		$wrap.find( '.pushrow-pro-sheet-url' ).val( val );

		loadTabsFor( $wrap, val );
	} );

	/* ─── Spreadsheet URL/ID Paste ─────────────────────────────────── */

	$( document ).on( 'change', '.pushrow-pro-sheet-url', function () {
		var $wrap = getWrap( this );
		var raw   = $( this ).val();
		var id    = extractSpreadsheetId( raw );

		clearStatus( $wrap );

		if ( ! id ) {
			getHiddenSsId( $wrap ).val( '' );
			getHiddenSsName( $wrap ).val( '' );
			resetTabs( $wrap );
			return;
		}

		getHiddenSsId( $wrap ).val( id );
		getHiddenSsName( $wrap ).val( id );

		var $select = $wrap.find( '.pushrow-pro-sheet-select' );
		if ( $select.find( 'option[value="' + id + '"]' ).length ) {
			$select.val( id );
			var name = $select.find( 'option:selected' ).data( 'name' ) || $select.find( 'option:selected' ).text();
			getHiddenSsName( $wrap ).val( name );
		} else {
			$select.append( '<option value="' + id + '" data-name="' + id + '">' + id + '</option>' );
			$select.val( id );
		}

		showStatus( $wrap, 'Spreadsheet ID set: ' + id, 'success' );
		loadTabsFor( $wrap, id );
	} );

	/* ─── Create New Spreadsheet ───────────────────────────────────── */

	function triggerCreateSpreadsheet( $wrap ) {
		var name = window.prompt( 'Enter a name for the new spreadsheet:' );
		if ( ! name ) {
			$wrap.find( '.pushrow-pro-sheet-select' ).val( getSsId( $wrap ) || '' );
			return;
		}

		var $select = $wrap.find( '.pushrow-pro-sheet-select' );
		$select.prop( 'disabled', true );
		showStatus( $wrap, 'Creating spreadsheet…', 'info' );

		$.post( ajaxUrl( $wrap ), {
			action: 'pushrow_pro_form_create_spreadsheet',
			nonce:  ajaxNonce( $wrap ),
			name:   name,
		}, function ( res ) {
			$select.prop( 'disabled', false );

			if ( res.success ) {
				var $opt = $( '<option></option>' )
					.val( res.data.id )
					.text( res.data.name )
					.attr( 'data-name', res.data.name );
				$select.find( 'option[value="__new__"]' ).after( $opt );
				$select.val( res.data.id );

				getHiddenSsId( $wrap ).val( res.data.id );
				getHiddenSsName( $wrap ).val( res.data.name );
				$wrap.find( '.pushrow-pro-sheet-url' ).val( res.data.id );

				setTabOptions( $wrap, [ { title: 'Sheet1' } ], 'Sheet1' );
				showStatus( $wrap, 'Spreadsheet "' + res.data.name + '" created.', 'success' );
			} else {
				window.alert( ( res.data && res.data.message ) || 'Error creating spreadsheet.' );
				$select.val( getSsId( $wrap ) || '' );
				clearStatus( $wrap );
			}
		} ).fail( function () {
			$select.prop( 'disabled', false );
			window.alert( 'An error occurred. Please try again.' );
			$select.val( getSsId( $wrap ) || '' );
			clearStatus( $wrap );
		} );
	}

	/* ─── Tab Helpers ──────────────────────────────────────────────── */

	function setTabOptions( $wrap, tabs, selected ) {
		var $tab = $wrap.find( '.pushrow-pro-tab-select' );
		var html = '';
		$.each( tabs, function ( _, t ) {
			var sel = t.title === selected ? ' selected' : '';
			html += '<option value="' + t.title + '"' + sel + '>' + t.title + '</option>';
		} );
		$tab.html( html );

		if ( selected ) {
			getHiddenTab( $wrap ).val( selected );
		} else if ( tabs.length > 0 ) {
			getHiddenTab( $wrap ).val( tabs[0].title );
		}
	}

	function resetTabs( $wrap ) {
		$wrap.find( '.pushrow-pro-tab-select' ).html( '<option value="">— Select a Tab —</option>' );
		getHiddenTab( $wrap ).val( '' );
	}

	/* ─── Load Tabs ────────────────────────────────────────────────── */

	function loadTabsFor( $wrap, spreadsheetId ) {
		if ( ! spreadsheetId || spreadsheetId === '__new__' ) {
			resetTabs( $wrap );
			return;
		}

		var $tab       = $wrap.find( '.pushrow-pro-tab-select' );
		var currentTab = getHiddenTab( $wrap ).val() || '';

		$tab.html( '<option value="">Loading…</option>' );

		$.post( ajaxUrl( $wrap ), {
			action:         'pushrow_pro_form_get_tabs',
			nonce:          ajaxNonce( $wrap ),
			spreadsheet_id: spreadsheetId,
		}, function ( res ) {
			if ( res.success && res.data.tabs ) {
				setTabOptions( $wrap, res.data.tabs, currentTab );
			} else {
				var msg = ( res.data && res.data.message ) ? res.data.message : 'Error loading tabs';
				console.error( 'PushRow Pro: Load tabs error:', msg );
				$tab.html( '<option value="">' + msg + '</option>' );
			}
		} ).fail( function ( jqXHR, textStatus ) {
			console.error( 'PushRow Pro: Load tabs AJAX failed:', textStatus, jqXHR.responseText );
			$tab.html( '<option value="">Failed (' + textStatus + ')</option>' );
		} );
	}

	$( document ).on( 'click', '.pushrow-pro-load-tabs', function () {
		var $wrap = getWrap( this );
		var id    = getSsId( $wrap );
		if ( ! id ) {
			window.alert( 'Please select a spreadsheet first.' );
			return;
		}
		loadTabsFor( $wrap, id );
	} );

	/* ─── Tab Select Change ────────────────────────────────────────── */

	$( document ).on( 'change', '.pushrow-pro-tab-select', function () {
		var $wrap = getWrap( this );
		getHiddenTab( $wrap ).val( $( this ).val() );
	} );

	/* ─── Create New Tab ───────────────────────────────────────────── */

	$( document ).on( 'click', '.pushrow-pro-create-tab', function () {
		var $wrap         = getWrap( this );
		var spreadsheetId = getSsId( $wrap );

		if ( ! spreadsheetId ) {
			window.alert( 'Please select a spreadsheet first.' );
			return;
		}

		var tabName = window.prompt( 'Enter a name for the new tab:' );
		if ( ! tabName ) {
			return;
		}

		var $btn = $( this );
		$btn.prop( 'disabled', true ).text( 'Creating…' );

		$.post( ajaxUrl( $wrap ), {
			action:         'pushrow_pro_form_create_tab',
			nonce:          ajaxNonce( $wrap ),
			spreadsheet_id: spreadsheetId,
			tab_name:       tabName,
		}, function ( res ) {
			$btn.prop( 'disabled', false ).text( '+ New Tab' );

			if ( res.success ) {
				var $tab = $wrap.find( '.pushrow-pro-tab-select' );
				$tab.append( '<option value="' + res.data.title + '">' + res.data.title + '</option>' );
				$tab.val( res.data.title );
				getHiddenTab( $wrap ).val( res.data.title );
			} else {
				window.alert( ( res.data && res.data.message ) || 'Error creating tab.' );
			}
		} ).fail( function () {
			$btn.prop( 'disabled', false ).text( '+ New Tab' );
			window.alert( 'An error occurred. Please try again.' );
		} );
	} );

	/* ─── Auto-load on page ready ──────────────────────────────────── */

	$( function () {
		$( '.pushrow-pro-picker-wrap' ).each( function () {
			var $wrap   = $( this );
			var savedId = getSsId( $wrap );
			if ( savedId ) {
				loadTabsFor( $wrap, savedId );
			}
		} );
	} );

})( jQuery );
