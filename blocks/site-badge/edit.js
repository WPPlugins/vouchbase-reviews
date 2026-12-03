/**
 * Vouchbase site badge block - editor script (0.9.8, D-S234-3 / D-S234-9).
 *
 * Hand-written ES5 against the wp.* globals, no build step. The preview is
 * ServerSideRender of the block's own render callback, so what the editor
 * shows is the same <a><img> the front end gets - there is no second
 * renderer. Option names mirror the image-URL parameters (shape, theme,
 * count, bg, border, r, size, target), as on the Vouchbase dashboard.
 */
( function ( wp ) {
	var registerBlockType = wp.blocks.registerBlockType;
	var el = wp.element.createElement;
	var Fragment = wp.element.Fragment;
	var InspectorControls = wp.blockEditor.InspectorControls;
	var useBlockProps = wp.blockEditor.useBlockProps;
	var PanelBody = wp.components.PanelBody;
	var SelectControl = wp.components.SelectControl;
	var TextControl = wp.components.TextControl;
	var ServerSideRender = wp.serverSideRender;
	var __ = wp.i18n.__;

	var PRESETS = {
		compact: { measure: 'height', s: 28, m: 36, l: 48, min: 24, max: 108 },
		inline: { measure: 'height', s: 24, m: 32, l: 40, min: 20, max: 96 },
		square: { measure: 'width', s: 96, m: 120, l: 160, min: 80, max: 360 }
	};

	function sizeHelp( shape ) {
		var p = PRESETS[ shape ] || PRESETS.compact;
		return (
			( p.measure === 'width' ? __( 'Width', 'vouchbase-reviews' ) : __( 'Height', 'vouchbase-reviews' ) ) +
			' ' + p.min + '-' + p.max + ' px. S ' + p.s + ', M ' + p.m + ', L ' + p.l + '. ' +
			__( 'Blank = M.', 'vouchbase-reviews' )
		);
	}

	registerBlockType( 'vouchbase/site-badge', {
		edit: function ( props ) {
			var a = props.attributes;
			var set = props.setAttributes;
			var blockProps = useBlockProps();
			var isSquare = a.shape === 'square';

			return el(
				Fragment,
				null,
				el(
					InspectorControls,
					null,
					el(
						PanelBody,
						{ title: __( 'Badge', 'vouchbase-reviews' ), initialOpen: true },
						el( SelectControl, {
							label: __( 'Shape', 'vouchbase-reviews' ),
							value: a.shape,
							options: [
								{ value: 'compact', label: __( 'Compact - score and count on one line', 'vouchbase-reviews' ) },
								{ value: 'inline', label: __( 'Inline - score only, for header rows', 'vouchbase-reviews' ) },
								{ value: 'square', label: __( 'Square - score, V row and count', 'vouchbase-reviews' ) }
							],
							onChange: function ( v ) {
								var next = { shape: v, count: '', size: '' };
								if ( v === 'square' && a.r === 'pill' ) {
									next.r = '6';
								}
								set( next );
							}
						} ),
						el( SelectControl, {
							label: __( 'Theme', 'vouchbase-reviews' ),
							value: a.theme,
							options: [
								{ value: 'light', label: __( 'Light', 'vouchbase-reviews' ) },
								{ value: 'dark', label: __( 'Dark', 'vouchbase-reviews' ) },
								{ value: 'mono', label: __( 'Mono', 'vouchbase-reviews' ) }
							],
							onChange: function ( v ) { set( { theme: v } ); }
						} ),
						el( SelectControl, {
							label: __( 'Review count', 'vouchbase-reviews' ),
							value: a.count,
							options: [
								{ value: '', label: __( 'Shape default', 'vouchbase-reviews' ) },
								{ value: '1', label: __( 'Show', 'vouchbase-reviews' ) },
								{ value: '0', label: __( 'Hide', 'vouchbase-reviews' ) }
							],
							onChange: function ( v ) { set( { count: v } ); }
						} ),
						el( TextControl, {
							label: __( 'Size (px)', 'vouchbase-reviews' ),
							type: 'number',
							value: a.size,
							help: sizeHelp( a.shape ),
							onChange: function ( v ) { set( { size: v } ); }
						} )
					),
					el(
						PanelBody,
						{ title: __( 'Style', 'vouchbase-reviews' ), initialOpen: false },
						el( SelectControl, {
							label: __( 'Background', 'vouchbase-reviews' ),
							value: a.bg,
							options: [
								{ value: 'theme', label: __( 'Filled', 'vouchbase-reviews' ) },
								{ value: 'none', label: __( 'Transparent', 'vouchbase-reviews' ) }
							],
							onChange: function ( v ) { set( { bg: v } ); }
						} ),
						el( SelectControl, {
							label: __( 'Border', 'vouchbase-reviews' ),
							value: a.border,
							options: [
								{ value: 'theme', label: __( 'Default', 'vouchbase-reviews' ) },
								{ value: 'none', label: __( 'None', 'vouchbase-reviews' ) },
								{ value: 'accent', label: __( 'Your accent (confirmed brand kit)', 'vouchbase-reviews' ) }
							],
							onChange: function ( v ) { set( { border: v } ); }
						} ),
						el( SelectControl, {
							label: __( 'Corners', 'vouchbase-reviews' ),
							value: a.r,
							options: [
								{ value: '0', label: __( 'Square', 'vouchbase-reviews' ) },
								{ value: '6', label: __( 'Rounded', 'vouchbase-reviews' ) },
								{ value: '12', label: __( 'Rounder', 'vouchbase-reviews' ) },
								{ value: 'pill', label: __( 'Pill', 'vouchbase-reviews' ), disabled: isSquare }
							],
							onChange: function ( v ) { set( { r: v } ); }
						} ),
						el( SelectControl, {
							label: __( 'Link', 'vouchbase-reviews' ),
							value: a.target,
							options: [
								{ value: 'same', label: __( 'Same tab', 'vouchbase-reviews' ) },
								{ value: 'new', label: __( 'Opens a new tab', 'vouchbase-reviews' ) }
							],
							onChange: function ( v ) { set( { target: v } ); }
						} )
					)
				),
				el(
					'div',
					blockProps,
					el( ServerSideRender, {
						block: 'vouchbase/site-badge',
						attributes: a
					} )
				)
			);
		},
		// Dynamic block: markup ships with the plugin, not with the post.
		save: function () {
			return null;
		}
	} );
} )( window.wp );
