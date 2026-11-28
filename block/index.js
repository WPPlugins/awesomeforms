( function ( wp ) {
	'use strict';

	var el = wp.element.createElement;
	var __ = wp.i18n.__;
	var useState = wp.element.useState;
	var useEffect = wp.element.useEffect;
	var components = wp.components;
	var blockEditor = wp.blockEditor;

	function FormEdit( props ) {
		var attributes = props.attributes;
		var setAttributes = props.setAttributes;
		var blockProps = blockEditor.useBlockProps();
		var state = useState( { loading: true, forms: [], popup: false, error: '' } );
		var data = state[ 0 ];
		var setData = state[ 1 ];

		useEffect( function () {
			wp.apiFetch( { path: '/awesomeforms/v1/forms' } ).then(
				function ( result ) {
					setData( { loading: false, forms: result.forms || [], popup: !! result.popup, error: '' } );
				},
				function ( error ) {
					setData( { loading: false, forms: [], popup: false, error: ( error && error.message ) || __( 'Could not load your forms.', 'awesomeforms' ) } );
				}
			);
		}, [] );

		var options = [ { value: '', label: __( 'Choose a form', 'awesomeforms' ) } ].concat(
			data.forms.map( function ( form ) {
				var label = form.title + ( form.status === 'published' ? '' : ' (' + __( 'draft', 'awesomeforms' ) + ')' );
				return { value: form.uuid, label: label };
			} )
		);

		var picker = el( components.SelectControl, {
			label: __( 'Form', 'awesomeforms' ),
			value: attributes.formUuid,
			options: options,
			onChange: function ( uuid ) {
				var form = data.forms.find( function ( item ) { return item.uuid === uuid; } );
				setAttributes( { formUuid: uuid, title: form ? form.title : '' } );
			},
			__nextHasNoMarginBottom: true,
		} );

		var inspector = el(
			blockEditor.InspectorControls,
			null,
			el(
				components.PanelBody,
				{ title: __( 'Display', 'awesomeforms' ) },
				picker,
				data.popup
					? el( components.SelectControl, {
						label: __( 'Display mode', 'awesomeforms' ),
						value: attributes.mode,
						options: [
							{ value: 'inline', label: __( 'In the page', 'awesomeforms' ) },
							{ value: 'popup', label: __( 'Button that opens a popup', 'awesomeforms' ) },
						],
						onChange: function ( mode ) { setAttributes( { mode: mode } ); },
						__nextHasNoMarginBottom: true,
					} )
					: null,
				attributes.mode === 'popup'
					? el( components.TextControl, {
						label: __( 'Button text', 'awesomeforms' ),
						value: attributes.buttonText,
						onChange: function ( text ) { setAttributes( { buttonText: text } ); },
						__nextHasNoMarginBottom: true,
					} )
					: el( components.RangeControl, {
						label: __( 'Initial height (px)', 'awesomeforms' ),
						value: attributes.height,
						min: 200,
						max: 2000,
						onChange: function ( height ) { setAttributes( { height: height } ); },
						__nextHasNoMarginBottom: true,
					} )
			)
		);

		var body;
		if ( data.loading ) {
			body = el( components.Spinner );
		} else if ( data.error ) {
			body = el( components.Notice, { status: 'warning', isDismissible: false }, data.error );
		} else if ( ! attributes.formUuid ) {
			body = el( components.Placeholder, { icon: 'feedback', label: 'AwesomeFor.ms', instructions: __( 'Choose the form to show here.', 'awesomeforms' ) }, picker );
		} else {
			body = el( 'div', { className: 'awesomeforms-block-preview' },
				el( 'strong', null, attributes.title || __( 'Form', 'awesomeforms' ) ),
				el( 'p', null, attributes.mode === 'popup' ? __( 'A button opens this form in a popup.', 'awesomeforms' ) : __( 'This form shows here on the published page.', 'awesomeforms' ) )
			);
		}

		return el( 'div', blockProps, inspector, body );
	}

	wp.blocks.registerBlockType( 'awesomeforms/form', {
		edit: FormEdit,
		save: function () { return null; },
	} );
} )( window.wp );
