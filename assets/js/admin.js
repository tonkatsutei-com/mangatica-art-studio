/**
 * Mangatica Art Studio 管理画面のレイアウト編集（視覚的編集）。
 *
 * - コマの枠（data-kind="panel"）とコマ内の吹き出し（data-kind="bubble"）をドラッグで移動・リサイズする。
 * - 変更は同じフォームの数値入力（data-mangatica-input）へ書き戻す（キーボード・JS なしでも編集できる）。
 * - 位置は親要素（キャンバス / コマ枠）に対する割合（%）で扱う。数値は正規化（0〜1）で保存する。
 * - DOM の組み立てに HTML 文字列を使わない（既存の要素の style と入力値を更新するだけ）。
 */
( function () {
	'use strict';

	var MIN_PERCENT = 5; // LayoutOverrides::MIN_SIZE（5%）と同じ。

	// 操作中の枠を最前面へ上げるための連番（重なった枠でも掴めるようにする）。
	var topZ = 10;

	function clamp( value, min, max ) {
		return Math.max( min, Math.min( max, value ) );
	}

	function roundPercent( value ) {
		return Math.round( value * 100 ) / 100;
	}

	/**
	 * 1 つの枠（コマまたは吹き出し）を編集可能にする。
	 *
	 * @param {HTMLFormElement} form 編集フォーム。
	 * @param {HTMLElement}     box  枠要素。
	 */
	function initBox( form, box ) {
		var kind = box.getAttribute( 'data-kind' );
		var page = box.getAttribute( 'data-page' );
		var panel = box.getAttribute( 'data-panel' );
		var parent = box.parentElement;
		if ( ! parent ) {
			return;
		}

		function input( role ) {
			var selector =
				'input[data-mangatica-input][data-kind="' +
				kind +
				'"][data-page="' +
				page +
				'"][data-panel="' +
				panel +
				'"][data-role="' +
				role +
				'"]';
			return form.querySelector( selector );
		}

		var fields = {
			x: input( 'x' ),
			y: input( 'y' ),
			w: input( 'w' ),
			h: input( 'h' ),
		};
		if ( ! fields.x || ! fields.y || ! fields.w || ! fields.h ) {
			return;
		}

		function read() {
			var x = parseFloat( fields.x.value );
			var y = parseFloat( fields.y.value );
			var w = parseFloat( fields.w.value );
			var h = parseFloat( fields.h.value );
			if ( ! isFinite( x ) || ! isFinite( y ) || ! isFinite( w ) || ! isFinite( h ) ) {
				return null;
			}
			return {
				x: clamp( x, 0, 1 ),
				y: clamp( y, 0, 1 ),
				w: clamp( w, MIN_PERCENT / 100, 1 ),
				h: clamp( h, MIN_PERCENT / 100, 1 ),
			};
		}

		function applyStyle() {
			var value = read();
			if ( ! value ) {
				return;
			}
			box.style.left = value.x * 100 + '%';
			box.style.top = value.y * 100 + '%';
			box.style.width = value.w * 100 + '%';
			box.style.height = value.h * 100 + '%';
		}

		function write( value ) {
			fields.x.value = value.x.toFixed( 4 );
			fields.y.value = value.y.toFixed( 4 );
			fields.w.value = value.w.toFixed( 4 );
			fields.h.value = value.h.toFixed( 4 );
			applyStyle();
		}

		[ 'x', 'y', 'w', 'h' ].forEach( function ( key ) {
			fields[ key ].addEventListener( 'input', applyStyle );
		} );

		function startDrag( event, resize ) {
			if ( event.button !== undefined && event.button !== 0 ) {
				return;
			}
			var rect = parent.getBoundingClientRect();
			if ( rect.width <= 0 || rect.height <= 0 ) {
				return;
			}
			var start = read();
			if ( ! start ) {
				return;
			}
			event.preventDefault();
			var originX = event.clientX;
			var originY = event.clientY;

			function onMove( moveEvent ) {
				var dx = ( ( moveEvent.clientX - originX ) / rect.width ) * 100;
				var dy = ( ( moveEvent.clientY - originY ) / rect.height ) * 100;
				var next = { x: start.x, y: start.y, w: start.w, h: start.h };
				if ( resize ) {
					next.w = clamp( roundPercent( start.w * 100 + dx ) / 100, MIN_PERCENT / 100, 1 - start.x );
					next.h = clamp( roundPercent( start.h * 100 + dy ) / 100, MIN_PERCENT / 100, 1 - start.y );
				} else {
					next.x = clamp( roundPercent( start.x * 100 + dx ) / 100, 0, 1 - start.w );
					next.y = clamp( roundPercent( start.y * 100 + dy ) / 100, 0, 1 - start.h );
				}
				write( next );
			}

			function onEnd() {
				document.removeEventListener( 'pointermove', onMove );
				document.removeEventListener( 'pointerup', onEnd );
				document.removeEventListener( 'pointercancel', onEnd );
			}

			document.addEventListener( 'pointermove', onMove );
			document.addEventListener( 'pointerup', onEnd );
			document.addEventListener( 'pointercancel', onEnd );
		}

		var handle = box.querySelector( '[data-mangatica-handle]' );

		box.addEventListener( 'pointerdown', function ( event ) {
			event.stopPropagation();
			box.style.zIndex = String( ++topZ );
			if ( handle && event.target === handle ) {
				return;
			}
			startDrag( event, false );
		} );
		if ( handle ) {
			handle.addEventListener( 'pointerdown', function ( event ) {
				event.stopPropagation();
				box.style.zIndex = String( ++topZ );
				startDrag( event, true );
			} );
		}
	}

	/**
	 * 編集フォームの全枠を初期化する。
	 *
	 * @param {HTMLFormElement} form 編集フォーム。
	 */
	function initEditor( form ) {
		var boxes = form.querySelectorAll( '[data-mangatica-box]' );
		Array.prototype.forEach.call( boxes, function ( box ) {
			initBox( form, box );
		} );
	}

	/**
	 * タブ切り替えを初期化する（[data-mangatica-tab] / [data-mangatica-tabpanel]）。
	 *
	 * JS 無効時は全パネルを表示したままにする（サーバーは hidden を付けない）。
	 */
	function initTabs() {
		var tabs = document.querySelectorAll( '[data-mangatica-tab]' );
		var panels = document.querySelectorAll( '[data-mangatica-tabpanel]' );
		if ( ! tabs.length || ! panels.length ) {
			return;
		}

		function activate( key ) {
			Array.prototype.forEach.call( tabs, function ( tab ) {
				var isActive = tab.getAttribute( 'data-mangatica-tab' ) === key;
				tab.setAttribute( 'aria-selected', isActive ? 'true' : 'false' );
				if ( isActive ) {
					tab.classList.add( 'is-active' );
				} else {
					tab.classList.remove( 'is-active' );
				}
			} );
			Array.prototype.forEach.call( panels, function ( panel ) {
				if ( panel.getAttribute( 'data-mangatica-tabpanel' ) === key ) {
					panel.removeAttribute( 'hidden' );
				} else {
					panel.setAttribute( 'hidden', 'hidden' );
				}
			} );
		}

		Array.prototype.forEach.call( tabs, function ( tab ) {
			tab.addEventListener( 'click', function ( event ) {
				var key = tab.getAttribute( 'data-mangatica-tab' );
				if ( ! key ) {
					return;
				}
				event.preventDefault();
				activate( key );
			} );
		} );

		var initial = null;
		Array.prototype.forEach.call( tabs, function ( tab ) {
			if ( null === initial && tab.getAttribute( 'aria-selected' ) === 'true' ) {
				initial = tab.getAttribute( 'data-mangatica-tab' );
			}
		} );
		if ( initial ) {
			activate( initial );
		}
	}

	/**
	 * ページ別ボタンのページングを初期化する（[data-mangatica-paging]）。
	 *
	 * 子要素の [data-mangatica-page-item] を data-per-page 件ずつ表示する。
	 * 件数が上限以下ならページングを付けない。
	 */
	function initPaging() {
		var pagers = document.querySelectorAll( '[data-mangatica-paging]' );
		Array.prototype.forEach.call( pagers, function ( pager ) {
			var items = pager.querySelectorAll( '[data-mangatica-page-item]' );
			var perPage = parseInt( pager.getAttribute( 'data-per-page' ), 10 );
			if ( ! perPage || perPage < 1 || items.length <= perPage ) {
				return;
			}
			var totalPages = Math.ceil( items.length / perPage );
			var current = 1;
			var nav = document.createElement( 'span' );
			nav.className = 'mangatica-art-studio__paging';
			var prev = document.createElement( 'button' );
			prev.type = 'button';
			prev.className = 'button button-link';
			prev.textContent = pager.getAttribute( 'data-label-prev' ) || '';
			var next = document.createElement( 'button' );
			next.type = 'button';
			next.className = 'button button-link';
			next.textContent = pager.getAttribute( 'data-label-next' ) || '';
			var label = document.createElement( 'span' );
			label.className = 'mangatica-art-studio__paging-label';

			function render() {
				Array.prototype.forEach.call( items, function ( item, index ) {
					if ( index >= ( current - 1 ) * perPage && index < current * perPage ) {
						item.removeAttribute( 'hidden' );
					} else {
						item.setAttribute( 'hidden', 'hidden' );
					}
				} );
				label.textContent = current + ' / ' + totalPages;
				prev.disabled = current <= 1;
				next.disabled = current >= totalPages;
			}

			prev.addEventListener( 'click', function () {
				if ( current > 1 ) {
					current -= 1;
					render();
				}
			} );
			next.addEventListener( 'click', function () {
				if ( current < totalPages ) {
					current += 1;
					render();
				}
			} );

			nav.appendChild( prev );
			nav.appendChild( label );
			nav.appendChild( next );
			if ( pager.parentNode ) {
				pager.parentNode.insertBefore( nav, pager.nextSibling );
			}
			render();
		} );
	}

	function boot() {
		var forms = document.querySelectorAll( '[data-mangatica-editor]' );
		Array.prototype.forEach.call( forms, function ( form ) {
			initEditor( form );
		} );
		initTabs();
		initPaging();
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', boot );
	} else {
		boot();
	}
} )();
