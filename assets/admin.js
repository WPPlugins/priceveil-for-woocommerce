/**
 * PriceVeil admin behaviour. Kept dependency-free.
 * - Support snapshot: readonly block selects itself on focus/click for copying.
 */
( function () {
	'use strict';

	document.addEventListener( 'focusin', function ( event ) {
		if ( event.target.classList && event.target.classList.contains( 'qg-snapshot' ) ) {
			event.target.select();
		}
	} );

	document.addEventListener( 'click', function ( event ) {
		if ( event.target.classList && event.target.classList.contains( 'qg-snapshot' ) ) {
			event.target.select();
		}
	} );
}() );
