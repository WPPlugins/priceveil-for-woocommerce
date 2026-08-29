/**
 * PriceVeil quote-form block (editor side). Server-rendered on the front;
 * the editor shows a placeholder card plus a product-ID setting. No build
 * step — plain wp.* globals.
 */
( function ( wp ) {
	'use strict';

	var el = wp.element.createElement;
	var __ = wp.i18n.__;

	wp.blocks.registerBlockType( 'priceveil/request-form', {
		title: __( 'PriceVeil Quote Form', 'priceveil-for-woocommerce' ),
		icon: 'shield',
		category: 'woocommerce',
		description: __( 'Request-a-quote form. Leave Product ID at 0 to use the current product.', 'priceveil-for-woocommerce' ),
		attributes: {
			productId: { type: 'number', default: 0 }
		},
		edit: function ( props ) {
			var blockProps = wp.blockEditor.useBlockProps();
			return el(
				'div',
				blockProps,
				el(
					wp.blockEditor.InspectorControls,
					{},
					el(
						wp.components.PanelBody,
						{ title: __( 'Quote form', 'priceveil-for-woocommerce' ) },
						el( wp.components.TextControl, {
							label: __( 'Product ID (0 = current product)', 'priceveil-for-woocommerce' ),
							type: 'number',
							value: props.attributes.productId,
							onChange: function ( value ) {
								props.setAttributes( { productId: parseInt( value, 10 ) || 0 } );
							}
						} )
					)
				),
				el(
					'div',
					{ style: { border: '1px dashed #5a3bd0', borderRadius: '8px', padding: '16px', background: '#f6f4fb' } },
					el( 'strong', {}, __( 'PriceVeil — Request a quote form', 'priceveil-for-woocommerce' ) ),
					el( 'p', { style: { margin: '6px 0 0', color: '#646970' } },
						props.attributes.productId > 0
							? __( 'Product ID: ', 'priceveil-for-woocommerce' ) + props.attributes.productId
							: __( 'Uses the current product on product pages.', 'priceveil-for-woocommerce' ) )
				)
			);
		},
		save: function () {
			return null;
		}
	} );
}( window.wp ) );
