<?php
/**
 * Server render for the Notifuse signup block.
 *
 * Markup is deliberately plain — a form, real labels, a native email input
 * and a button — because that is exactly what themes such as Blocksy
 * already style. Inheritance is achieved by not overriding.
 *
 * @var array    $attributes
 * @var string   $content
 * @var WP_Block $block
 *
 * @package Notifuse\WP
 */

declare( strict_types=1 );

use Notifuse\WP\Security\Honeypot;
use Notifuse\WP\Subscribe\CustomFields;
use Notifuse\WP\Subscribe\FieldSignature;

$notifuse_connection = (string) ( $attributes['connectionId'] ?? '' );
$notifuse_list       = (string) ( $attributes['listId'] ?? '' );

// An unconfigured block renders nothing rather than a broken form.
if ( '' === $notifuse_connection || '' === $notifuse_list ) {
	return '';
}

$notifuse_instance = wp_unique_id( 'notifuse-signup-' );
$notifuse_style    = 'baseline' === ( $attributes['styleMode'] ?? 'inherit' ) ? ' is-style-baseline' : '';

// Normalised here rather than trusted: post content is editable by any user
// who can edit the post, and the signed document must only ever describe
// slots this plugin actually supports.
$notifuse_custom = array();
foreach ( (array) ( $attributes['customFields'] ?? array() ) as $notifuse_entry ) {
	if ( ! is_array( $notifuse_entry ) ) {
		continue;
	}

	$notifuse_slot = (string) ( $notifuse_entry['slot'] ?? '' );

	if ( ! CustomFields::isSlot( $notifuse_slot ) ) {
		continue;
	}

	$notifuse_custom[ $notifuse_slot ] = array(
		'slot'     => $notifuse_slot,
		'label'    => (string) ( $notifuse_entry['label'] ?? '' ),
		'required' => ! empty( $notifuse_entry['required'] ),
		'preset'   => ! empty( $notifuse_entry['preset'] ),
		'value'    => (string) ( $notifuse_entry['value'] ?? '' ),
	);
}

$notifuse_custom    = array_values( $notifuse_custom );
$notifuse_signature = new FieldSignature();
$notifuse_document  = $notifuse_signature->document( $notifuse_custom );

/**
 * Render one labelled text field.
 */
$notifuse_field = static function ( string $name, string $type, string $label, string $placeholder, string $id, bool $required, string $autocomplete ): void {
	?>
	<div class="wp-block-notifuse-signup__field">
		<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label>
		<input
			type="<?php echo esc_attr( $type ); ?>"
			id="<?php echo esc_attr( $id ); ?>"
			name="<?php echo esc_attr( $name ); ?>"
			placeholder="<?php echo esc_attr( $placeholder ); ?>"
			autocomplete="<?php echo esc_attr( $autocomplete ); ?>"
			<?php echo $required ? 'required' : ''; ?>
		/>
	</div>
	<?php
};
?>
<div <?php
// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- get_block_wrapper_attributes() esc_attr()s every value it emits.
echo get_block_wrapper_attributes(
	array(
		'class'           => 'wp-block-notifuse-signup' . $notifuse_style,
		'data-connection' => $notifuse_connection,
		'data-list'       => $notifuse_list,
		'data-post'       => (string) get_the_ID(),
		'data-endpoint'   => esc_url_raw( rest_url( 'notifuse/v1/subscribe' ) ),
	)
);
?>>
	<form class="wp-block-notifuse-signup__form" method="post" novalidate>
		<?php
		if ( ! empty( $attributes['showFirstName'] ) ) {
			$notifuse_field(
				'first_name',
				'text',
				(string) ( $attributes['firstNameLabel'] ?? '' ),
				'',
				$notifuse_instance . '-first',
				false,
				'given-name'
			);
		}

		if ( ! empty( $attributes['showLastName'] ) ) {
			$notifuse_field(
				'last_name',
				'text',
				(string) ( $attributes['lastNameLabel'] ?? '' ),
				'',
				$notifuse_instance . '-last',
				false,
				'family-name'
			);
		}

		foreach ( $notifuse_custom as $notifuse_index => $notifuse_entry ) {
			// A preset slot renders nothing at all -- not even a hidden input.
			// Its value rides inside the signed document, so the server reads
			// it from there; emitting a copy here would hand the visitor
			// something to tamper with for no gain, and putting it in the DOM
			// would leak author-internal data like a campaign code.
			if ( $notifuse_entry['preset'] ) {
				continue;
			}

			$notifuse_field(
				$notifuse_entry['slot'],
				'text',
				$notifuse_entry['label'],
				'',
				$notifuse_instance . '-custom-' . $notifuse_index,
				$notifuse_entry['required'],
				// "off" rather than a real token: what a slot means is
				// site-specific, so any guess ("organization", "url") would
				// have browsers autofilling unrelated saved values into it.
				'off'
			);
		}

		$notifuse_field(
			'email',
			'email',
			(string) ( $attributes['emailLabel'] ?? '' ),
			(string) ( $attributes['emailPlaceholder'] ?? '' ),
			$notifuse_instance . '-email',
			true,
			'email'
		);
		?>

		<div class="wp-block-notifuse-signup__honeypot" aria-hidden="true">
			<label for="<?php echo esc_attr( $notifuse_instance . '-hp' ); ?>">
				<?php esc_html_e( 'Leave this field empty', 'notifuse-wp' ); ?>
			</label>
			<input
				type="text"
				id="<?php echo esc_attr( $notifuse_instance . '-hp' ); ?>"
				name="<?php echo esc_attr( Honeypot::FIELD ); ?>"
				tabindex="-1"
				autocomplete="off"
			/>
		</div>

		<input
			type="hidden"
			name="<?php echo esc_attr( Honeypot::TIMESTAMP_FIELD ); ?>"
			value="<?php echo esc_attr( (string) time() ); ?>"
		/>

		<input
			type="hidden"
			name="<?php echo esc_attr( FieldSignature::FIELDS_INPUT ); ?>"
			value='<?php echo esc_attr( $notifuse_document ); ?>'
		/>

		<input
			type="hidden"
			name="<?php echo esc_attr( FieldSignature::SIGNATURE_INPUT ); ?>"
			value="<?php echo esc_attr( $notifuse_signature->sign( $notifuse_document ) ); ?>"
		/>

		<div class="wp-block-notifuse-signup__submit">
			<button type="submit"><?php echo esc_html( (string) ( $attributes['submitLabel'] ?? '' ) ); ?></button>
		</div>
	</form>

	<div
		class="wp-block-notifuse-signup__message"
		role="status"
		aria-live="polite"
		hidden
	></div>

	<script type="application/json" class="wp-block-notifuse-signup__messages">
		<?php
		echo wp_json_encode(
			array(
				'pending' => wp_kses_post( (string) ( $attributes['messagePending'] ?? '' ) ),
				'active'  => wp_kses_post( (string) ( $attributes['messageActive'] ?? '' ) ),
				'already' => wp_kses_post( (string) ( $attributes['messageAlready'] ?? '' ) ),
				'error'   => wp_kses_post( (string) ( $attributes['messageError'] ?? '' ) ),
			)
		);
		?>
	</script>
</div>
