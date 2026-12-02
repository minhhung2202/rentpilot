/**
 * Editor side of the "Rental booking form" block. The form itself is rendered by the server.
 */
import { registerBlockType } from '@wordpress/blocks';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import { PanelBody, Placeholder, TextControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

import metadata from '../../blocks/booking-form/block.json';

/**
 * Block editor view.
 *
 * @param {Object}                       props               Props.
 * @param {Object}                       props.attributes    Attributes.
 * @param {(attributes: Object) => void} props.setAttributes Attribute setter.
 * @return {Element} Edit view.
 */
function Edit( { attributes, setAttributes } ) {
	const { productId } = attributes;

	return (
		<div { ...useBlockProps() }>
			<InspectorControls>
				<PanelBody title={ __( 'Product', 'rentpilot' ) }>
					<TextControl
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						type="number"
						min={ 0 }
						label={ __( 'Rental product ID', 'rentpilot' ) }
						help={ __(
							'Leave at 0 to use the product of the current page.',
							'rentpilot'
						) }
						value={ productId || 0 }
						onChange={ ( value ) =>
							setAttributes( {
								productId: Math.max(
									0,
									parseInt( value, 10 ) || 0
								),
							} )
						}
					/>
				</PanelBody>
			</InspectorControls>
			<Placeholder
				icon="calendar-alt"
				label={ __( 'Rental booking form', 'rentpilot' ) }
				instructions={
					productId
						? __(
								'Shows the rental calendar and price of the chosen product.',
								'rentpilot'
							)
						: __(
								'Shows the rental calendar and price of the product of the current page.',
								'rentpilot'
							)
				}
			/>
		</div>
	);
}

registerBlockType( metadata.name, {
	edit: Edit,
	save: () => null,
} );
