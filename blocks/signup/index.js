/**
 * Client (editor) registration for kwawingu/signup.
 * Front-end output is server-rendered via render.php; this only supplies the
 * editor edit component (save returns null — dynamic block).
 */
import { registerBlockType } from '@wordpress/blocks';
import { __ } from '@wordpress/i18n';
import { useBlockProps, InspectorControls } from '@wordpress/block-editor';
import { PanelBody, TextControl, ToggleControl } from '@wordpress/components';
import ServerSideRender from '@wordpress/server-side-render';
import metadata from './block.json';

function Edit( { attributes, setAttributes } ) {
	const blockProps = useBlockProps();
	return (
		<div { ...blockProps }>
			<InspectorControls>
				<PanelBody
					title={ __( 'Newsletter Sign-up', 'kwawingu-tours' ) }
				>
					<TextControl
						label={ __( 'Heading (optional)', 'kwawingu-tours' ) }
						value={ attributes.heading || '' }
						onChange={ ( value ) =>
							setAttributes( { heading: value } )
						}
						help={ __(
							'Leave blank to use the words of your Embed form in KwaWingu (Social, Email, Sign-up forms).',
							'kwawingu-tours'
						) }
					/>
					<ToggleControl
						label={ __( 'Ask for a name', 'kwawingu-tours' ) }
						checked={ !! attributes.showName }
						onChange={ ( value ) =>
							setAttributes( { showName: value } )
						}
					/>
				</PanelBody>
			</InspectorControls>
			<ServerSideRender
				block={ metadata.name }
				attributes={ attributes }
			/>
		</div>
	);
}

registerBlockType( metadata.name, {
	edit: Edit,
	save: () => null,
} );
