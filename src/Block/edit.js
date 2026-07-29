/**
 * Editor UI for the Notifuse signup block.
 */
import { __ } from '@wordpress/i18n';
import { useState, useEffect } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import {
	InspectorControls,
	RichText,
	useBlockProps,
} from '@wordpress/block-editor';
import {
	PanelBody,
	SelectControl,
	TextControl,
	ToggleControl,
	Notice,
	Spinner,
	Button,
} from '@wordpress/components';

const CUSTOM_SLOTS = [ 1, 2, 3, 4, 5 ].map( ( n ) => `custom_string_${ n }` );

export default function Edit( { attributes, setAttributes } ) {
	const {
		connectionId,
		listId,
		showFirstName,
		showLastName,
		emailLabel,
		emailPlaceholder,
		firstNameLabel,
		lastNameLabel,
		submitLabel,
		messagePending,
		messageActive,
		messageAlready,
		messageError,
		styleMode,
		customFields,
	} = attributes;

	const [ connections, setConnections ] = useState( [] );
	const [ loading, setLoading ] = useState( true );
	const [ refreshing, setRefreshing ] = useState( false );
	const [ loadFailed, setLoadFailed ] = useState( false );
	const [ hasLoaded, setHasLoaded ] = useState( false );

	const load = ( refresh = false ) => {
		const setBusy = refresh ? setRefreshing : setLoading;
		setBusy( true );
		setLoadFailed( false );

		apiFetch( {
			path: `/notifuse/v1/connections${ refresh ? '?refresh=true' : '' }`,
		} )
			.then( ( result ) => {
				setConnections( result );
				setHasLoaded( true );
			} )
			// Deliberately do NOT clear `connections` here. Discarding good data
			// on a transient failure would hide the consent warning below.
			.catch( () => setLoadFailed( true ) )
			.finally( () => setBusy( false ) );
	};

	useEffect( () => load(), [] );

	const connection = connections.find( ( c ) => c.id === connectionId );
	const lists = connection ? connection.lists : [];
	const list = lists.find( ( l ) => l.id === listId );

	const customFieldLabels = connection?.custom_field_labels || {};

	const toggleSlot = ( slot, enabled ) => {
		if ( ! enabled ) {
			setAttributes( {
				customFields: customFields.filter( ( f ) => f.slot !== slot ),
			} );
			return;
		}

		setAttributes( {
			customFields: [
				...customFields,
				{
					slot,
					// Seed from the workspace label so the common case needs
					// no typing at all.
					label: customFieldLabels[ slot ] || '',
					required: false,
					preset: false,
					value: '',
				},
			].sort( ( a, b ) => a.slot.localeCompare( b.slot ) ),
		} );
	};

	const updateSlot = ( slot, patch ) => {
		setAttributes( {
			customFields: customFields.map( ( f ) =>
				f.slot === slot ? { ...f, ...patch } : f
			),
		} );
	};

	// Private lists can only be reached through the authenticated endpoint,
	// which always bypasses double opt-in. Say so rather than failing quietly.
	const bypassesConfirmation = list && ! list.is_public && list.is_double_optin;

	const blockProps = useBlockProps( {
		className: styleMode === 'baseline' ? 'is-style-baseline' : undefined,
	} );

	return (
		<>
			<InspectorControls>
				<PanelBody title={ __( 'Notifuse target', 'notifuse-wp' ) }>
					{ loading && <Spinner /> }

					{ loadFailed && (
						<Notice status="warning" isDismissible={ false }>
							{ __(
								'Could not load Notifuse connections. Any settings shown below may be out of date — re-check this block before publishing.',
								'notifuse-wp'
							) }
						</Notice>
					) }

					{ ! loading && ! loadFailed && hasLoaded && connections.length === 0 && (
						<Notice status="warning" isDismissible={ false }>
							{ __(
								'No Notifuse connections yet. Add one under Settings → Notifuse.',
								'notifuse-wp'
							) }
						</Notice>
					) }

					{ ! loading && connections.length > 0 && (
						<>
							<SelectControl
								label={ __( 'Connection', 'notifuse-wp' ) }
								value={ connectionId }
								options={ [
									{ label: __( 'Select…', 'notifuse-wp' ), value: '' },
									...connections.map( ( c ) => ( {
										label: c.label,
										value: c.id,
									} ) ),
								] }
								onChange={ ( value ) =>
									setAttributes( { connectionId: value, listId: '' } )
								}
							/>

							<SelectControl
								label={ __( 'List', 'notifuse-wp' ) }
								value={ listId }
								disabled={ ! connectionId }
								options={ [
									{ label: __( 'Select…', 'notifuse-wp' ), value: '' },
									...lists.map( ( l ) => ( {
										label: l.is_public
											? l.name
											: `${ l.name } ${ __( '(private)', 'notifuse-wp' ) }`,
										value: l.id,
									} ) ),
								] }
								onChange={ ( value ) => setAttributes( { listId: value } ) }
							/>

							{ connectionId && lists.length === 0 && (
								<Notice status="warning" isDismissible={ false }>
									{ __(
										'No lists found. This Notifuse version may not support list discovery — enter the list ID under Settings → Notifuse.',
										'notifuse-wp'
									) }
								</Notice>
							) }

							{ connectionId && listId && ! list && ! loading && (
								<Notice status="warning" isDismissible={ false }>
									{ __(
										'The selected list is no longer available from this connection. This form will not render until you choose another list.',
										'notifuse-wp'
									) }
								</Notice>
							) }

							{ list && list.is_public && list.is_double_optin && (
								<Notice status="info" isDismissible={ false }>
									{ __(
										'This list uses double opt-in. Subscribers receive a confirmation email and stay pending until they click it.',
										'notifuse-wp'
									) }
								</Notice>
							) }

							{ bypassesConfirmation && (
								<Notice status="warning" isDismissible={ false }>
									{ __(
										'This private list has double opt-in enabled, but private lists are subscribed through the authenticated API, which skips confirmation. Contacts will be created as active without receiving a confirmation email.',
										'notifuse-wp'
									) }
								</Notice>
							) }

							<Button
								variant="secondary"
								onClick={ () => load( true ) }
								disabled={ refreshing }
							>
								{ refreshing
									? __( 'Refreshing…', 'notifuse-wp' )
									: __( 'Refresh lists', 'notifuse-wp' ) }
							</Button>
						</>
					) }
				</PanelBody>

				<PanelBody title={ __( 'Fields', 'notifuse-wp' ) } initialOpen={ false }>
					<TextControl
						label={ __( 'Email label', 'notifuse-wp' ) }
						value={ emailLabel }
						onChange={ ( value ) => setAttributes( { emailLabel: value } ) }
					/>
					<TextControl
						label={ __( 'Email placeholder', 'notifuse-wp' ) }
						value={ emailPlaceholder }
						onChange={ ( value ) =>
							setAttributes( { emailPlaceholder: value } )
						}
					/>
					<ToggleControl
						label={ __( 'Show first name', 'notifuse-wp' ) }
						checked={ showFirstName }
						onChange={ ( value ) => setAttributes( { showFirstName: value } ) }
					/>
					{ showFirstName && (
						<TextControl
							label={ __( 'First name label', 'notifuse-wp' ) }
							value={ firstNameLabel }
							onChange={ ( value ) =>
								setAttributes( { firstNameLabel: value } )
							}
						/>
					) }
					<ToggleControl
						label={ __( 'Show last name', 'notifuse-wp' ) }
						checked={ showLastName }
						onChange={ ( value ) => setAttributes( { showLastName: value } ) }
					/>
					{ showLastName && (
						<TextControl
							label={ __( 'Last name label', 'notifuse-wp' ) }
							value={ lastNameLabel }
							onChange={ ( value ) =>
								setAttributes( { lastNameLabel: value } )
							}
						/>
					) }
				</PanelBody>

				<PanelBody
					title={ __( 'Custom fields', 'notifuse-wp' ) }
					initialOpen={ false }
				>
					<p>
						{ __(
							'Notifuse contacts have five fixed text slots. Turn on the ones this form should capture.',
							'notifuse-wp'
						) }
					</p>

					{ CUSTOM_SLOTS.map( ( slot ) => {
						const entry = customFields.find( ( f ) => f.slot === slot );
						const workspaceLabel = customFieldLabels[ slot ];

						return (
							<div key={ slot }>
								<ToggleControl
									label={
										workspaceLabel
											? `${ slot } — ${ workspaceLabel }`
											: slot
									}
									checked={ !! entry }
									onChange={ ( on ) => toggleSlot( slot, on ) }
								/>

								{ entry && (
									<>
										<ToggleControl
											label={ __(
												'Set a fixed value',
												'notifuse-wp'
											) }
											checked={ !! entry.preset }
											onChange={ ( preset ) =>
												updateSlot( slot, { preset } )
											}
											help={
												entry.preset
													? __(
															'Sent with every submission. Visitors do not see this field and cannot change it.',
															'notifuse-wp'
													  )
													: __(
															'Off: visitors fill this field in themselves.',
															'notifuse-wp'
													  )
											}
										/>

										{ entry.preset ? (
											<TextControl
												label={ __( 'Value', 'notifuse-wp' ) }
												value={ entry.value || '' }
												maxLength={ 255 }
												onChange={ ( value ) =>
													updateSlot( slot, { value } )
												}
												help={ __(
													'Leave empty and this slot is skipped entirely, rather than overwriting the contact with a blank.',
													'notifuse-wp'
												) }
											/>
										) : (
											<>
												<TextControl
													label={ __( 'Label', 'notifuse-wp' ) }
													value={ entry.label }
													onChange={ ( label ) =>
														updateSlot( slot, { label } )
													}
												/>
												<ToggleControl
													label={ __(
														'Required',
														'notifuse-wp'
													) }
													checked={ !! entry.required }
													onChange={ ( required ) =>
														updateSlot( slot, {
															required,
														} )
													}
												/>
											</>
										) }
									</>
								) }
							</div>
						);
					} ) }

					{ customFields.some( ( f ) => ! f.preset ) && (
						<Notice status="info" isDismissible={ false }>
							{ __(
								'Visitor-filled fields appear above the email input, in slot order.',
								'notifuse-wp'
							) }
						</Notice>
					) }

					{ customFields.some( ( f ) => f.preset ) && (
						<Notice status="info" isDismissible={ false }>
							{ __(
								'Fixed values are sent with every submission from this block and never appear in the form.',
								'notifuse-wp'
							) }
						</Notice>
					) }
				</PanelBody>

				<PanelBody
					title={ __( 'Confirmation messages', 'notifuse-wp' ) }
					initialOpen={ false }
				>
					<TextControl
						label={ __( 'Pending (confirmation email sent)', 'notifuse-wp' ) }
						value={ messagePending }
						onChange={ ( value ) => setAttributes( { messagePending: value } ) }
					/>
					<TextControl
						label={ __( 'Active (subscribed immediately)', 'notifuse-wp' ) }
						value={ messageActive }
						onChange={ ( value ) => setAttributes( { messageActive: value } ) }
					/>
					<TextControl
						label={ __( 'Already subscribed', 'notifuse-wp' ) }
						value={ messageAlready }
						onChange={ ( value ) => setAttributes( { messageAlready: value } ) }
					/>
					<TextControl
						label={ __( 'Error', 'notifuse-wp' ) }
						value={ messageError }
						onChange={ ( value ) => setAttributes( { messageError: value } ) }
					/>
				</PanelBody>

				<PanelBody title={ __( 'Style', 'notifuse-wp' ) } initialOpen={ false }>
					<SelectControl
						label={ __( 'Field styling', 'notifuse-wp' ) }
						value={ styleMode }
						options={ [
							{
								label: __( 'Inherit from theme', 'notifuse-wp' ),
								value: 'inherit',
							},
							{
								label: __( 'Plugin baseline', 'notifuse-wp' ),
								value: 'baseline',
							},
						] }
						onChange={ ( value ) => setAttributes( { styleMode: value } ) }
						help={ __(
							'Inherit keeps your theme in charge of input and button styling. Use the baseline only if your theme styles neither.',
							'notifuse-wp'
						) }
					/>
				</PanelBody>
			</InspectorControls>

			<div { ...blockProps }>
				<div className="wp-block-notifuse-signup__form">
					{ showFirstName && (
						<div className="wp-block-notifuse-signup__field">
							<label>{ firstNameLabel }</label>
							<input type="text" disabled />
						</div>
					) }
					{ showLastName && (
						<div className="wp-block-notifuse-signup__field">
							<label>{ lastNameLabel }</label>
							<input type="text" disabled />
						</div>
					) }
					{ /* Preset slots are omitted: they render nothing on the
					     front end, so showing them here would misrepresent
					     the form. */ }
					{ customFields
						.filter( ( field ) => ! field.preset )
						.map( ( field ) => (
							<div
								key={ field.slot }
								className="wp-block-notifuse-signup__field"
							>
								<label>{ field.label }</label>
								<input type="text" disabled />
							</div>
						) ) }
					<div className="wp-block-notifuse-signup__field">
						<label>{ emailLabel }</label>
						<input type="email" placeholder={ emailPlaceholder } disabled />
					</div>
					<div className="wp-block-notifuse-signup__submit">
						<RichText
							tagName="button"
							value={ submitLabel }
							onChange={ ( value ) => setAttributes( { submitLabel: value } ) }
							allowedFormats={ [] }
						/>
					</div>
				</div>

				{ ( ! connectionId || ! listId ) && (
					<Notice status="warning" isDismissible={ false }>
						{ __(
							'Choose a Notifuse connection and list in the block sidebar. Until both are set, this form will not appear on the page.',
							'notifuse-wp'
						) }
					</Notice>
				) }
			</div>
		</>
	);
}
