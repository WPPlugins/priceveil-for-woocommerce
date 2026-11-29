/**
 * PriceVeil front-end: open the quote request form in a modal, submit it over
 * admin-ajax, render the JSON feedback inline. No dependencies.
 */
( function () {
	'use strict';

	var lastFocus = null;

	function feedback( form, message, isError ) {
		var box = form.querySelector( '.qg-feedback' );
		if ( ! box ) {
			return;
		}
		box.textContent = message;
		box.classList.toggle( 'qg-feedback--error', !! isError );
		box.classList.toggle( 'qg-feedback--success', ! isError );
	}

	// A variable product is quoted by variation, and the form asks which one.
	// Where the theme's own variations form is on the page, the customer has
	// usually chosen already: copy that choice in rather than ask twice. Only
	// fields still empty are filled, so a choice made in the form is never undone.
	function copyChosenOptions( scope ) {
		var source = document.querySelector( 'form.variations_form' );
		if ( ! source ) {
			return;
		}
		Array.prototype.forEach.call( scope.querySelectorAll( 'select[data-qg-attribute]' ), function ( field ) {
			if ( field.value ) {
				return;
			}
			var name = field.getAttribute( 'data-qg-attribute' );
			var chosen = null;
			Array.prototype.forEach.call( source.querySelectorAll( 'select, input' ), function ( candidate ) {
				if ( candidate.name === name && candidate.value ) {
					chosen = candidate.value;
				}
			} );
			if ( null === chosen ) {
				return;
			}
			Array.prototype.forEach.call( field.options, function ( option ) {
				if ( option.value === chosen ) {
					field.value = chosen;
				}
			} );
		} );
	}

	function openModal( wrap ) {
		var modal = wrap.querySelector( '.qg-modal' );
		if ( ! modal ) {
			return;
		}
		copyChosenOptions( modal );
		lastFocus = wrap.querySelector( '.qg-quote-toggle' );
		modal.hidden = false;
		document.body.classList.add( 'qg-modal-open' );
		if ( lastFocus ) {
			lastFocus.setAttribute( 'aria-expanded', 'true' );
		}
		var first = modal.querySelector( 'input:not([type="hidden"]):not(.qg-hp input), textarea, select' );
		if ( first ) {
			first.focus();
		}
	}

	function closeModal( modal ) {
		modal.hidden = true;
		document.body.classList.remove( 'qg-modal-open' );
		if ( lastFocus ) {
			lastFocus.setAttribute( 'aria-expanded', 'false' );
			lastFocus.focus();
			lastFocus = null;
		}
	}

	document.addEventListener( 'click', function ( event ) {
		var toggle = event.target.closest( '.qg-quote-toggle' );
		if ( toggle ) {
			var wrap = toggle.closest( '.qg-quote-wrap' );
			if ( wrap ) {
				openModal( wrap );
			}
			return;
		}
		var closer = event.target.closest( '[data-qg-close]' );
		if ( closer ) {
			var modal = closer.closest( '.qg-modal' );
			if ( modal ) {
				closeModal( modal );
			}
		}
	} );

	document.addEventListener( 'keydown', function ( event ) {
		var open = document.querySelector( '.qg-modal:not([hidden])' );
		if ( ! open ) {
			return;
		}
		if ( 'Escape' === event.key ) {
			closeModal( open );
			return;
		}
		// Simple focus trap within the open dialog.
		if ( 'Tab' === event.key ) {
			var dialog = open.querySelector( '.qg-modal__dialog' );
			if ( ! dialog ) {
				return;
			}
			var focusable = dialog.querySelectorAll( 'a[href], button:not([disabled]), input:not([type="hidden"]):not(.qg-hp input), textarea, select, [tabindex]:not([tabindex="-1"])' );
			if ( ! focusable.length ) {
				return;
			}
			var firstEl = focusable[ 0 ];
			var lastEl = focusable[ focusable.length - 1 ];
			if ( event.shiftKey && document.activeElement === firstEl ) {
				event.preventDefault();
				lastEl.focus();
			} else if ( ! event.shiftKey && document.activeElement === lastEl ) {
				event.preventDefault();
				firstEl.focus();
			}
		}
	} );

	document.addEventListener( 'submit', function ( event ) {
		var form = event.target.closest( '.qg-quote-form' );
		if ( ! form ) {
			return;
		}
		event.preventDefault();

		var submit = form.querySelector( '.qg-quote-submit' );
		if ( submit ) {
			submit.disabled = true;
		}

		// NB: read the attribute, not form.action. The form carries a hidden
		// <input name="action"> (the admin-ajax action), and a named control
		// shadows the form's .action property — form.action would return that
		// input element, so fetch() would post to "[object HTMLInputElement]".
		var endpoint = form.getAttribute( 'action' );

		window.fetch( endpoint, {
			method: 'POST',
			credentials: 'same-origin',
			body: new window.FormData( form )
		} ).then( function ( response ) {
			return response.json();
		} ).then( function ( payload ) {
			var message = payload && payload.data && payload.data.message ? payload.data.message : '';
			if ( payload && payload.success ) {
				form.querySelectorAll( '.qg-fieldgrid, .qg-actions' ).forEach( function ( el ) {
					el.hidden = true;
				} );
				feedback( form, message, false );
				// The request is in. Anything on the page that was showing what
				// it held can put that away now.
				if ( 'function' === typeof window.CustomEvent ) {
					document.dispatchEvent( new window.CustomEvent( 'qg:quote-submitted' ) );
				}
			} else {
				feedback( form, message || 'Error', true );
				if ( submit ) {
					submit.disabled = false;
				}
			}
		} ).catch( function () {
			feedback( form, 'Error', true );
			if ( submit ) {
				submit.disabled = false;
			}
		} );
	} );
}() );
