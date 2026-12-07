/* global custrefoAdmin, custrefoList */
( function () {
	'use strict';

	function populateList() {
		if ( typeof custrefoList === 'undefined' ) {
			return;
		}
		for ( const slot of document.querySelectorAll( '[data-custrefo-list-order]' ) ) {
			const row = custrefoList[ slot.dataset.custrefoListOrder ];
			if ( row && row.url ) {
				const link = document.createElement( 'a' );
				link.href = row.url;
				link.classList.add( 'custrefo-history-badge', 'custrefo-badge-' + row.tone );
				link.textContent = row.label;
				if ( row.hint ) {
					link.title = row.hint;
					link.setAttribute( 'aria-label', row.label + '. ' + row.hint );
				}
				slot.replaceChildren( link );
				if ( row.counts ) {
					const counts = document.createElement( 'span' );
					counts.className = 'custrefo-list-counts';
					for ( const counter of row.counts ) {
						const item = document.createElement( 'span' );
						item.className = 'custrefo-list-count custrefo-count-' + counter.style;
						item.title = counter.label;
						const icon = document.createElement( 'span' );
						icon.className = 'dashicons dashicons-' + counter.icon;
						icon.setAttribute( 'aria-hidden', 'true' );
						const label = document.createElement( 'span' );
						label.className = 'screen-reader-text';
						label.textContent = counter.label + ' ';
						item.append( icon, label, counter.value );
						counts.append( item );
					}
					slot.append( counts );
				}
			}
		}
	}

	function startPanel( panel ) {
		const notice = panel.querySelector( '[data-custrefo-message]' );
		const history = panel.querySelector( '[data-custrefo-history]' );
		const events = panel.querySelector( '[data-custrefo-events]' );
		const currentIssue = panel.querySelector( '[data-custrefo-current-issue]' );
		const later = panel.querySelector( '[data-custrefo-later]' );
		const subsequent = panel.querySelector( '[data-custrefo-subsequent]' );
		const notePreference = panel.querySelector( '[data-custrefo-note-preference]' );
		const collapsePossible = panel.querySelector( '[data-custrefo-collapse-possible]' );
		collapsePossible.checked = false;
		const exclusions = panel.querySelector( '[data-custrefo-exclusions]' );
		const excluded = panel.querySelector( '[data-custrefo-excluded]' );
		const positions = { order: [ '' ], note: [ '' ], later_order: [ '' ], later_note: [ '' ], excluded: [ '' ] };
		const next = { order: '', note: '', later_order: '', later_note: '', excluded: '' };
		let busy = false;
		let exclusionsLoaded = false;
		let laterLoaded = false;

		async function request( operation, values = {} ) {
			const group = [ 'exclude', 'restore' ].includes( operation ) ? 'pair' :
				( operation.endsWith( '_event' ) ? 'event' : 'read' );
			const body = new URLSearchParams( {
				action: custrefoAdmin.action,
				order: panel.dataset.custrefoOrder,
				operation,
				nonce: panel.dataset[ 'custrefo' + group[ 0 ].toUpperCase() + group.slice( 1 ) ],
				...values,
			} );
			const response = await fetch( custrefoAdmin.ajax, {
				method: 'POST',
				credentials: 'same-origin',
				mode: 'same-origin',
				redirect: 'error',
				cache: 'no-store',
				body,
			} );
			const payload = await response.json();
			if ( ! response.ok || ! payload.success ) {
				throw new Error( payload.data?.message || custrefoAdmin.error );
			}
			return payload.data;
		}

		function pager( group ) {
			const widget = panel.querySelector( '[data-custrefo-pager="' + group + '"]' );
			const previous = positions[ group ].length > 1;
			widget.hidden = ! previous && ! next[ group ];
			widget.querySelector( '[data-custrefo-page$="-previous"]' ).disabled = ! previous;
			widget.querySelector( '[data-custrefo-page$="-next"]' ).disabled = ! next[ group ];
		}

		function applyNotePreference() {
			const sections = panel.querySelectorAll( '.custrefo-possible-notes' );
			notePreference.hidden = sections.length === 0;
			for ( const section of sections ) {
				section.open = ! collapsePossible.checked;
			}
		}

		async function loadHistory( group, stack, focus ) {
			const token = stack[ stack.length - 1 ];
			const forward = group.startsWith( 'later_' );
			const container = forward ? subsequent : history;
			const orderGroup = forward ? 'later_order' : 'order';
			const noteGroup = forward ? 'later_note' : 'note';
			const result = await request( forward ? 'subsequent' : 'history', { cursor: token } );
			// Only the PHP view for this authenticated action supplies markup.
			container.innerHTML = result.html;
			applyNotePreference();
			if ( forward ) {
				laterLoaded = true;
			}
			if ( result.events_html !== undefined ) {
				showEvents( result.events_html, result.current_issue );
				exclusions.hidden = ! result.has_exclusions;
				if ( exclusions.hidden ) {
					exclusions.open = false;
				}
			}
			positions[ group ] = stack;
			if ( group === orderGroup ) {
				positions[ noteGroup ] = [ token ];
			}
			next[ orderGroup ] = result.next_order;
			next[ noteGroup ] = result.next_note;
			pager( orderGroup );
			pager( noteGroup );
			if ( focus ) {
				container.focus();
			}
		}

		function showEvents( html, issue ) {
			events.innerHTML = html;
			currentIssue.hidden = ! issue;
		}

		function countDescription( textarea ) {
			const count = Array.from( textarea.value ).length;
			const limit = Number( textarea.dataset.custrefoDescription );
			const field = textarea.closest( '.custrefo-event-row' );
			const counter = field.querySelector( '[data-custrefo-character-count]' );
			counter.textContent = count + ' / ' + limit;
			textarea.setAttribute( 'aria-invalid', count > limit ? 'true' : 'false' );
			return count <= limit;
		}

		async function loadExcluded( stack, focus ) {
			const result = await request( 'excluded', { cursor: stack[ stack.length - 1 ] } );
			excluded.innerHTML = result.html;
			positions.excluded = stack;
			next.excluded = result.next;
			exclusionsLoaded = true;
			pager( 'excluded' );
			if ( focus ) {
				excluded.focus();
			}
		}

		async function run( action ) {
			if ( busy ) {
				return;
			}
			busy = true;
			panel.classList.add( 'custrefo-busy' );
			notice.textContent = custrefoAdmin.busy;
			try {
				notice.textContent = ( await action() ) || '';
			} catch ( error ) {
				notice.textContent = error.message && error.name === 'Error' ? error.message : custrefoAdmin.error;
			} finally {
				panel.classList.remove( 'custrefo-busy' );
				busy = false;
				if ( ! notice.textContent ) {
					if ( later.open && ! laterLoaded ) {
						run( () => loadHistory( 'later_order', [ '' ], false ) );
					} else if ( exclusions.open && ! exclusionsLoaded ) {
						run( () => loadExcluded( [ '' ], false ) );
					}
				}
			}
		}

		async function refresh( focus ) {
			await loadHistory( 'order', [ '' ], focus );
			laterLoaded = false;
			if ( later.open ) {
				await loadHistory( 'later_order', [ '' ], false );
			}
			if ( exclusions.open ) {
				await loadExcluded( [ '' ], false );
			} else {
				exclusionsLoaded = false;
			}
		}

		panel.addEventListener( 'click', ( event ) => {
			const button = event.target.closest( 'button[data-custrefo-page], button[data-custrefo-operation]' );
			if ( ! button || ! panel.contains( button ) ) {
				return;
			}
			if ( button.dataset.custrefoPage === 'refresh' ) {
				run( () => refresh( true ) );
			} else if ( button.dataset.custrefoPage ) {
				const [ group, direction ] = button.dataset.custrefoPage.split( '-' );
				const stack = direction === 'next' ? [ ...positions[ group ], next[ group ] ] : positions[ group ].slice( 0, -1 );
				run( () => group === 'excluded' ? loadExcluded( stack, true ) : loadHistory( group, stack, true ) );
			} else {
				const operation = button.dataset.custrefoOperation;
				run( async () => {
					if ( operation === 'exclude' || operation === 'restore' ) {
						const result = await request( operation, { cursor: button.dataset.custrefoCursor } );
						await refresh( operation === 'exclude' );
						if ( operation === 'restore' ) {
							( exclusions.hidden ? history : excluded ).focus();
						}
						return result.message;
					}
					const row = button.closest( '.custrefo-event-row' );
					const value = row.querySelector( '[data-custrefo-event-type]' ).value;
					if ( ! value && operation === 'add_event' ) {
						row.querySelector( '[data-custrefo-event-type]' ).focus();
						return custrefoAdmin.choose_event;
					}
					const fields = { code: row.closest( '[data-custrefo-code]' )?.dataset.custrefoCode || value, replacement: value };
					if ( operation !== 'remove_event' ) {
						const textarea = row.querySelector( '[data-custrefo-description]' );
						if ( ! countDescription( textarea ) ) {
							textarea.focus();
							return custrefoAdmin.description_limit;
						}
						fields.description = textarea.value;
					}
					const result = await request( operation, fields );
					showEvents( result.html, result.current_issue );
					events.focus();
					return result.message;
				} );
			}
		} );

		events.addEventListener( 'change', ( event ) => {
			if ( event.target.matches( '[data-custrefo-event-type]' ) ) {
				const help = event.target.closest( '.custrefo-event-row' ).querySelector( '[data-custrefo-event-help]' );
				help.textContent = event.target.selectedOptions[ 0 ]?.dataset.help || '';
				help.hidden = ! help.textContent;
			}
		} );
		events.addEventListener( 'input', ( event ) => {
			if ( event.target.matches( '[data-custrefo-description]' ) ) {
				countDescription( event.target );
			}
		} );
		collapsePossible.addEventListener( 'change', applyNotePreference );
		later.addEventListener( 'toggle', () => {
			if ( later.open && ! laterLoaded ) {
				run( () => loadHistory( 'later_order', [ '' ], false ) );
			}
		} );
		exclusions.addEventListener( 'toggle', () => {
			if ( exclusions.open && ! exclusionsLoaded ) {
				run( () => loadExcluded( [ '' ], false ) );
			}
		} );
		run( () => loadHistory( 'order', [ '' ], false ) );
	}

	function watchProgress( view ) {
		if ( view.dataset.custrefoComplete === '1' ) {
			return;
		}
		let timer;
		let running = false;
		let done = false;
		let interval = 15000;
		function schedule() {
			clearTimeout( timer );
			if ( ! done && ! document.hidden && ! running ) {
				timer = setTimeout( poll, interval );
			}
		}
		async function poll() {
			if ( document.hidden ) {
				return;
			}
			running = true;
			try {
				const response = await fetch( custrefoAdmin.ajax, {
					method: 'POST',
					mode: 'same-origin',
					credentials: 'same-origin',
					redirect: 'error',
					cache: 'no-store',
					body: new URLSearchParams( {
						action: custrefoAdmin.action,
						operation: 'progress',
						nonce: view.dataset.custrefoProgress,
						compact: view.dataset.custrefoCompact,
					} ),
				} );
				if ( response.status === 403 ) {
					done = true;
					return;
				}
				const payload = await response.json();
				if ( ! response.ok || ! payload.success ) {
					throw new Error();
				}
				if ( view.innerHTML !== payload.data.html.trim() ) {
					view.innerHTML = payload.data.html.trim();
				}
				interval = 15000;
				done = payload.data.complete;
				if ( done && view.dataset.custrefoCompact === '1' ) {
					view.hidden = true;
				}
			} catch {
				interval = Math.min( interval * 2, 60000 );
			} finally {
				running = false;
				if ( done ) {
					document.removeEventListener( 'visibilitychange', schedule );
				}
				schedule();
			}
		}
		document.addEventListener( 'visibilitychange', schedule );
		schedule();
	}

	populateList();
	document.querySelectorAll( '[data-custrefo-progress]' ).forEach( watchProgress );
	const panel = document.querySelector( '.custrefo-panel' );
	if ( panel ) {
		startPanel( panel );
	}
} )();
